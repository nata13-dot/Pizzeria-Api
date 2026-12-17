<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Customer;
use App\Models\LoyaltyMovement;
use App\Models\Order;
use App\Support\Dec;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Puntos de lealtad. El saldo vive en customers.points_balance y cada cambio
 * deja un movimiento con el saldo resultante. Un pedido gana y canjea una sola
 * vez (índice único en la base).
 */
class Loyalty
{
    public function __construct(private readonly Settings $settings, private readonly BusinessClock $clock) {}

    public function pointValue(int $branchId): BigDecimal
    {
        return Dec::money($this->settings->for($branchId)->loyalty_point_value);
    }

    /** Puntos que gana un pedido pagado (sin contar el envío). */
    public function pointsFor(Order $order): BigDecimal
    {
        $settings = $this->settings->for($order->branch_id);
        if (! $settings->loyalty_enabled || ! $order->customer_id || $order->payment_status === 'courtesy') {
            return BigDecimal::zero();
        }
        $base = Dec::money($order->total)->minus(Dec::money($order->delivery_fee));

        return $base->dividedBy(Dec::money($settings->loyalty_amount_per_point), 0, RoundingMode::DOWN)->toScale(2);
    }

    public function earn(Order $order, ?int $userId): void
    {
        $points = $this->pointsFor($order);
        if ($points->isZero() || LoyaltyMovement::query()->where('order_id', $order->id)->where('type', 'earn')->exists()) {
            return;
        }
        $this->apply($order->branch_id, $order->customer_id, $points, 'earn', $order->id, $userId, "Pedido #{$order->daily_number}");
    }

    public function redeem(Customer $customer, BigDecimal $points, Order $order, ?int $userId): void
    {
        $this->apply($order->branch_id, $customer->id, $points->negated(), 'redeem', $order->id, $userId, "Canje en pedido #{$order->daily_number}");
    }

    /** Al cancelar: quita lo ganado y devuelve lo canjeado. */
    public function reverse(Order $order, ?int $userId): void
    {
        $movements = LoyaltyMovement::query()->where('order_id', $order->id)->whereIn('type', ['earn', 'redeem'])->get();
        foreach ($movements as $movement) {
            $type = $movement->type === 'earn' ? 'reverse_earn' : 'reverse_redeem';
            if (LoyaltyMovement::query()->where('order_id', $order->id)->where('type', $type)->exists()) {
                continue;
            }
            $customer = Customer::query()->lockForUpdate()->findOrFail($movement->customer_id);
            $points = Dec::money($movement->points)->negated();
            if ($type === 'reverse_earn') {
                // Si ya gastó esos puntos, solo se quita lo que queda.
                $points = Dec::max($points, Dec::money($customer->points_balance)->negated());
                if ($points->isZero()) {
                    continue;
                }
            }
            $this->apply($order->branch_id, $customer->id, $points, $type, $order->id, $userId, "Cancelación del pedido #{$order->daily_number}");
        }
    }

    /**
     * Vence los puntos ganados cuya fecha ya pasó y que el cliente no usó.
     * Lo que se usa (canjes, ajustes negativos, vencimientos previos) se toma
     * primero de los puntos que vencen antes, así que lo vencido es:
     * ganados ya vencidos − todo lo restado hasta hoy. Correrlo dos veces no vence de más.
     */
    public function expireDue(int $branchId, int $customerId, string $today): ?LoyaltyMovement
    {
        $customer = Customer::query()->lockForUpdate()->findOrFail($customerId);
        $movements = fn () => LoyaltyMovement::query()->where('customer_id', $customerId);
        $expired = $movements()->where('type', 'earn')->whereNotNull('expires_on')->where('expires_on', '<', $today);
        // Lo ganado ya vencido, sin lo que se quitó al cancelar esos mismos pedidos.
        $expiredEarned = Dec::money($expired->clone()->sum('points'))
            ->plus(Dec::money($movements()->where('type', 'reverse_earn')->whereIn('order_id', $expired->clone()->select('order_id'))->sum('points')));
        // Lo usado: canjes, ajustes negativos y vencimientos, menos los canjes devueltos al cancelar.
        $used = Dec::max(
            Dec::money($movements()->where('points', '<', 0)->where('type', '<>', 'reverse_earn')->sum('points'))->negated()
                ->minus(Dec::money($movements()->where('type', 'reverse_redeem')->sum('points'))),
            BigDecimal::zero(),
        );
        $due = Dec::min($expiredEarned->minus($used), Dec::money($customer->points_balance));
        if (! $due->isGreaterThan(0)) {
            return null;
        }

        return $this->apply($branchId, $customerId, $due->negated(), 'expire', null, null, 'Puntos vencidos');
    }

    public function adjust(int $branchId, Customer $customer, BigDecimal $points, string $note, int $userId): LoyaltyMovement
    {
        return $this->apply($branchId, $customer->id, $points, 'adjust', null, $userId, $note);
    }

    private function apply(int $branchId, int $customerId, BigDecimal $points, string $type, ?int $orderId, ?int $userId, string $note): LoyaltyMovement
    {
        $customer = Customer::query()->lockForUpdate()->findOrFail($customerId);
        $balance = Dec::money($customer->points_balance)->plus($points);
        if ($balance->isLessThan(0)) {
            throw new BusinessRuleException(
                "{$customer->name} solo tiene ".Dec::money($customer->points_balance).' puntos.',
                'insufficient_points', 422, [], 'redeem_points',
            );
        }
        $customer->points_balance = (string) $balance;
        $customer->save();

        $days = $this->settings->for($branchId)->loyalty_points_expire_days;

        return LoyaltyMovement::query()->create([
            'customer_id' => $customerId,
            'order_id' => $orderId,
            'user_id' => $userId,
            'type' => $type,
            'points' => (string) Dec::money($points),
            'balance_after' => (string) $balance,
            'expires_on' => $type === 'earn' && $days ? CarbonImmutable::parse($this->clock->today($branchId))->addDays((int) $days)->toDateString() : null,
            'note' => mb_substr($note, 0, 255),
        ]);
    }
}
