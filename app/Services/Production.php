<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Ingredient;
use App\Models\ProductionBatch;
use App\Models\ProductionRecipe;
use App\Models\User;
use App\Support\Dec;
use App\Support\Units;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Elaborar insumos (masa, salsa): gasta ingredientes y crea un lote del resultado. */
class Production
{
    public function __construct(private readonly Inventory $inventory, private readonly BusinessClock $clock) {}

    /** @return array{batch: ProductionBatch, replayed: bool} */
    public function produce(User $user, ProductionRecipe $recipe, string $batches, string $key, ?string $notes): array
    {
        $find = fn () => ProductionBatch::query()->where('branch_id', $user->branch_id)->where('idempotency_key', $key)->first();
        if ($existing = $find()) {
            return ['batch' => $existing, 'replayed' => true];
        }
        if (! $recipe->active) {
            throw new BusinessRuleException('Esta receta de producción está desactivada.', 'inactive_recipe', 422);
        }
        $multiplier = Dec::qty($batches);
        $recipe->load('items', 'output');
        if ($recipe->items->isEmpty()) {
            throw new BusinessRuleException('Esta receta no tiene ingredientes. Complétala antes de producir.', 'recipe_missing', 422);
        }

        try {
            $batch = DB::transaction(function () use ($user, $recipe, $multiplier, $key, $notes): ProductionBatch {
                $needs = $recipe->items->mapWithKeys(fn ($i) => [$i->ingredient_id => Dec::qty(Dec::qty($i->quantity)->multipliedBy($multiplier))])->all();
                $stock = $this->inventory->lock($user->branch_id, array_merge(array_keys($needs), [$recipe->output_ingredient_id]));
                $missing = [];
                $names = Ingredient::query()->whereIn('id', array_keys($needs))->get()->keyBy('id');
                foreach ($needs as $id => $qty) {
                    if ($qty->isGreaterThan($stock[$id])) {
                        $missing[] = $names[$id]->name.' (faltan '.Units::format($qty->minus(Dec::max($stock[$id], BigDecimal::zero())), $names[$id]->unit).')';
                    }
                }
                if ($missing !== []) {
                    throw new BusinessRuleException('No alcanza para producir: '.implode(', ', $missing).'. Registra la compra o produce menos.', 'insufficient_stock', 409);
                }

                $output = Dec::qty(Dec::qty($recipe->yield_quantity)->multipliedBy($multiplier));
                $today = $this->clock->today($user->branch_id);
                $batch = ProductionBatch::query()->create([
                    'branch_id' => $user->branch_id,
                    'production_recipe_id' => $recipe->id,
                    'user_id' => $user->id,
                    'idempotency_key' => $key,
                    'batches' => (string) $multiplier,
                    'output_quantity' => (string) $output,
                    'produced_at' => now(),
                    'expires_on' => CarbonImmutable::parse($today)->addDays($recipe->shelf_life_days)->toDateString(),
                    'notes' => $notes,
                ]);

                $cost = BigDecimal::zero();
                ksort($needs);
                foreach ($needs as $id => $qty) {
                    $cost = $cost->plus($this->inventory->consume($user->branch_id, (int) $id, $qty, 'production_use', ['production_batch_id' => $batch->id], $user->id));
                }
                $unitCost = Dec::div($cost, $output);
                $batch->update(['unit_cost' => (string) $unitCost]);
                $this->inventory->receive($user->branch_id, $recipe->output_ingredient_id, $output, $unitCost, 'production', 'production_output',
                    ['production_batch_id' => $batch->id], $batch->expires_on->toDateString(), $user->id);

                return $batch;
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($existing = $find()) {
                return ['batch' => $existing, 'replayed' => true];
            }
            throw $e;
        }

        return ['batch' => $batch, 'replayed' => false];
    }
}
