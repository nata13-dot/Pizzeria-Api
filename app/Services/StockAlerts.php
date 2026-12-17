<?php

namespace App\Services;

use App\Models\Ingredient;
use App\Models\InventoryBatch;
use App\Models\StockAlert;
use App\Support\Dec;
use App\Support\Units;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Abre y cierra alertas de inventario. Cada alerta avisa por push una sola vez
 * mientras esté abierta; se cierra sola cuando el problema se resuelve.
 */
class StockAlerts
{
    /** @var array<int, array<int, true>> branch => ingredientes pendientes */
    private array $pending = [];

    public function __construct(private readonly Notifier $notifier, private readonly BusinessClock $clock) {}

    /** Se llama en cada cambio de existencia; evalúa una vez al confirmar la transacción. */
    public function queueEvaluation(int $branchId, int $ingredientId): void
    {
        $first = $this->pending === [];
        $this->pending[$branchId][$ingredientId] = true;
        if ($first) {
            DB::afterCommit(function (): void {
                $pending = $this->pending;
                $this->pending = [];
                foreach ($pending as $branchId => $ids) {
                    $this->evaluateLevels((int) $branchId, array_keys($ids));
                }
            });
        }
    }

    /** @param list<int> $ingredientIds */
    public function evaluateLevels(int $branchId, array $ingredientIds): void
    {
        $ingredients = Ingredient::query()->whereIn('id', $ingredientIds)->get()->keyBy('id');
        $stock = DB::table('inventory_stock')->where('branch_id', $branchId)->whereIn('ingredient_id', $ingredientIds)->pluck('quantity', 'ingredient_id');
        $newLines = [];

        foreach ($ingredients as $ingredient) {
            $quantity = Dec::qty($stock[$ingredient->id] ?? 0);
            $min = Dec::qty($ingredient->min_stock);
            $wanted = match (true) {
                ! $ingredient->active || $min->isZero() => null,
                $quantity->isLessThanOrEqualTo(0) => 'out',
                $quantity->isLessThan($min) => 'low',
                default => null,
            };

            StockAlert::query()->where('branch_id', $branchId)->where('ingredient_id', $ingredient->id)
                ->whereIn('type', ['low', 'out'])->whereNull('resolved_at')
                ->when($wanted, fn ($q) => $q->where('type', '!=', $wanted))
                ->update(['resolved_at' => now()]);

            if ($wanted && $this->open($branchId, $ingredient->id, null, $wanted)) {
                $newLines[] = $wanted === 'out'
                    ? "{$ingredient->name}: agotado"
                    : "{$ingredient->name}: quedan ".Units::format($quantity, $ingredient->unit);
            }
        }

        if ($newLines !== []) {
            $this->notifier->notify($branchId, 'stock_low',
                count($newLines) === 1 ? 'Hay que comprar un insumo' : 'Hay que comprar '.count($newLines).' insumos',
                implode("\n", $newLines), ['screen' => 'inventory']);
        }
    }

    /** Revisión programada de caducidades (cada hora). */
    public function checkExpiry(int $branchId): void
    {
        $today = $this->clock->today($branchId);
        StockAlert::query()->where('branch_id', $branchId)->whereNull('resolved_at')->whereNotNull('batch_id')
            ->whereIn('batch_id', InventoryBatch::query()->where('remaining_quantity', '<=', 0)->select('id'))
            ->update(['resolved_at' => now()]);

        $batches = InventoryBatch::query()
            ->with('ingredient.category')
            ->where('branch_id', $branchId)
            ->where('remaining_quantity', '>', 0)
            ->whereNotNull('expires_on')
            ->where('expires_on', '<=', now()->addDays(30)->toDateString())
            ->get();
        $newLines = [];

        foreach ($batches as $batch) {
            $ingredient = $batch->ingredient;
            $alertDays = (int) ($ingredient->expiry_alert_days ?? $ingredient->category?->expiry_alert_days ?? 3);
            $expires = $batch->expires_on->toDateString();
            $type = match (true) {
                $expires < $today => 'expired',
                $expires <= CarbonImmutable::parse($today)->addDays($alertDays)->toDateString() => 'expiring',
                default => null,
            };
            if (! $type) {
                continue;
            }
            if ($type === 'expired') {
                StockAlert::query()->where('batch_id', $batch->id)->where('type', 'expiring')->whereNull('resolved_at')->update(['resolved_at' => now()]);
            }
            if ($this->open($branchId, $ingredient->id, $batch->id, $type)) {
                $amount = Units::format($batch->remaining_quantity, $ingredient->unit);
                $newLines[] = $type === 'expired'
                    ? "{$ingredient->name} ({$amount}) ya caducó"
                    : "{$ingredient->name} ({$amount}) caduca el ".$batch->expires_on->format('d/m');
            }
        }

        if ($newLines !== []) {
            $this->notifier->notify($branchId, 'stock_expiring', 'Revisa caducidades', implode("\n", $newLines), ['screen' => 'inventory']);
        }
    }

    /** Abre la alerta si no hay una igual abierta. Devuelve true si es nueva. */
    private function open(int $branchId, int $ingredientId, ?int $batchId, string $type): bool
    {
        return DB::table('stock_alerts')->insertOrIgnore([
            'branch_id' => $branchId,
            'ingredient_id' => $ingredientId,
            'batch_id' => $batchId,
            'type' => $type,
            'opened_at' => now(),
            'notified_at' => now(),
        ]) === 1;
    }
}
