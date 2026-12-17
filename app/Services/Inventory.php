<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Ingredient;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Support\Dec;
use App\Support\Units;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Único lugar que cambia existencias. Reglas:
 *  - Siempre dentro de una transacción.
 *  - inventory_stock se bloquea (FOR UPDATE) en orden de id para evitar
 *    bloqueos cruzados entre ventas simultáneas.
 *  - Las salidas toman primero el lote que caduca antes (FEFO).
 *  - Cada cambio deja un movimiento con la existencia resultante.
 */
class Inventory
{
    public function __construct(private readonly StockAlerts $alerts) {}

    /**
     * Bloquea las existencias de varios insumos (crea la fila si no existe).
     *
     * @param  list<int>  $ingredientIds
     * @return array<int, BigDecimal>
     */
    public function lock(int $branchId, array $ingredientIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $ingredientIds)));
        sort($ids);
        if ($ids === []) {
            return [];
        }
        $this->assertInTransaction();

        $now = now();
        DB::table('inventory_stock')->insertOrIgnore(array_map(
            fn (int $id): array => ['branch_id' => $branchId, 'ingredient_id' => $id, 'quantity' => 0, 'updated_at' => $now],
            $ids,
        ));

        return DB::table('inventory_stock')
            ->where('branch_id', $branchId)
            ->whereIn('ingredient_id', $ids)
            ->orderBy('ingredient_id')
            ->lockForUpdate()
            ->pluck('quantity', 'ingredient_id')
            ->map(fn ($q) => Dec::qty($q))
            ->all();
    }

    /**
     * Saca cantidad de un insumo tomando lotes por FEFO.
     *
     * @param  array{order_item_id?: int, purchase_item_id?: int, production_batch_id?: int}  $refs
     * @param  bool  $allowShortage  Si falta, registra el faltante sin lote (venta autorizada).
     * @return BigDecimal Costo total de lo que salió.
     */
    public function consume(int $branchId, int $ingredientId, BigDecimal $quantity, string $type, array $refs, ?int $userId, ?string $note = null, bool $allowShortage = false): BigDecimal
    {
        $quantity = Dec::qty($quantity);
        if ($quantity->isLessThanOrEqualTo(0)) {
            return BigDecimal::zero();
        }
        $stock = $this->lock($branchId, [$ingredientId])[$ingredientId];
        $pending = $quantity;
        $cost = BigDecimal::zero();

        $batches = InventoryBatch::query()
            ->where('branch_id', $branchId)
            ->where('ingredient_id', $ingredientId)
            ->where('remaining_quantity', '>', 0)
            ->orderByRaw('expires_on IS NULL, expires_on, received_at, id')
            ->lockForUpdate()
            ->get();

        foreach ($batches as $batch) {
            if ($pending->isZero()) {
                break;
            }
            $take = Dec::min($pending, Dec::qty($batch->remaining_quantity));
            $batch->remaining_quantity = (string) Dec::qty($batch->remaining_quantity)->minus($take);
            $batch->save();
            $stock = $stock->minus($take);
            $pending = $pending->minus($take);
            $cost = $cost->plus($take->multipliedBy(Dec::cost($batch->unit_cost)));
            $this->movement($branchId, $ingredientId, $batch->id, $userId, $type, $take->negated(), $stock, $batch->unit_cost, $refs, $note);
        }

        if ($pending->isGreaterThan(0)) {
            $ingredient = Ingredient::query()->findOrFail($ingredientId);
            if (! $allowShortage) {
                throw new BusinessRuleException(
                    "No hay suficiente {$ingredient->name}: faltan ".Units::format($pending, $ingredient->unit).'.',
                    'insufficient_stock', 409,
                    ['missing' => [['ingredient_id' => $ingredientId, 'name' => $ingredient->name, 'missing' => (string) $pending, 'unit' => $ingredient->unit]]],
                );
            }
            $stock = $stock->minus($pending);
            $cost = $cost->plus($pending->multipliedBy(Dec::cost($ingredient->last_unit_cost)));
            $this->movement($branchId, $ingredientId, null, $userId, $type, $pending->negated(), $stock, $ingredient->last_unit_cost, $refs, trim(($note ?? '').' Vendido sin existencia registrada.'));
        }

        $this->saveStock($branchId, $ingredientId, $stock);

        return Dec::money($cost);
    }

    /**
     * Entrada de inventario: crea un lote nuevo.
     *
     * @param  array{purchase_item_id?: int, production_batch_id?: int}  $refs
     */
    public function receive(int $branchId, int $ingredientId, BigDecimal $quantity, BigDecimal $unitCost, string $source, string $movementType, array $refs, ?string $expiresOn, ?int $userId, ?string $note = null): InventoryBatch
    {
        $quantity = Dec::qty($quantity);
        $stock = $this->lock($branchId, [$ingredientId])[$ingredientId]->plus($quantity);

        $batch = InventoryBatch::query()->create([
            'branch_id' => $branchId,
            'ingredient_id' => $ingredientId,
            'source' => $source,
            'purchase_item_id' => $refs['purchase_item_id'] ?? null,
            'production_batch_id' => $refs['production_batch_id'] ?? null,
            'received_at' => now(),
            'expires_on' => $expiresOn,
            'initial_quantity' => (string) $quantity,
            'remaining_quantity' => (string) $quantity,
            'unit_cost' => (string) Dec::cost($unitCost),
        ]);
        $this->movement($branchId, $ingredientId, $batch->id, $userId, $movementType, $quantity, $stock, $unitCost, $refs, $note);
        $this->saveStock($branchId, $ingredientId, $stock);

        if ($unitCost->isGreaterThan(0)) {
            Ingredient::query()->whereKey($ingredientId)->update(['last_unit_cost' => (string) Dec::cost($unitCost)]);
        }

        return $batch;
    }

    /** Saca cantidad de un lote concreto (merma de un lote, cancelar una compra). */
    public function removeFromBatch(InventoryBatch $batch, BigDecimal $quantity, string $type, array $refs, ?int $userId, ?string $note = null): void
    {
        $quantity = Dec::qty($quantity);
        $stock = $this->lock($batch->branch_id, [$batch->ingredient_id])[$batch->ingredient_id];
        $batch = InventoryBatch::query()->lockForUpdate()->findOrFail($batch->id);
        if (Dec::qty($batch->remaining_quantity)->isLessThan($quantity)) {
            $ingredient = Ingredient::query()->findOrFail($batch->ingredient_id);
            throw new BusinessRuleException(
                "Ese lote de {$ingredient->name} solo tiene ".Units::format($batch->remaining_quantity, $ingredient->unit).'.',
                'batch_insufficient', 409,
            );
        }
        $batch->remaining_quantity = (string) Dec::qty($batch->remaining_quantity)->minus($quantity);
        $batch->save();
        $stock = $stock->minus($quantity);
        $this->movement($batch->branch_id, $batch->ingredient_id, $batch->id, $userId, $type, $quantity->negated(), $stock, $batch->unit_cost, $refs, $note);
        $this->saveStock($batch->branch_id, $batch->ingredient_id, $stock);
    }

    /**
     * Regresa al inventario las salidas indicadas (cancelar una venta), a los
     * mismos lotes de donde salieron.
     *
     * @param  iterable<InventoryMovement>  $movements
     */
    public function reverse(iterable $movements, string $type, ?int $userId, ?string $note = null): void
    {
        $movements = collect($movements)->filter(fn (InventoryMovement $m) => Dec::qty($m->quantity)->isLessThan(0));
        if ($movements->isEmpty()) {
            return;
        }
        $branchId = (int) $movements->first()->branch_id;
        $stocks = $this->lock($branchId, $movements->pluck('ingredient_id')->all());

        foreach ($movements as $movement) {
            $quantity = Dec::qty($movement->quantity)->abs();
            if ($movement->batch_id) {
                $batch = InventoryBatch::query()->lockForUpdate()->findOrFail($movement->batch_id);
                $batch->remaining_quantity = (string) Dec::min(
                    Dec::qty($batch->remaining_quantity)->plus($quantity),
                    Dec::qty($batch->initial_quantity),
                );
                $batch->save();
            }
            $stocks[$movement->ingredient_id] = $stocks[$movement->ingredient_id]->plus($quantity);
            $this->movement($branchId, (int) $movement->ingredient_id, $movement->batch_id, $userId, $type, $quantity,
                $stocks[$movement->ingredient_id], $movement->unit_cost, array_filter([
                    'order_item_id' => $movement->order_item_id,
                    'purchase_item_id' => $movement->purchase_item_id,
                    'production_batch_id' => $movement->production_batch_id,
                ]), $note);
        }
        foreach ($stocks as $ingredientId => $quantity) {
            $this->saveStock($branchId, (int) $ingredientId, $quantity);
        }
    }

    private function movement(int $branchId, int $ingredientId, ?int $batchId, ?int $userId, string $type, BigDecimal $quantity, BigDecimal $stockAfter, BigDecimal|string|null $unitCost, array $refs, ?string $note): void
    {
        InventoryMovement::query()->create([
            'branch_id' => $branchId,
            'ingredient_id' => $ingredientId,
            'batch_id' => $batchId,
            'user_id' => $userId,
            'type' => $type,
            'quantity' => (string) $quantity,
            'stock_after' => (string) $stockAfter,
            'unit_cost' => (string) Dec::cost($unitCost),
            'order_item_id' => $refs['order_item_id'] ?? null,
            'purchase_item_id' => $refs['purchase_item_id'] ?? null,
            'production_batch_id' => $refs['production_batch_id'] ?? null,
            'note' => $note !== null && $note !== '' ? mb_substr($note, 0, 255) : null,
        ]);
    }

    private function saveStock(int $branchId, int $ingredientId, BigDecimal $quantity): void
    {
        DB::table('inventory_stock')
            ->where('branch_id', $branchId)
            ->where('ingredient_id', $ingredientId)
            ->update(['quantity' => (string) $quantity, 'updated_at' => now()]);

        $this->alerts->queueEvaluation($branchId, $ingredientId);
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Los cambios de inventario deben hacerse dentro de una transacción.');
        }
    }
}
