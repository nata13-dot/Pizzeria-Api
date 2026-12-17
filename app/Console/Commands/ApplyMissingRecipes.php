<?php

namespace App\Console\Commands;

use App\Services\CatalogCache;
use App\Support\Dec;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Agrega las recetas de database/data/recetas_complementarias.php a un catálogo ya importado.
 * Solo escribe donde falta la receta: nunca cambia ni borra una receta existente.
 */
class ApplyMissingRecipes extends Command
{
    protected $signature = 'pizzeria:completar-recetas {--simular : Muestra lo que haría sin guardar nada}';

    protected $description = 'Agrega las recetas que faltaban en el sistema anterior, sin tocar las que ya existen';

    public function handle(): int
    {
        $data = require database_path('data/recetas_complementarias.php');
        $ingredients = DB::table('ingredients')->pluck('id', 'name');
        $now = now()->utc()->format('Y-m-d H:i:s');
        $done = [];
        $skipped = [];

        $size = fn (string $product, string $name) => DB::table('product_sizes as s')->join('products as p', 'p.id', '=', 's.product_id')
            ->where('p.name', $product)->where('s.name', $name)->value('s.id');
        $rows = function (array $items, string $label) use ($ingredients, &$skipped): ?array {
            $out = [];
            foreach ($items as $name => $qty) {
                if (! isset($ingredients[$name])) {
                    $skipped[] = "{$label}: no existe el insumo «{$name}».";

                    return null;
                }
                $out[(int) $ingredients[$name]] = (string) Dec::qty($qty);
            }

            return $out;
        };

        DB::beginTransaction();
        try {
            foreach ($data['sabores'] ?? [] as $product => $flavors) {
                foreach ($flavors as $flavorName => $sizes) {
                    $flavorId = DB::table('flavors as f')->join('products as p', 'p.id', '=', 'f.product_id')
                        ->where('p.name', $product)->where('f.name', $flavorName)->value('f.id');
                    foreach ($sizes as $sizeName => $items) {
                        $label = "{$product} {$sizeName} · {$flavorName}";
                        $sizeId = $size($product, $sizeName);
                        if (! $flavorId || ! $sizeId) {
                            $skipped[] = "{$label}: no existe en el menú.";

                            continue;
                        }
                        if (DB::table('flavor_recipe_items')->where('flavor_id', $flavorId)->where('size_id', $sizeId)->exists()) {
                            $skipped[] = "{$label}: ya tiene receta; no se cambió.";

                            continue;
                        }
                        if (! DB::table('size_recipe_items')->where('size_id', $sizeId)->exists()) {
                            $skipped[] = "{$label}: el tamaño no tiene base; no se aplicó.";

                            continue;
                        }
                        foreach ($rows($items, $label) ?? [] as $ingredientId => $qty) {
                            DB::table('flavor_recipe_items')->insert([
                                'flavor_id' => $flavorId, 'size_id' => $sizeId, 'ingredient_id' => $ingredientId,
                                'quantity' => $qty, 'created_at' => $now, 'updated_at' => $now,
                            ]);
                            $done[$label] = true;
                        }
                    }
                }
            }

            foreach ($data['tamaños'] ?? [] as $product => $sizes) {
                foreach ($sizes as $sizeName => $items) {
                    $label = "{$product} {$sizeName}";
                    $sizeId = $size($product, $sizeName);
                    if (! $sizeId) {
                        $skipped[] = "{$label}: no existe en el menú.";

                        continue;
                    }
                    if (DB::table('size_recipe_items')->where('size_id', $sizeId)->exists()) {
                        $skipped[] = "{$label}: ya tiene receta; no se cambió.";

                        continue;
                    }
                    foreach ($rows($items, $label) ?? [] as $ingredientId => $qty) {
                        DB::table('size_recipe_items')->insert([
                            'size_id' => $sizeId, 'ingredient_id' => $ingredientId,
                            'quantity' => $qty, 'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $done[$label] = true;
                    }
                }
            }

            $this->option('simular') ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('No se agregó ninguna receta. '.$e->getMessage());

            return self::FAILURE;
        }

        if (! $this->option('simular') && $done !== []) {
            app(CatalogCache::class)->bump();
        }
        $this->info(($this->option('simular') ? 'Simulación: se agregarían ' : 'Se agregaron ').count($done).' recetas.');
        foreach (array_keys($done) as $label) {
            $this->line("  ✓ {$label}");
        }
        foreach ($skipped as $line) {
            $this->line("  · {$line}");
        }

        return self::SUCCESS;
    }
}
