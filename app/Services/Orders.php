<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\BranchSetting;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DeliveryZone;
use App\Models\Ingredient;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\User;
use App\Support\Dec;
use App\Support\Phone;
use App\Support\Units;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Ciclo de vida del pedido.
 *
 *   confirmed → preparing → ready → out_for_delivery → completed   (a domicilio)
 *   confirmed → preparing → ready → completed                      (para llevar)
 *   cualquiera menos completed → cancelled
 *
 * Al confirmar se descuentan los insumos. Si se cancela antes de que cocina lo
 * empiece, los insumos regresan al inventario.
 */
class Orders
{
    /** Transición → [permiso, estados de origen] */
    private const TRANSITIONS = [
        'preparing' => ['kitchen.use', ['confirmed']],
        'ready' => ['kitchen.use', ['confirmed', 'preparing']],
        'out_for_delivery' => ['delivery.use', ['ready']],
        'completed' => [null, ['ready', 'out_for_delivery']],
    ];

    public const STATUS_LABELS = [
        'confirmed' => 'Recibido',
        'preparing' => 'Preparando',
        'ready' => 'Listo',
        'out_for_delivery' => 'En camino',
        'completed' => 'Entregado',
        'cancelled' => 'Cancelado',
    ];

    public function __construct(
        private readonly OrderPricer $pricer,
        private readonly Inventory $inventory,
        private readonly Cash $cash,
        private readonly Loyalty $loyalty,
        private readonly Settings $settings,
        private readonly BusinessClock $clock,
        private readonly Notifier $notifier,
        private readonly Approval $approval,
        private readonly Audit $audit,
    ) {}

    /**
     * Crea y confirma un pedido. Si llega dos veces la misma idempotency_key
     * (reintento por mala señal), devuelve el pedido ya creado.
     *
     * @param  array<string, mixed>  $data  Validado por OrderController.
     * @return array{order: Order, replayed: bool}
     */
    public function create(User $user, array $data): array
    {
        $existing = $this->findByKey($user->branch_id, $data['idempotency_key']);
        if ($existing) {
            return ['order' => $existing, 'replayed' => true];
        }

        try {
            $order = DB::transaction(fn () => $this->createInTransaction($user, $data), 3);
        } catch (UniqueConstraintViolationException $e) {
            $existing = $this->findByKey($user->branch_id, $data['idempotency_key']);
            if ($existing) {
                return ['order' => $existing, 'replayed' => true];
            }
            throw $e;
        }

        return ['order' => $order, 'replayed' => false];
    }

