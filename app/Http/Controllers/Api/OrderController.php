<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\BusinessProfile;
use App\Models\Order;
use App\Models\User;
use App\Services\BusinessClock;
use App\Services\Orders;
use App\Services\Settings;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class OrderController extends Controller
{
    public function __construct(private readonly Orders $orders, private readonly BusinessClock $clock) {}

    /** Pedidos con filtros. Por defecto, los del día. */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'status' => ['sometimes', 'string'],
            'type' => ['sometimes', 'in:pickup,delivery'],
            'payment_status' => ['sometimes', 'in:unpaid,partial,paid,courtesy'],
        ]);
        $user = $request->user();
        $search = trim($request->string('search')->toString());

        $orders = $this->scoped($user)
            ->with(['customer:id,name,phone', 'delivery:order_id,zone_name,driver_id,address', 'delivery.driver:id,name'])
            ->when(! $search, fn ($q) => $q->where('business_date', $request->input('date', $this->clock->today($user->branch_id))))
            ->when($request->filled('status'), fn ($q) => $q->whereIn('status', explode(',', $request->string('status'))))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')))
            ->when($request->filled('payment_status'), fn ($q) => $q->where('payment_status', $request->string('payment_status')))
            ->when($search !== '', function ($q) use ($search) {
                $phone = Phone::normalize($search);
                $q->where(fn ($w) => $w
                    ->when(ctype_digit(ltrim($search, '#')) && strlen(ltrim($search, '#')) <= 4, fn ($x) => $x->orWhere('daily_number', (int) ltrim($search, '#')))
                    ->orWhere('contact_name', 'like', "%{$search}%")
                    ->when($phone && strlen($phone) >= 4, fn ($x) => $x->orWhere('contact_phone', 'like', "%{$phone}%")));
            })
            ->orderByDesc('confirmed_at')->orderByDesc('id')
            ->paginate($this->perPage($request));

        return response()->json($orders);
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $this->authorizeView($request->user(), $order);

        return response()->json($this->detail($order, $request->user()));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:pickup,delivery'],
            'channel' => ['sometimes', 'in:counter,phone,whatsapp,other'],
            'scheduled_for' => ['nullable', 'date_format:Y-m-d H:i'],
            'notes' => ['nullable', 'string', 'max:500'],
            'customer_id' => ['nullable', 'integer'],
            'customer' => ['nullable', 'array'],
            'customer.phone' => ['nullable', 'string', 'max:20'],
            'customer.name' => ['nullable', 'string', 'max:120'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:20'],
            'delivery' => ['required_if:type,delivery', 'nullable', 'array'],
            'delivery.address_id' => ['nullable', 'integer'],
            'delivery.address' => ['nullable', 'string', 'max:255'],
            'delivery.references' => ['nullable', 'string', 'max:255'],
            'delivery.map_url' => ['nullable', 'url', 'max:500'],
            'delivery.zone_id' => ['nullable', 'integer'],
            'delivery.collect_on_delivery' => ['sometimes', 'boolean'],
            'delivery.cash_to_bring' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'delivery.save_address' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.type' => ['sometimes', 'in:product,combo'],
            'items.*.size_id' => ['required_unless:items.*.type,combo', 'nullable', 'integer'],
            'items.*.combo_id' => ['required_if:items.*.type,combo', 'nullable', 'integer'],
            'items.*.quantity' => ['sometimes', 'integer', 'between:1,99'],
            'items.*.flavors' => ['sometimes', 'array', 'max:10'],
            'items.*.flavors.*' => ['integer'],
            'items.*.extras' => ['sometimes', 'array', 'max:20'],
            'items.*.extras.*' => ['integer'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
            'items.*.parts' => ['sometimes', 'array', 'max:40'],
            'items.*.parts.*.combo_item_id' => ['required', 'integer'],
            'items.*.parts.*.flavors' => ['sometimes', 'array', 'max:10'],
            'items.*.parts.*.flavors.*' => ['integer'],
            'items.*.parts.*.extras' => ['sometimes', 'array', 'max:20'],
            'items.*.parts.*.extras.*' => ['integer'],
            'items.*.parts.*.notes' => ['nullable', 'string', 'max:255'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'discount_reason' => ['nullable', 'string', 'max:255'],
            'redeem_points' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'courtesy' => ['sometimes', 'boolean'],
            'allow_shortage' => ['sometimes', 'boolean'],
            'payments' => ['sometimes', 'array', 'max:4'],
            ...$this->paymentRules('payments.*.'),
            'approval' => ['sometimes', 'nullable', 'array'],
            'approval.username' => ['nullable', 'string', 'max:50'],
            'approval.password' => ['nullable', 'string', 'max:200'],
        ], [
            'items.required' => 'Agrega al menos un producto al pedido.',
            'items.min' => 'Agrega al menos un producto al pedido.',
            'delivery.required_if' => 'Escribe los datos de entrega.',
        ]);
        foreach (['customer.phone', 'contact_phone'] as $field) {
            $value = data_get($data, $field);
            if ($value !== null && $value !== '' && ! Phone::isValid($value)) {
                throw new BusinessRuleException('El teléfono debe tener 10 dígitos.', 'invalid_phone', 422, [], $field);
            }
        }
        $data['idempotency_key'] = $this->idempotencyKey($request)
            ?? throw new BusinessRuleException('Falta la clave de la operación. Actualiza la app.', 'idempotency_required', 422);

        $result = $this->orders->create($request->user(), $data);

        return response()->json($this->detail($result['order'], $request->user()) + ['replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
    }

    public function pay(Request $request, Order $order): JsonResponse
    {
        $this->authorizeView($request->user(), $order);
        $data = $request->validate(['payments' => ['required', 'array', 'min:1', 'max:4'], ...$this->paymentRules('payments.*.')]);
        $order = $this->orders->pay($order, $request->user(), $data['payments']);

        return response()->json($this->detail($order, $request->user()));
    }

    /** Avanza el estado: preparing, ready, out_for_delivery o completed. */
    public function status(Request $request, Order $order): JsonResponse
    {
        $this->authorizeView($request->user(), $order);
        $data = $request->validate([
            'status' => ['required', 'in:preparing,ready,out_for_delivery,completed'],
            'note' => ['nullable', 'string', 'max:255'],
            'payments' => ['sometimes', 'array', 'max:4'],
            ...$this->paymentRules('payments.*.'),
        ]);
        $order = $this->orders->transition($order, $request->user(), $data['status'], $data);

        return response()->json($this->detail($order, $request->user()));
    }

    public function cancel(Request $request, Order $order): JsonResponse
    {
        $this->authorizeView($request->user(), $order);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'approval' => ['sometimes', 'nullable', 'array'],
            'approval.username' => ['nullable', 'string', 'max:50'],
            'approval.password' => ['nullable', 'string', 'max:200'],
        ], ['reason.required' => 'Escribe por qué se cancela el pedido.']);
        $order = $this->orders->cancel($order, $request->user(), $data['reason'], $data['approval'] ?? null);

        return response()->json($this->detail($order, $request->user()));
    }

    public function assignDriver(Request $request, Order $order): JsonResponse
    {
        $this->authorizeView($request->user(), $order);
        $data = $request->validate(['driver_id' => ['present', 'nullable', 'integer']]);
        $order = $this->orders->assignDriver($order, $request->user(), $data['driver_id']);

        return response()->json($this->detail($order, $request->user()));
    }

    /** Tablero de cocina: lo que hay que preparar ahora. Sin datos de pago. */
    public function kitchen(Request $request, Settings $settings): JsonResponse
    {
        $user = $request->user();
        $showPrices = $settings->for($user->branch_id)->show_prices_in_kitchen;
        $orders = Order::query()->where('branch_id', $user->branch_id)
            ->where(fn ($q) => $q->whereIn('status', ['preparing'])
                ->orWhere(fn ($w) => $w->where('status', 'confirmed')->whereNotNull('kitchen_notified_at'))
                ->orWhere(fn ($w) => $w->where('status', 'ready')->where('ready_at', '>=', now()->subMinutes(15))))
            ->with(['items' => fn ($q) => $q->orderBy('sort_order')->with('flavors', 'extras', 'parts.flavors', 'parts.extras')])
            ->orderByRaw("FIELD(status, 'preparing', 'confirmed', 'ready')")
            ->orderByRaw('COALESCE(scheduled_for, confirmed_at)')->orderBy('id')
            ->limit(60)->get();

        return response()->json(['data' => $orders->map(fn (Order $o) => [
            'id' => $o->id, 'daily_number' => $o->daily_number, 'status' => $o->status, 'type' => $o->type,
            'scheduled_for' => $o->scheduled_for, 'confirmed_at' => $o->confirmed_at, 'preparing_at' => $o->preparing_at, 'ready_at' => $o->ready_at,
            'contact_name' => $o->contact_name, 'notes' => $o->notes,
            'items' => $o->items->whereNull('parent_item_id')->values()->map(fn ($i) => $this->kitchenItem($i, $showPrices)),
        ]), 'server_time' => now()]);
    }

    /** Tablero de reparto: pedidos a domicilio listos o en camino. */
    public function delivery(Request $request): JsonResponse
    {
        $user = $request->user();
        $orders = Order::query()->where('branch_id', $user->branch_id)->where('type', 'delivery')
            ->whereIn('status', ['confirmed', 'preparing', 'ready', 'out_for_delivery'])
            ->with(['delivery.driver:id,name', 'items' => fn ($q) => $q->whereNull('parent_item_id')->orderBy('sort_order')])
            ->when(! $user->hasPermission('delivery.assign'), fn ($q) => $q->whereHas('delivery', fn ($d) => $d->whereNull('driver_id')->orWhere('driver_id', $user->id)))
            ->orderByRaw("FIELD(status, 'out_for_delivery', 'ready', 'preparing', 'confirmed')")
            ->orderBy('confirmed_at')->orderBy('id')->limit(60)->get();

        return response()->json(['data' => $orders->map(fn (Order $o) => [
            'id' => $o->id, 'daily_number' => $o->daily_number, 'status' => $o->status,
            'contact_name' => $o->contact_name, 'contact_phone' => $o->contact_phone,
            'address' => $o->delivery->address, 'references' => $o->delivery->references, 'map_url' => $o->delivery->map_url,
            'zone' => $o->delivery->zone_name, 'driver' => $o->delivery->driver?->only(['id', 'name']),
            'collect_on_delivery' => $o->delivery->collect_on_delivery,
            'amount_to_collect' => $o->payment_status === 'paid' || $o->payment_status === 'courtesy' ? '0.00' : number_format((float) $o->total - (float) $o->paid_total, 2, '.', ''),
            'cash_to_bring' => $o->delivery->cash_to_bring,
            'items' => $o->items->map(fn ($i) => ($i->quantity > 1 ? "{$i->quantity}× " : '').$i->name),
            'notes' => $o->notes, 'ready_at' => $o->ready_at, 'dispatched_at' => $o->delivery->dispatched_at,
        ]), 'drivers' => $user->hasPermission('delivery.assign') ? $this->drivers($user->branch_id) : []]);
    }

    /** Datos para imprimir el ticket del cliente o la comanda de cocina. */
    public function receipt(Request $request, Order $order): JsonResponse
    {
        $this->authorizeView($request->user(), $order);
        $profile = BusinessProfile::query()->findOrFail($order->branch_id);

        return response()->json([
            'business' => $profile->only(['display_name', 'phone', 'whatsapp', 'address', 'receipt_footer'])
                + ['logo_url' => $profile->logo_path ? Storage::disk('public')->url($profile->logo_path) : null],
            'order' => $this->detail($order, $request->user()),
            'timezone' => $this->clock->timezone($order->branch_id),
        ]);
    }

    private function detail(Order $order, User $user): array
    {
        $order->load([
            'items' => fn ($q) => $q->whereNull('parent_item_id')->orderBy('sort_order')->with('flavors', 'extras', 'parts.flavors', 'parts.extras'),
            'delivery.driver:id,name', 'customer:id,name,phone,points_balance', 'user:id,name',
            'payments' => fn ($q) => $q->orderBy('id')->with('user:id,name'),
            'history' => fn ($q) => $q->orderBy('id')->with('user:id,name'),
        ]);
        $data = $order->toArray();
        $data['status_label'] = Orders::STATUS_LABELS[$order->status];
        $data['pending_amount'] = in_array($order->payment_status, ['paid', 'courtesy'], true) || $order->status === 'cancelled'
            ? '0.00' : number_format((float) $order->total - (float) $order->paid_total, 2, '.', '');
        $data['can'] = [
            'cancel' => $order->status !== 'completed' && $order->status !== 'cancelled',
            'pay' => ! in_array($order->payment_status, ['paid', 'courtesy'], true) && $order->status !== 'cancelled' && $user->hasPermission('pos.sell'),
        ];
        // Cocina y reparto no necesitan ver pagos ni referencias.
        if (! $user->hasPermission('pos.sell') && ! $user->hasPermission('orders.view')) {
            unset($data['payments'], $data['discount_reason']);
        }

        return $data;
    }

    private function kitchenItem($item, bool $showPrices): array
    {
        return array_filter([
            'id' => $item->id, 'name' => $item->name, 'quantity' => $item->quantity, 'notes' => $item->notes,
            'flavors' => $item->flavors->map(fn ($f) => ['name' => $f->name, 'fraction' => $f->fraction]),
            'extras' => $item->extras->map(fn ($e) => ['name' => $e->name, 'kind' => $e->kind]),
            'parts' => $item->parts->map(fn ($p) => $this->kitchenItem($p, false)),
            'line_total' => $showPrices ? $item->line_total : null,
        ], fn ($v) => $v !== null);
    }

    private function scoped(User $user): Builder
    {
        return Order::query()->where('branch_id', $user->branch_id);
    }

    private function authorizeView(User $user, Order $order): void
    {
        abort_if($order->branch_id !== $user->branch_id, 404);
    }

    private function drivers(int $branchId): array
    {
        return User::query()->where('branch_id', $branchId)->where('active', true)->orderBy('name')->get(['id', 'name', 'role_id'])
            ->filter(fn (User $u) => $u->hasPermission('delivery.use'))->map(fn ($u) => $u->only(['id', 'name']))->values()->all();
    }

    private function paymentRules(string $prefix): array
    {
        return [
            "{$prefix}method" => ['required', 'in:cash,transfer'],
            "{$prefix}amount" => ['required', 'numeric', 'gt:0', 'max:100000'],
            "{$prefix}received_amount" => ['nullable', 'numeric', 'min:0', 'max:100000'],
            "{$prefix}reference" => ['nullable', 'string', 'max:100'],
        ];
    }
}
