<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\Order;
use App\Models\User;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/**
 * Caja: un turno abierto por sucursal. El efectivo esperado al cerrar es
 * fondo inicial + cobros en efectivo + entradas − salidas.
 */
class Cash
{
    public function __construct(
        private readonly BusinessClock $clock,
        private readonly Notifier $notifier,
        private readonly Audit $audit,
    ) {}

    public function current(int $branchId, bool $lock = false): ?CashSession
    {
        return CashSession::query()->where('branch_id', $branchId)->where('status', 'open')
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    public function requireOpen(int $branchId, string $forWhat): CashSession
    {
        return $this->current($branchId, true) ?? throw new BusinessRuleException(
            "Para {$forWhat} primero abre la caja (menú Caja → Abrir caja).", 'cash_closed', 409,
        );
    }

    public function open(User $user, string $openingAmount): CashSession
    {
        return DB::transaction(function () use ($user, $openingAmount): CashSession {
            if ($this->current($user->branch_id, true)) {
                throw new BusinessRuleException('Ya hay una caja abierta. Ciérrala antes de abrir otra.', 'cash_already_open', 409);
            }

            return CashSession::query()->create([
                'branch_id' => $user->branch_id,
                'business_date' => $this->clock->today($user->branch_id),
                'opened_by' => $user->id,
                'opened_at' => now(),
                'opening_amount' => (string) Dec::money($openingAmount),
            ])->refresh();
        });
    }

    /** @return array<string, mixed> */
    public function summary(CashSession $session): array
    {
        $payments = DB::table('order_payments')->where('cash_session_id', $session->id)->whereNull('voided_at')
            ->selectRaw('method, COUNT(*) AS count, COALESCE(SUM(amount), 0) AS total')->groupBy('method')->get()->keyBy('method');
        $transfersInSession = DB::table('order_payments')
            ->where('method', 'transfer')->whereNull('voided_at')
            ->whereIn('order_id', Order::query()->where('branch_id', $session->branch_id)->select('id'))
            ->where('created_at', '>=', $session->opened_at)
            ->when($session->closed_at, fn ($q) => $q->where('created_at', '<=', $session->closed_at))
            ->selectRaw('COUNT(*) AS count, COALESCE(SUM(amount), 0) AS total')->first();
        $movements = DB::table('cash_movements')->where('cash_session_id', $session->id)->whereNull('voided_at')
            ->selectRaw('direction, COALESCE(SUM(amount), 0) AS total')->groupBy('direction')->pluck('total', 'direction');

        $cashSales = Dec::money($payments['cash']->total ?? 0);
        $in = Dec::money($movements['in'] ?? 0);
        $out = Dec::money($movements['out'] ?? 0);
        $expected = Dec::money($session->opening_amount)->plus($cashSales)->plus($in)->minus($out);

        $range = [$session->opened_at, $session->closed_at ?? now()];
        $orders = Order::query()->where('branch_id', $session->branch_id)->whereBetween('confirmed_at', $range);

        return [
            'opening_amount' => (string) Dec::money($session->opening_amount),
            'cash_sales' => (string) $cashSales,
            'cash_sales_count' => (int) ($payments['cash']->count ?? 0),
            'transfer_sales' => (string) Dec::money($transfersInSession->total ?? 0),
            'transfer_sales_count' => (int) ($transfersInSession->count ?? 0),
            'cash_in' => (string) $in,
            'cash_out' => (string) $out,
            'expected_cash' => (string) $expected,
            'orders_count' => (clone $orders)->where('status', '!=', 'cancelled')->count(),
            'cancelled_count' => (clone $orders)->where('status', 'cancelled')->count(),
            'courtesy_count' => (clone $orders)->where('payment_status', 'courtesy')->where('status', '!=', 'cancelled')->count(),
            'unpaid_orders' => (clone $orders)->whereIn('payment_status', ['unpaid', 'partial'])->where('status', '!=', 'cancelled')->count(),
        ];
    }

    public function close(CashSession $session, User $user, string $counted, ?string $notes): CashSession
    {
        return DB::transaction(function () use ($session, $user, $counted, $notes): CashSession {
            $session = CashSession::query()->lockForUpdate()->findOrFail($session->id);
            if ($session->status !== 'open') {
                throw new BusinessRuleException('Esta caja ya estaba cerrada.', 'cash_already_closed', 409);
            }
            $summary = $this->summary($session);
            $expected = Dec::money($summary['expected_cash']);
            $difference = Dec::money($counted)->minus($expected);

            $session->forceFill([
                'status' => 'closed',
                'closed_by' => $user->id,
                'closed_at' => now(),
                'expected_cash' => (string) $expected,
                'counted_cash' => (string) Dec::money($counted),
                'difference' => (string) $difference,
                'closing_notes' => $notes,
            ])->save();
            $this->audit->log($user, 'cash.closed', 'cash_session', $session->id, null, $summary + ['counted_cash' => (string) Dec::money($counted)]);

            $body = "Esperado \${$expected}, contado \$".Dec::money($counted).'.';
            $data = ['screen' => 'cash', 'cash_session_id' => $session->id];
            if ($difference->isZero()) {
                $this->notifier->notify($user->branch_id, 'cash_closed', "{$user->name} cerró la caja", $body.' Cuadró.', $data);
            } else {
                $word = $difference->isNegative() ? 'Faltan' : 'Sobran';
                $this->notifier->notify($user->branch_id, 'cash_difference', "{$word} \$".$difference->abs().' en caja', "{$user->name} cerró la caja. ".$body.($notes ? " Nota: {$notes}" : ''), $data);
                // Quien no sigue las diferencias igual se entera del cierre, una sola vez.
                $this->notifier->notify($user->branch_id, 'cash_closed', "{$user->name} cerró la caja", $body, $data, [], 'cash_difference');
            }

            return $session;
        });
    }

    public function movement(CashSession $session, User $user, string $direction, string $category, string $amount, string $description, ?int $purchaseId = null): CashMovement
    {
        if ($session->status !== 'open') {
            throw new BusinessRuleException('La caja está cerrada. Abre una caja para registrar movimientos.', 'cash_closed', 409);
        }

        return CashMovement::query()->create([
            'cash_session_id' => $session->id,
            'user_id' => $user->id,
            'direction' => $direction,
            'category' => $category,
            'amount' => (string) Dec::money($amount),
            'description' => mb_substr($description, 0, 255),
            'purchase_id' => $purchaseId,
        ]);
    }
}