    private function createInTransaction(User $user, array $data): Order
    {
        $branchId = $user->branch_id;
        // Bloquear la configuración serializa la creación de pedidos de la
        // sucursal: el número del día nunca se repite.
        /** @var BranchSetting $settings */
        $settings = BranchSetting::query()->lockForUpdate()->findOrFail($branchId);
        $this->settings->forget($branchId);
        $now = CarbonImmutable::now();
        $today = $this->clock->today($branchId);
        $approvals = $data['approval'] ?? null;

        $priced = $this->pricer->price($branchId, $data['items'], $today);
        $subtotal = $priced['subtotal'];

        // Cliente
        $customer = $this->resolveCustomer($data);
        $contactName = trim((string) ($data['contact_name'] ?? $customer?->name ?? '')) ?: null;
        $contactPhone = isset($data['contact_phone']) ? Phone::normalize($data['contact_phone']) : $customer?->phone;

        // Entrega
        $deliveryFee = BigDecimal::zero()->toScale(2);
        $delivery = null;
        if ($data['type'] === 'delivery') {
            [$delivery, $deliveryFee] = $this->resolveDelivery($branchId, $customer, (array) ($data['delivery'] ?? []));
            if (! $contactPhone) {
                throw new BusinessRuleException('Para un pedido a domicilio escribe el teléfono del cliente.', 'contact_required', 422, [], 'contact_phone');
            }
        }

        // Programado
        $scheduledFor = null;
        if (! empty($data['scheduled_for'])) {
            $scheduledFor = $this->clock->localToUtc($branchId, $data['scheduled_for']);
            if ($scheduledFor->lessThan($now->addMinutes(5))) {
                throw new BusinessRuleException('La hora programada ya pasó o es muy pronto. Elige una hora al menos 5 minutos después.', 'invalid_schedule', 422, [], 'scheduled_for');
            }
            if ($scheduledFor->greaterThan($now->addDays(7))) {
                throw new BusinessRuleException('Solo se pueden programar pedidos hasta con 7 días de anticipación.', 'invalid_schedule', 422, [], 'scheduled_for');
            }
        }

        // Descuento
        $discount = Dec::money($data['discount'] ?? 0);
        $discountBy = null;
        if ($discount->isGreaterThan(0)) {
            $discountBy = $this->approval->require($user, 'orders.discount', $approvals, 'aplicar un descuento');
            if ($discount->isGreaterThan($subtotal)) {
                throw new BusinessRuleException('El descuento no puede ser mayor que el total de los productos.', 'invalid_discount', 422, [], 'discount');
            }
            if (trim((string) ($data['discount_reason'] ?? '')) === '') {
                throw new BusinessRuleException('Escribe el motivo del descuento.', 'reason_required', 422, [], 'discount_reason');
            }
        }

        // Puntos
        $redeemPoints = Dec::money($data['redeem_points'] ?? 0);
        $pointsDiscount = BigDecimal::zero()->toScale(2);
        if ($redeemPoints->isGreaterThan(0)) {
            if (! $customer) {
                throw new BusinessRuleException('Para canjear puntos primero identifica al cliente con su teléfono.', 'customer_required', 422, [], 'redeem_points');
            }
            if (! $settings->loyalty_enabled) {
                throw new BusinessRuleException('El programa de puntos está desactivado.', 'loyalty_disabled', 422, [], 'redeem_points');
            }
            $pointsDiscount = Dec::money($redeemPoints->multipliedBy(Dec::money($settings->loyalty_point_value)));
            if ($pointsDiscount->isGreaterThan($subtotal->minus($discount))) {
                throw new BusinessRuleException('Los puntos a canjear valen más que el pedido. Canjea menos puntos.', 'too_many_points', 422, [], 'redeem_points');
            }
        }

        $total = Dec::max($subtotal->minus($discount)->minus($pointsDiscount), BigDecimal::zero())->plus($deliveryFee);

        // Cortesía
        $courtesyBy = null;
        if (! empty($data['courtesy'])) {
            $courtesyBy = $settings->courtesy_requires_admin
                ? $this->approval->require($user, 'orders.courtesy', $approvals, 'dar una cortesía')
                : $user->id;
            if (! empty($data['payments'])) {
                throw new BusinessRuleException('Una cortesía no lleva pagos.', 'courtesy_with_payment', 422, [], 'payments');
            }
        }

        // Existencias
        $stock = $this->inventory->lock($branchId, array_keys($priced['consumption']));
        $missing = [];
        foreach ($priced['consumption'] as $ingredientId => $needed) {
            if ($needed->isGreaterThan($stock[$ingredientId])) {
                $missing[$ingredientId] = $needed->minus(Dec::max($stock[$ingredientId], BigDecimal::zero()));
            }
        }
        $stockOverrideBy = null;
        if ($missing !== [] && ! $settings->allow_sale_without_stock) {
            $names = Ingredient::query()->whereIn('id', array_keys($missing))->get(['id', 'name', 'unit'])->keyBy('id');
            $list = collect($missing)->map(fn ($q, $id) => [
                'ingredient_id' => $id, 'name' => $names[$id]->name, 'unit' => $names[$id]->unit,
                'missing' => (string) $q, 'text' => $names[$id]->name.' (faltan '.Units::format($q, $names[$id]->unit).')',
            ])->values()->all();
            // Siempre se avisa primero, aunque quien vende tenga permiso: vender sin
            // insumo debe ser una decisión consciente (allow_shortage), no un accidente.
            $canOverride = $user->hasPermission('orders.stock_override');
            $fail = fn (?string $approvalError) => new BusinessRuleException(
                'No alcanza el inventario: '.implode(', ', array_column($list, 'text')).'. '
                    .($canOverride ? 'Quita esos productos o confirma que quieres venderlos de todas formas.' : 'Quita esos productos o pide autorización a un administrador.'),
                'insufficient_stock', 409, array_filter(['missing' => $list, 'can_override' => $canOverride, 'approval' => $approvalError], fn ($v) => $v !== null),
            );
            if (empty($data['allow_shortage'])) {
                throw $fail(null);
            }
            try {
                $stockOverrideBy = $this->approval->require($user, 'orders.stock_override', $approvals, 'vender sin insumo suficiente');
            } catch (BusinessRuleException $e) {
                throw $fail($e->errorCode);
            }
        }

        $order = Order::query()->create([
            'branch_id' => $branchId,
            'business_date' => $today,
            'daily_number' => (int) Order::query()->where('branch_id', $branchId)->where('business_date', $today)->max('daily_number') + 1,
            'idempotency_key' => $data['idempotency_key'],
            'user_id' => $user->id,
            'customer_id' => $customer?->id,
            'type' => $data['type'],
            'channel' => $data['channel'] ?? 'counter',
            'status' => 'confirmed',
            'payment_status' => $courtesyBy ? 'courtesy' : 'unpaid',
            'scheduled_for' => $scheduledFor,
            'contact_name' => $contactName,
            'contact_phone' => $contactPhone,
            'subtotal' => (string) $subtotal,
            'discount' => (string) $discount,
            'discount_reason' => $discount->isGreaterThan(0) ? trim((string) $data['discount_reason']) : null,
            'points_discount' => (string) $pointsDiscount,
            'delivery_fee' => (string) $deliveryFee,
            'total' => (string) $total,
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            'courtesy_authorized_by' => $courtesyBy,
            'stock_override_by' => $stockOverrideBy,
            'confirmed_at' => $now,
        ])->refresh();

        if ($delivery) {
            $order->delivery()->create($delivery);
        }

        $allowShortage = $missing !== [];
        foreach ($priced['lines'] as $sort => $line) {
            $item = $this->storeLine($order, $line, $sort, null);
            $this->consumeLine($branchId, $item, $line, $user->id, $allowShortage);
            foreach ($line['parts'] as $partSort => $part) {
                $partItem = $this->storeLine($order, $part, $partSort, $item->id);
                $this->consumeLine($branchId, $partItem, $part, $user->id, $allowShortage);
            }
        }

        $this->history($order, null, 'confirmed', $user->id, $scheduledFor ? 'Programado' : null);

        if ($pointsDiscount->isGreaterThan(0)) {
            $this->loyalty->redeem($customer, $redeemPoints, $order, $user->id);
        }
        if ($customer) {
            $customer->increment('orders_count', 1, ['last_order_at' => $now]);
        }

        if (! empty($data['payments'])) {
            $this->applyPayments($order, $user, $data['payments']);
        }

        if ($discountBy || $courtesyBy || $stockOverrideBy) {
            $this->audit->log($user, 'order.authorized', 'order', $order->id, null, array_filter([
                'discount' => $discountBy ? ['by' => $discountBy, 'amount' => (string) $discount, 'reason' => $order->discount_reason] : null,
                'courtesy_by' => $courtesyBy,
                'stock_override_by' => $stockOverrideBy,
                'missing' => $missing !== [] ? array_map('strval', $missing) : null,
            ]));
        }

        if ($this->isDueForKitchen($order, $settings)) {
            $this->notifyKitchen($order);
        }

        return $order;
    }

