<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\CashMovement;
use App\Models\Ingredient;
use App\Models\IngredientPresentation;
use App\Models\InventoryBatch;
use App\Models\Purchase;
use App\Models\User;
use App\Support\Dec;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class Purchases
{
    public function __construct(
        private readonly Inventory $inventory,
        private readonly Cash $cash,
        private readonly BusinessClock $clock,
        private readonly Audit $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  Validado por PurchaseController.
     * @return array{purchase: Purchase, replayed: bool}
     */
    public function create(User $user, array $data): array
    {
        $find = fn () => Purchase::query()->where('branch_id', $user->branch_id)->where('idempotency_key', $data['idempotency_key'])->first();
        if ($existing = $find()) {
            return ['purchase' => $existing, 'replayed' => true];
        }

        $today = $this->clock->today($user->branch_id);
        if ($data['purchased_on'] > $today) {
            throw new BusinessRuleException('La fecha de compra no puede ser futura.', 'future_date', 422, [], 'purchased_on');
        }

        try {
            $purchase = DB::transaction(function () use ($user, $data, $today): Purchase {
                $purchase = Purchase::query()->create([
                    'branch_id' => $user->branch_id,
                    'supplier_id' => $data['supplier_id'] ?? null,
                    'user_id' => $user->id,
                    'idempotency_key' => $data['idempotency_key'],
                    'purchased_on' => $data['purchased_on'],
                    'paid_with' => $data['paid_with'],
                    'notes' => $data['notes'] ?? null,
                ]);

                $total = BigDecimal::zero();
                $ingredients = Ingredient::query()->whereIn('id', array_column($data['items'], 'ingredient_id'))->get()->keyBy('id');
                foreach ($data['items'] as $i => $row) {
                    $ingredient = $ingredients[$row['ingredient_id']];
                    if (! $ingredient->active) {
                        throw new BusinessRuleException("{$ingredient->name} está desactivado. Actívalo antes de comprarlo.", 'inactive_ingredient', 422, [], "items.{$i}.ingredient_id");
                    }
                    [$quantity, $presentation, $presentationQty] = $this->quantity($ingredient, $row, $i);
                    $lineTotal = isset($row['total_cost'])
                        ? Dec::money($row['total_cost'])
                        : Dec::money(Dec::of($row['unit_price'])->multipliedBy($presentationQty ?? $quantity));
                    $unitCost = Dec::div($lineTotal, $quantity);
                    $expires = $row['expires_on'] ?? ($ingredient->shelf_life_days
                        ? CarbonImmutable::parse($today)->addDays($ingredient->shelf_life_days)->toDateString() : null);

                    $item = $purchase->items()->create([
                        'ingredient_id' => $ingredient->id,
                        'presentation_id' => $presentation?->id,
                        'presentation_quantity' => $presentationQty ? (string) $presentationQty : null,
                        'quantity' => (string) $quantity,
                        'total_cost' => (string) $lineTotal,
                        'unit_cost' => (string) $unitCost,
                        'expires_on' => $expires,
                    ]);
                    $this->inventory->receive($user->branch_id, $ingredient->id, $quantity, $unitCost, 'purchase', 'purchase', ['purchase_item_id' => $item->id], $expires, $user->id);
                    if ($presentation && $presentationQty) {
                        $presentation->update(['last_price' => (string) Dec::money(Dec::div($lineTotal, $presentationQty, 2))]);
                    }
                    $total = $total->plus($lineTotal);
                }

                $purchase->update(['total' => (string) Dec::money($total)]);
                if ($data['paid_with'] === 'cash_register') {
                    $session = $this->cash->requireOpen($user->branch_id, 'pagar una compra con dinero de la caja');
                    $supplier = $purchase->supplier?->name;
                    $this->cash->movement($session, $user, 'out', 'purchase', (string) Dec::money($total), 'Compra'.($supplier ? " a {$supplier}" : ' sin proveedor')." #{$purchase->id}", $purchase->id);
                }

                return $purchase;
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($existing = $find()) {
                return ['purchase' => $existing, 'replayed' => true];
            }
            throw $e;
        }

        return ['purchase' => $purchase, 'replayed' => false];
    }

    /** Cancela una compra si su mercancía no se ha usado. */
    public function cancel(Purchase $purchase, User $user, string $reason): Purchase
    {
        return DB::transaction(function () use ($purchase, $user, $reason): Purchase {
            $purchase = Purchase::query()->lockForUpdate()->findOrFail($purchase->id);
            if ($purchase->status === 'cancelled') {
                return $purchase;
            }
            $batches = InventoryBatch::query()->whereIn('purchase_item_id', $purchase->items()->select('id'))->lockForUpdate()->get();
            foreach ($batches as $batch) {
                if (! Dec::qty($batch->remaining_quantity)->isEqualTo(Dec::qty($batch->initial_quantity))) {
                    throw new BusinessRuleException(
                        'Ya se usó parte de esta compra, así que no se puede cancelar. Si algo salió mal, registra una merma o un conteo en Inventario.',
                        'purchase_used', 409,
                    );
                }
            }
            foreach ($batches as $batch) {
                $this->inventory->removeFromBatch($batch, Dec::qty($batch->initial_quantity), 'purchase_cancel', ['purchase_item_id' => $batch->purchase_item_id], $user->id, $reason);
            }
            CashMovement::query()->where('purchase_id', $purchase->id)->whereNull('voided_at')->update(['voided_by' => $user->id, 'voided_at' => now()]);
            $purchase->forceFill(['status' => 'cancelled', 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 255)])->save();
            $this->audit->log($user, 'purchase.cancelled', 'purchase', $purchase->id, null, ['reason' => $reason]);

            return $purchase;
        });
    }

    /**
     * "Comprar lo que falta": insumos por debajo del mínimo, con la cantidad
     * para llegar al doble del mínimo, redondeada a la presentación de compra.
     *
     * @return list<array<string, mixed>>
     */
    public function suggestions(int $branchId): array
    {
        $rows = Ingredient::query()
            ->with(['presentations' => fn ($q) => $q->where('active', true)->with('supplier:id,name')->orderByDesc('updated_at')])
            ->leftJoin('inventory_stock as s', fn ($j) => $j->on('s.ingredient_id', '=', 'ingredients.id')->where('s.branch_id', $branchId))
            ->where('ingredients.active', true)->where('ingredients.min_stock', '>', 0)
            ->whereRaw('COALESCE(s.quantity, 0) < ingredients.min_stock')
            ->orderBy('ingredients.name')
            ->get(['ingredients.*', DB::raw('COALESCE(s.quantity, 0) AS stock_quantity')]);

        return $rows->map(function (Ingredient $ingredient): array {
            $stock = Dec::qty($ingredient->stock_quantity);
            $need = Dec::qty($ingredient->min_stock)->multipliedBy(2)->minus(Dec::max($stock, BigDecimal::zero()));
            $presentation = $ingredient->presentations->first();
            $packs = $presentation ? $need->dividedBy(Dec::qty($presentation->content_quantity), 0, RoundingMode::UP) : null;

            return [
                'ingredient_id' => $ingredient->id,
                'name' => $ingredient->name,
                'unit' => $ingredient->unit,
                'stock' => (string) $stock,
                'min_stock' => (string) Dec::qty($ingredient->min_stock),
                'status' => $stock->isLessThanOrEqualTo(0) ? 'out' : 'low',
                'suggested_quantity' => (string) Dec::qty($need),
                'presentation' => $presentation ? [
                    'id' => $presentation->id,
                    'name' => $presentation->name,
                    'content_quantity' => (string) Dec::qty($presentation->content_quantity),
                    'suggested_count' => (int) (string) $packs,
                    'last_price' => $presentation->last_price,
                    'supplier' => $presentation->supplier?->name,
                ] : null,
            ];
        })->values()->all();
    }

    /** @return array{0: BigDecimal, 1: ?IngredientPresentation, 2: ?BigDecimal} */
    private function quantity(Ingredient $ingredient, array $row, int $i): array
    {
        if (! empty($row['presentation_id'])) {
            $presentation = IngredientPresentation::query()->find($row['presentation_id']);
            if (! $presentation || $presentation->ingredient_id !== $ingredient->id) {
                throw new BusinessRuleException("Esa presentación no corresponde a {$ingredient->name}.", 'invalid_presentation', 422, [], "items.{$i}.presentation_id");
            }
            $count = Dec::qty($row['presentation_quantity'] ?? 0);
            if ($count->isLessThanOrEqualTo(0)) {
                throw new BusinessRuleException('Escribe cuántas presentaciones compraste.', 'quantity_required', 422, [], "items.{$i}.presentation_quantity");
            }

            return [Dec::qty($count->multipliedBy(Dec::qty($presentation->content_quantity))), $presentation, $count];
        }
        $quantity = Dec::qty($row['quantity'] ?? 0);
        if ($quantity->isLessThanOrEqualTo(0)) {
            throw new BusinessRuleException('Escribe la cantidad comprada.', 'quantity_required', 422, [], "items.{$i}.quantity");
        }

        return [$quantity, null, null];
    }
}