    /**
     * Registra pagos. En efectivo, received_amount es lo que entregó el cliente
     * y se calcula el cambio.
     *
     * @param  list<array{method: string, amount: string|int|float, received_amount?: string|int|float|null, reference?: string|null}>  $payments
     */
    public function pay(Order $order, User $user, array $payments): Order
    {
        return DB::transaction(function () use ($order, $user, $payments): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->applyPayments($order, $user, $payments);

            return $order;
        });
    }

    private function applyPayments(Order $order, User $user, array $payments): void
    {
        if ($order->status === 'cancelled') {
            throw new BusinessRuleException('Este pedido está cancelado; no se puede cobrar.', 'order_cancelled', 409);
        }
        if (in_array($order->payment_status, ['paid', 'courtesy'], true)) {
            throw new BusinessRuleException('Este pedido ya está pagado.', 'already_paid', 409);
        }

        $remaining = Dec::money($order->total)->minus(Dec::money($order->paid_total));
        $session = null;
        foreach ($payments as $i => $payment) {
            $amount = Dec::money($payment['amount']);
            if ($amount->isLessThanOrEqualTo(0)) {
                throw new BusinessRuleException('El monto del pago debe ser mayor a $0.', 'invalid_amount', 422, [], "payments.{$i}.amount");
            }
            if ($amount->isGreaterThan($remaining)) {
                throw new BusinessRuleException("El pago es mayor que lo que falta por cobrar (\${$remaining}).", 'overpayment', 422, [], "payments.{$i}.amount");
            }
            $received = null;
            $change = null;
            if ($payment['method'] === 'cash') {
                $session ??= $this->cash->requireOpen($order->branch_id, 'cobrar en efectivo');
                $received = isset($payment['received_amount']) ? Dec::money($payment['received_amount']) : $amount;
                if ($received->isLessThan($amount)) {
                    throw new BusinessRuleException("El cliente entregó menos de lo que se cobra (\${$amount}).", 'insufficient_cash', 422, [], "payments.{$i}.received_amount");
                }
                $change = $received->minus($amount);
            }
            OrderPayment::query()->create([
                'order_id' => $order->id,
                'cash_session_id' => $session?->id,
                'user_id' => $user->id,
                'method' => $payment['method'],
                'amount' => (string) $amount,
                'received_amount' => $received ? (string) $received : null,
                'change_amount' => $change ? (string) $change : null,
                'reference' => trim((string) ($payment['reference'] ?? '')) ?: null,
            ]);
            $remaining = $remaining->minus($amount);
        }

        $paid = Dec::money($order->total)->minus($remaining);
        $order->paid_total = (string) $paid;
        $order->payment_status = $remaining->isZero() ? 'paid' : 'partial';
        $order->save();

        if ($order->payment_status === 'paid') {
            $this->loyalty->earn($order, $user->id);
        }
    }

    /** @param array<string, mixed> $options payments (al entregar), note */
    public function transition(Order $order, User $user, string $to, array $options = []): Order
    {
        if (! isset(self::TRANSITIONS[$to])) {
            throw new BusinessRuleException('Ese cambio de estado no existe.', 'invalid_transition', 422);
        }
        [$permission, $from] = self::TRANSITIONS[$to];

        return DB::transaction(function () use ($order, $user, $to, $permission, $from, $options): Order {
            $order = Order::query()->with('delivery')->lockForUpdate()->findOrFail($order->id);
            if (! in_array($order->status, $from, true)) {
                throw new BusinessRuleException(
                    'El pedido #'.$order->daily_number.' está "'.self::STATUS_LABELS[$order->status].'"; no se puede pasar a "'.self::STATUS_LABELS[$to].'". Actualiza la pantalla.',
                    'invalid_transition', 409,
                );
            }
            if ($to === 'completed') {
                $permission = $order->type === 'delivery' ? 'delivery.use' : 'pos.sell';
                if ($order->type === 'delivery' && $order->status !== 'out_for_delivery') {
                    throw new BusinessRuleException('Primero marca el pedido como "En camino".', 'invalid_transition', 409);
                }
            }
            if ($to === 'out_for_delivery' && $order->type !== 'delivery') {
                throw new BusinessRuleException('Solo los pedidos a domicilio salen a reparto.', 'invalid_transition', 409);
            }
            if ($permission && ! $user->hasPermission($permission)) {
                throw new AuthorizationException;
            }

            if ($to === 'out_for_delivery') {
                $driverId = $order->delivery->driver_id ?? $user->id;
                if ($order->delivery->driver_id && $order->delivery->driver_id !== $user->id && ! $user->hasPermission('delivery.assign')) {
                    throw new BusinessRuleException('Este pedido está asignado a otro repartidor.', 'other_driver', 409);
                }
                $order->delivery->forceFill(['driver_id' => $driverId, 'dispatched_at' => now()])->save();
            }

            if ($to === 'completed') {
                if (! empty($options['payments'])) {
                    $this->applyPayments($order, $user, $options['payments']);
                }
                if (! in_array($order->payment_status, ['paid', 'courtesy'], true)) {
                    $falta = Dec::money($order->total)->minus(Dec::money($order->paid_total));
                    throw new BusinessRuleException("Falta cobrar \${$falta} antes de entregar el pedido.", 'payment_pending', 409, ['pending' => (string) $falta]);
                }
                if ($order->type === 'delivery') {
                    $order->delivery->forceFill(['delivered_at' => now()])->save();
                }
            }

            $previous = $order->status;
            $order->status = $to;
            $column = ['preparing' => 'preparing_at', 'ready' => 'ready_at', 'completed' => 'completed_at'][$to] ?? null;
            if ($column) {
                $order->{$column} = now();
            }
            if ($to !== 'confirmed' && ! $order->kitchen_notified_at) {
                $order->kitchen_notified_at = now();
            }
            $order->save();
            $this->history($order, $previous, $to, $user->id, $options['note'] ?? null);

            if ($to === 'ready') {
                $label = $this->label($order);
                $order->type === 'delivery'
                    ? $this->notifier->notify($order->branch_id, 'order_ready_for_delivery', "Pedido #{$order->daily_number} listo para repartir", $label, ['order_id' => $order->id, 'screen' => 'delivery'],
                        $order->delivery?->driver_id ? [$order->delivery->driver_id] : [])
                    : $this->notifier->notify($order->branch_id, 'order_ready_for_pickup', "Pedido #{$order->daily_number} listo", $label, ['order_id' => $order->id, 'screen' => 'orders']);
            }

            return $order;
        });
    }

    public function assignDriver(Order $order, User $user, ?int $driverId): Order
    {
        return DB::transaction(function () use ($order, $user, $driverId): Order {
            $order = Order::query()->with('delivery')->lockForUpdate()->findOrFail($order->id);
            if ($order->type !== 'delivery' || in_array($order->status, ['completed', 'cancelled'], true)) {
                throw new BusinessRuleException('Solo se asigna repartidor a pedidos a domicilio que siguen activos.', 'invalid_assignment', 409);
            }
            if ($driverId) {
                $driver = User::query()->where('branch_id', $order->branch_id)->where('active', true)->find($driverId);
                if (! $driver || ! $driver->hasPermission('delivery.use')) {
                    throw new BusinessRuleException('La persona elegida no puede repartir pedidos.', 'invalid_driver', 422, [], 'driver_id');
                }
            }
            $order->delivery->forceFill(['driver_id' => $driverId])->save();
            $this->history($order, $order->status, $order->status, $user->id, $driverId ? 'Repartidor asignado: '.User::find($driverId)->name : 'Repartidor quitado');
            if ($driverId && $order->status === 'ready') {
                $this->notifier->notify($order->branch_id, 'order_ready_for_delivery', "Te asignaron el pedido #{$order->daily_number}", $this->label($order), ['order_id' => $order->id, 'screen' => 'delivery'], [$driverId]);
            }

            return $order->refresh();
        });
    }

    public function cancel(Order $order, User $user, string $reason, ?array $approval): Order
    {
        return DB::transaction(function () use ($order, $user, $reason, $approval): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->status === 'cancelled') {
                return $order;
            }
            if ($order->status === 'completed') {
                throw new BusinessRuleException('Un pedido ya entregado no se puede cancelar.', 'order_completed', 409);
            }
            $authorizedBy = $this->approval->require($user, 'orders.cancel', $approval, 'cancelar un pedido');
            $before = $order->status;

            $returnStock = $before === 'confirmed';
            if ($returnStock) {
                $movements = InventoryMovement::query()
                    ->whereIn('order_item_id', OrderItem::query()->where('order_id', $order->id)->select('id'))
                    ->where('type', 'sale')->get();
                $this->inventory->reverse($movements, 'sale_cancel', $user->id, "Cancelación del pedido #{$order->daily_number}");
            }

            OrderPayment::query()->where('order_id', $order->id)->whereNull('voided_at')->update([
                'voided_by' => $authorizedBy, 'voided_at' => now(), 'void_reason' => 'Pedido cancelado',
            ]);
            $this->loyalty->reverse($order, $user->id);

            $order->forceFill([
                'status' => 'cancelled',
                'paid_total' => '0.00',
                'payment_status' => $order->payment_status === 'courtesy' ? 'courtesy' : 'unpaid',
                'cancelled_at' => now(),
                'cancelled_by' => $authorizedBy,
                'cancel_reason' => mb_substr($reason, 0, 255),
            ])->save();
            $note = $returnStock ? 'Los insumos regresaron al inventario.' : 'Cocina ya lo había empezado: los insumos no regresan al inventario.';
            $this->history($order, $before, 'cancelled', $user->id, $reason.' · '.$note);
            $this->audit->log($user, 'order.cancelled', 'order', $order->id, ['status' => $before], ['reason' => $reason, 'authorized_by' => $authorizedBy, 'stock_returned' => $returnStock]);

            $this->notifier->notify($order->branch_id, 'order_cancelled', "Se canceló el pedido #{$order->daily_number}",
                "{$user->name}: {$reason}. Total \${$order->total}.", ['order_id' => $order->id, 'screen' => 'orders']);

            return $order;
        });
    }

    /** Pedidos programados cuya hora de cocina ya llegó (comando cada minuto). */
    public function releaseScheduled(): int
    {
        $count = 0;
        Order::query()->where('status', 'confirmed')->whereNull('kitchen_notified_at')->whereNotNull('scheduled_for')
            ->orderBy('scheduled_for')->get()
            ->each(function (Order $order) use (&$count): void {
                $settings = $this->settings->for($order->branch_id);
                if ($this->isDueForKitchen($order, $settings)) {
                    DB::transaction(fn () => $this->notifyKitchen($order));
                    $count++;
                }
            });

        return $count;
    }

    public function isDueForKitchen(Order $order, BranchSetting $settings): bool
    {
        return ! $order->scheduled_for
            || $order->scheduled_for->lessThanOrEqualTo(now()->addMinutes((int) $settings->kitchen_lead_minutes));
    }

    private function notifyKitchen(Order $order): void
    {
        $order->forceFill(['kitchen_notified_at' => now()])->save();
        $title = "Pedido nuevo #{$order->daily_number}".($order->type === 'delivery' ? ' · a domicilio' : '');
        $this->notifier->notify($order->branch_id, 'order_to_kitchen', $title, $this->label($order), ['order_id' => $order->id, 'screen' => 'kitchen']);
    }

    /** Resumen corto para avisos: "2× Pizza grande (Hawaiana / Pepperoni), Refresco". */
    public function label(Order $order): string
    {
        $items = OrderItem::query()->where('order_id', $order->id)->whereNull('parent_item_id')->orderBy('sort_order')->get();
        $parts = $items->map(fn (OrderItem $i) => ($i->quantity > 1 ? "{$i->quantity}× " : '').$i->name);

        return mb_substr($parts->implode(', '), 0, 300);
    }

    private function storeLine(Order $order, array $line, int $sort, ?int $parentId): OrderItem
    {
        $item = OrderItem::query()->create([
            'order_id' => $order->id,
            'parent_item_id' => $parentId,
            'line_type' => $line['line_type'],
            'size_id' => $line['size_id'],
            'combo_id' => $line['combo_id'],
            'combo_item_id' => $line['combo_item_id'],
            'name' => $line['name'].($line['description'] ? " ({$line['description']})" : ''),
            'quantity' => $line['quantity'],
            'unit_price' => (string) $line['unit_price'],
            'half_and_half_price' => (string) $line['half_and_half_price'],
            'extra_flavors_price' => (string) $line['extra_flavors_price'],
            'extras_price' => (string) $line['extras_price'],
            'line_total' => (string) $line['line_total'],
            'notes' => $line['notes'],
            'sort_order' => $sort,
        ]);
        foreach ($line['flavors'] as $flavor) {
            $item->flavors()->create($flavor);
        }
        foreach ($line['extras'] as $extra) {
            $item->extras()->create($extra);
        }

        return $item;
    }

    private function consumeLine(int $branchId, OrderItem $item, array $line, int $userId, bool $allowShortage): void
    {
        ksort($line['consumption']);
        foreach ($line['consumption'] as $ingredientId => $quantity) {
            $this->inventory->consume($branchId, (int) $ingredientId, $quantity, 'sale', ['order_item_id' => $item->id], $userId, null, $allowShortage);
        }
    }

    private function history(Order $order, ?string $from, string $to, ?int $userId, ?string $note): void
    {
        $order->history()->create(['from_status' => $from, 'to_status' => $to, 'user_id' => $userId, 'note' => $note ? mb_substr($note, 0, 255) : null]);
    }

    private function resolveCustomer(array $data): ?Customer
    {
        if (! empty($data['customer_id'])) {
            return Customer::query()->where('active', true)->findOrFail($data['customer_id']);
        }
        $phone = isset($data['customer']['phone']) ? Phone::normalize($data['customer']['phone']) : null;
        if (! $phone) {
            return null;
        }
        $name = trim((string) ($data['customer']['name'] ?? ''));
        $customer = Customer::query()->where('phone', $phone)->first();
        if ($customer) {
            return $customer;
        }
        if ($name === '') {
            throw new BusinessRuleException('Es un cliente nuevo: escribe su nombre.', 'customer_name_required', 422, [], 'customer.name');
        }

        return Customer::query()->create(['phone' => $phone, 'name' => mb_substr($name, 0, 120)]);
    }

    /** @return array{0: array<string, mixed>, 1: BigDecimal} */
    private function resolveDelivery(int $branchId, ?Customer $customer, array $input): array
    {
        $address = null;
        if (! empty($input['address_id'])) {
            $address = CustomerAddress::query()->where('active', true)->find($input['address_id']);
            if (! $address || ! $customer || $address->customer_id !== $customer->id) {
                throw new BusinessRuleException('Esa dirección no es de este cliente. Elige otra o escríbela.', 'invalid_address', 422, [], 'delivery.address_id');
            }
        }
        $text = trim((string) ($input['address'] ?? $address?->address ?? ''));
        if ($text === '') {
            throw new BusinessRuleException('Escribe la dirección de entrega.', 'address_required', 422, [], 'delivery.address');
        }

        $zoneId = $input['zone_id'] ?? $address?->delivery_zone_id;
        $zone = $zoneId ? DeliveryZone::query()->where('branch_id', $branchId)->where('active', true)->find($zoneId) : null;
        $zonesExist = DeliveryZone::query()->where('branch_id', $branchId)->where('active', true)->exists();
        if (! $zone && $zonesExist) {
            throw new BusinessRuleException('Elige la zona de entrega para calcular el envío.', 'zone_required', 422, [], 'delivery.zone_id');
        }

        // Guardar la dirección nueva en el cliente para la próxima vez.
        if (! $address && $customer && ($input['save_address'] ?? true)) {
            $address = $customer->addresses()->create([
                'delivery_zone_id' => $zone?->id,
                'address' => mb_substr($text, 0, 255),
                'references' => $input['references'] ?? null,
                'map_url' => $input['map_url'] ?? null,
                'is_default' => ! $customer->addresses()->exists(),
            ]);
        }

        $cashToBring = isset($input['cash_to_bring']) ? Dec::money($input['cash_to_bring']) : null;

        return [[
            'customer_address_id' => $address?->id,
            'delivery_zone_id' => $zone?->id,
            'zone_name' => $zone?->name,
            'address' => mb_substr($text, 0, 255),
            'references' => $input['references'] ?? $address?->references,
            'map_url' => $input['map_url'] ?? $address?->map_url,
            'collect_on_delivery' => (bool) ($input['collect_on_delivery'] ?? false),
            'cash_to_bring' => $cashToBring ? (string) $cashToBring : null,
        ], $zone ? Dec::money($zone->fee) : BigDecimal::zero()->toScale(2)];
    }

    private function findByKey(int $branchId, string $key): ?Order
    {
        return Order::query()->where('branch_id', $branchId)->where('idempotency_key', $key)->first();
    }
}
