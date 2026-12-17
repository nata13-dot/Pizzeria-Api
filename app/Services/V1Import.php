<?php

namespace App\Services;

use App\Support\Dec;
use Brick\Math\BigDecimal;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Pasa el catálogo, los insumos, las recetas y los ajustes del sistema anterior (v1) a la v2.
 * Lee la v1 en modo de solo lectura y escribe todo en una sola transacción: o entra completo o no entra nada.
 * No pasa ventas, clientes, usuarios ni existencias.
 */
class V1Import
{
    /** Categorías de insumo de la v1 → categorías que ya trae la v2. */
    private const INGREDIENT_CATEGORIES = [
        'Lácteo' => 'Lácteos y quesos', 'Embutido' => 'Carnes y embutidos', 'Carne' => 'Carnes y embutidos',
        'Salsa' => 'Salsas y aderezos', 'Harina' => 'Harinas y masas', 'Masa' => 'Harinas y masas',
        'Vegetal' => 'Verduras y frutas', 'Desechable' => 'Empaques y desechables', 'Bebida' => 'Bebidas',
        'Otro' => 'Otros',
    ];

    /** @var list<string> */
    public array $warnings = [];

    /** @var array<string,int> */
    public array $counts = [];

    /** @var list<string> archivos escritos, para borrarlos si la transacción falla */
    private array $files = [];

    private ConnectionInterface $v1;

    private int $branchId;

    private string $now;

    /** @var array<int,int> v1 → v2 */
    private array $ingredientMap = [];

    /** @var array<int,BigDecimal> factor de la unidad de la v1 (kg → 1000) por insumo v1 */
    private array $factor = [];

    /** @var array<int,int> */
    private array $sizeMap = [];

    /** @var array<string,mixed>|null recetas que la v1 no tenía */
    private ?array $supplements = null;

    /** @var array<int,int> */
    private array $flavorMap = [];

    public function __construct(private readonly bool $dryRun = false) {}

    public function run(): void
    {
        $this->v1 = DB::connection('v1');
        $this->v1->statement('SET SESSION TRANSACTION READ ONLY');
        $this->now = now()->utc()->format('Y-m-d H:i:s');

        $branch = DB::table('branches')->orderBy('id')->first();
        if (! $branch) {
            throw new RuntimeException('La base nueva no tiene sucursal. Ejecuta primero: php artisan migrate');
        }
        $this->branchId = (int) $branch->id;
        $v1Branch = (int) $this->v1->table('branches')->orderBy('id')->value('id');

        foreach (['products', 'ingredients', 'combos', 'extras'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException("La base nueva ya tiene datos en «{$table}». La importación solo se hace una vez, sobre una base recién creada.");
            }
        }

        DB::beginTransaction();
        try {
            $this->ingredients($v1Branch);
            $this->production($v1Branch);
            $this->catalog($v1Branch);
            $this->extras($v1Branch);
            $this->combos($v1Branch);
            $this->settings($v1Branch);
            // Simulación: se deshace todo y no se guarda nada.
            $this->dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Storage::disk('public')->delete($this->files);
            throw $e;
        }

        if (! $this->dryRun) {
            app(CatalogCache::class)->bump();
            app(Settings::class)->forget($this->branchId);
        }
    }

    private function count(string $key, int $n = 1): void
    {
        $this->counts[$key] = ($this->counts[$key] ?? 0) + $n;
    }

    private function stamp(array $row): array
    {
        return $row + ['created_at' => $this->now, 'updated_at' => $this->now];
    }

    // ---------------------------------------------------------------- Insumos

    private function ingredients(int $v1Branch): void
    {
        $categories = DB::table('ingredient_categories')->pluck('id', 'name');
        $types = $this->v1->table('ingredient_types')->pluck('name', 'id');
        $units = $this->v1->table('units')->get()->keyBy('id');
        $produced = $this->v1->table('production_recipes')->where('branch_id', $v1Branch)->where('active', 1)->pluck('name')
            ->map(fn ($n) => mb_strtolower(trim($n)))->all();
        $lastCost = $this->v1->table('inventory_batches as b')
            ->select('b.ingredient_id', 'b.unit_cost')
            ->whereRaw('b.id = (SELECT b2.id FROM inventory_batches b2 WHERE b2.ingredient_id = b.ingredient_id ORDER BY b2.received_at DESC, b2.id DESC LIMIT 1)')
            ->pluck('unit_cost', 'ingredient_id');

        $rows = $this->v1->table('ingredients')->where('branch_id', $v1Branch)->where('active', 1)->orderBy('id')->get();
        foreach ($rows as $row) {
            $unit = $units[$row->base_unit_id] ?? null;
            [$v2Unit, $factor] = match ($unit?->dimension) {
                'mass' => ['g', Dec::of($unit->base_factor)],
                'volume' => ['ml', Dec::of($unit->base_factor)],
                default => ['pza', BigDecimal::one()],
            };
            if ($unit && $unit->dimension !== 'count' && ! $factor->isEqualTo(1)) {
                $this->warnings[] = "Insumo «{$row->name}»: estaba en {$unit->symbol}; ahora se maneja en {$v2Unit} (mínimo multiplicado por {$factor->strippedOfTrailingZeros()}). Revisa que el mínimo tenga sentido.";
            }

            $typeName = $types[$row->ingredient_type_id] ?? 'Otro';
            $categoryName = self::INGREDIENT_CATEGORIES[$typeName] ?? $typeName;
            if (! isset($categories[$categoryName])) {
                $categories[$categoryName] = DB::table('ingredient_categories')->insertGetId($this->stamp([
                    'name' => $categoryName, 'expiry_alert_days' => 3, 'sort_order' => 9,
                ]));
                $this->count('categorías de insumo nuevas');
            }

            $cost = isset($lastCost[$row->id]) ? Dec::div(Dec::of($lastCost[$row->id]), $factor) : BigDecimal::zero();
            $this->ingredientMap[$row->id] = DB::table('ingredients')->insertGetId($this->stamp([
                'category_id' => $categories[$categoryName],
                'name' => trim($row->name),
                'unit' => $v2Unit,
                'min_stock' => (string) Dec::qty(Dec::of($row->minimum_stock)->multipliedBy($factor)),
                'shelf_life_days' => $row->shelf_life_days,
                'is_produced' => in_array(mb_strtolower(trim($row->name)), $produced, true) ? 1 : 0,
                'last_unit_cost' => (string) $cost,
            ]));
            $this->factor[$row->id] = $factor;
            $this->count('insumos');
        }
    }

    /** Cantidad de la v1 (en la unidad del insumo) → unidad base de la v2. */
    private function qty(int $v1Ingredient, mixed $quantity): ?BigDecimal
    {
        if (! isset($this->ingredientMap[$v1Ingredient])) {
            return null;
        }

        return Dec::qty(Dec::of($quantity)->multipliedBy($this->factor[$v1Ingredient]));
    }

    // ------------------------------------------------------------- Producción

    private function production(int $v1Branch): void
    {
        $units = $this->v1->table('units')->pluck('base_factor', 'id');
        $byName = DB::table('ingredients')->where('is_produced', 1)->pluck('id', 'name')
            ->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id]);

        $recipes = $this->v1->table('production_recipes')->where('branch_id', $v1Branch)->where('active', 1)->orderBy('id')->get();
        foreach ($recipes as $recipe) {
            $output = $byName[mb_strtolower(trim($recipe->name))] ?? null;
            if (! $output) {
                $this->warnings[] = "Receta de producción «{$recipe->name}»: no hay un insumo con el mismo nombre; no se pasó.";

                continue;
            }
            $id = DB::table('production_recipes')->insertGetId($this->stamp([
                'output_ingredient_id' => $output,
                'name' => trim($recipe->name),
                'yield_quantity' => (string) Dec::qty(Dec::of($recipe->yield_quantity)->multipliedBy(Dec::of($units[$recipe->yield_unit_id] ?? 1))),
                'shelf_life_days' => max(1, (int) $recipe->shelf_life_days),
            ]));
            $items = $this->v1->table('production_recipe_items')->where('production_recipe_id', $recipe->id)->get();
            foreach ($items as $item) {
                $qty = $this->qty((int) $item->ingredient_id, $item->quantity);
                if ($qty === null || ! $qty->isPositive()) {
                    continue;
                }
                DB::table('production_recipe_items')->insert([
                    'production_recipe_id' => $id, 'ingredient_id' => $this->ingredientMap[$item->ingredient_id], 'quantity' => (string) $qty,
                ]);
            }
            $this->count('recetas de producción');
        }
    }

    // --------------------------------------------------------------- Catálogo

    private function catalog(int $v1Branch): void
    {
        $settings = $this->v1->table('settings')->where('branch_id', $v1Branch)->pluck('value', 'key');
        $wingExtra = Dec::money($settings['additional_wing_flavor_extra'] ?? 0);
        $maxWing = max(1, (int) ($settings['max_wing_flavors'] ?? 2));

        $categoryMap = [];
        foreach ($this->v1->table('product_categories')->where('branch_id', $v1Branch)->orderBy('sort_order')->orderBy('id')->get() as $i => $cat) {
            $categoryMap[$cat->id] = DB::table('product_categories')->insertGetId($this->stamp([
                'name' => trim($cat->name), 'sort_order' => $i + 1, 'active' => (int) $cat->active,
            ]));
            $this->count('categorías');
        }
        $fallback = $categoryMap[array_key_last($categoryMap)] ?? DB::table('product_categories')->insertGetId($this->stamp(['name' => 'Otros', 'sort_order' => 1]));
        $fallbackName = DB::table('product_categories')->where('id', $fallback)->value('name');

        $products = $this->v1->table('products')->where('branch_id', $v1Branch)->orderBy('id')->get();
        foreach ($products as $p) {
            if (! $p->active) {
                $this->warnings[] = "Producto «{$p->name}»: estaba desactivado; no se pasó.";

                continue;
            }
            if (str_contains(mb_strtolower((string) $p->description), 'prueba')) {
                $this->warnings[] = "Producto «{$p->name}»: es de pruebas («{$p->description}»); no se pasó.";

                continue;
            }
            $category = $categoryMap[$p->product_category_id] ?? null;
            if (! $category) {
                $category = $fallback;
                $this->warnings[] = "Producto «{$p->name}»: no tenía categoría; quedó en «{$fallbackName}».";
            }

            $productId = DB::table('products')->insertGetId($this->stamp([
                'category_id' => $category,
                'name' => trim($p->name),
                'description' => $p->description ? Str::limit(trim($p->description), 497) : null,
                'image_path' => $this->image($p->image_data_uri, 'products'),
                'sort_order' => (int) $p->id,
            ]));
            $this->count('productos');

            $flavors = $this->v1->table('product_flavors')->where('product_id', $p->id)->where('active', 1)->orderBy('id')->get();
            $flavorIds = [];
            foreach ($flavors as $i => $f) {
                $flavorIds[(int) $f->id] = $this->flavorMap[$f->id] = DB::table('flavors')->insertGetId($this->stamp([
                    'product_id' => $productId, 'name' => trim($f->name), 'sort_order' => $i + 1,
                ]));
                $this->count('sabores');
            }

            $sizes = $this->v1->table('product_variants')->where('product_id', $p->id)->orderBy('id')->get();
            $order = 0;
            $ownBySize = [];
            foreach ($sizes as $v) {
                if (! $v->active) {
                    $this->warnings[] = "«{$p->name} {$v->name}»: tamaño desactivado; no se pasó.";

                    continue;
                }
                $wings = $p->type === 'wings';
                $max = $flavorIds === [] ? 0 : max(1, (int) $v->max_flavors);
                if ($wings) {
                    $max = min($max, $maxWing);
                }
                $min = $flavorIds === [] ? 0 : min($max, max(1, (int) ($v->required_flavors ?? 1)));
                $sizeId = DB::table('product_sizes')->insertGetId($this->stamp([
                    'product_id' => $productId,
                    'name' => trim($v->name),
                    'price' => (string) Dec::money($v->price),
                    'min_flavors' => $min,
                    'max_flavors' => $max,
                    // Alitas: cada sabor después del primero cuesta aparte. Lo demás: el precio ya incluye todos.
                    'included_flavors' => $wings ? 1 : max(1, $max),
                    'extra_flavor_price' => $wings ? (string) $wingExtra : '0.00',
                    'allows_half_and_half' => $p->type === 'pizza' && $v->allows_half_and_half && $max >= 2 ? 1 : 0,
                    'sort_order' => ++$order,
                ]));
                $this->sizeMap[$v->id] = $sizeId;
                $this->count('tamaños');
                $ownBySize[$sizeId] = $this->recipes($p->name, $v, $sizeId, $flavorIds);
            }

            // Un sabor es «solo la base» si en ningún tamaño lleva algo propio y tiene receta en todos.
            foreach ($flavorIds as $v1Flavor => $flavorId) {
                $states = array_map(fn ($own) => $own[$v1Flavor] ?? 'none', $ownBySize);
                if ($states !== [] && ! in_array('none', $states, true) && ! in_array('items', $states, true)) {
                    DB::table('flavors')->where('id', $flavorId)->update(['base_only' => 1]);
                } elseif (in_array('items', $states, true) && in_array('base', $states, true)) {
                    $this->warnings[] = "Sabor «{$p->name} · ".DB::table('flavors')->where('id', $flavorId)->value('name').'»: en algún tamaño es igual a la base y en otro no; revisa su receta en esos tamaños.';
                }
            }
        }
    }

    /**
     * La v1 guardaba una receta completa por tamaño y sabor. La v2 separa lo común del tamaño (base)
     * de lo que agrega cada sabor. Base = lo que todos los sabores con receta comparten, con la cantidad más baja.
     *
     * @param  array<int,int>  $flavorIds  sabor v1 → sabor v2
     * @return array<int,'items'|'base'> por sabor v1: si quedó con ingredientes propios o solo con la base
     */
    private function recipes(string $productName, object $variant, int $sizeId, array $flavorIds): array
    {
        $recipes = $this->v1->table('recipes')->where('product_variant_id', $variant->id)->where('active', 1)->get();
        $full = [];
        foreach ($recipes as $recipe) {
            $key = $recipe->product_flavor_id === null ? 0 : (int) $recipe->product_flavor_id;
            if ($key !== 0 && ! isset($flavorIds[$key])) {
                continue;
            }
            foreach ($this->v1->table('recipe_items')->where('recipe_id', $recipe->id)->get() as $item) {
                $qty = $this->qty((int) $item->ingredient_id, $item->quantity);
                if ($qty === null || ! $qty->isPositive()) {
                    continue;
                }
                $ing = $this->ingredientMap[$item->ingredient_id];
                $full[$key][$ing] = ($full[$key][$ing] ?? BigDecimal::zero())->plus($qty);
            }
        }

        $label = "{$productName} {$variant->name}";
        if ($flavorIds === []) {
            $base = $full[0] ?? [];
            if ($base === []) {
                $base = $this->supplement('tamaños', $productName, $variant->name) ?? [];
            }
            $own = [];
        } else {
            $withRecipe = array_intersect_key($full, $flavorIds);
            [$base, $own] = self::splitRecipes($withRecipe);
            $base = self::addMaps($base, $full[0] ?? []);
            $missing = array_diff_key($flavorIds, $withRecipe);
            foreach ($missing as $v1Flavor => $flavorId) {
                $flavorName = (string) DB::table('flavors')->where('id', $flavorId)->value('name');
                $items = $this->supplement('sabores', $productName, $variant->name, $flavorName);
                if ($items !== null && $base !== []) {
                    $own[$v1Flavor] = $items;
                    unset($missing[$v1Flavor]);
                }
            }
            if ($missing !== []) {
                $names = DB::table('flavors')->whereIn('id', array_values($missing))->pluck('name')->implode(', ');
                $this->warnings[] = "Receta faltante en «{$label}» para: {$names}. No se podrán vender hasta completarla en Recetas.";
            }
        }
        if ($base === [] && ($own === [] || $flavorIds === [])) {
            $this->warnings[] = "«{$label}» no tiene receta en el sistema anterior. No se podrá vender hasta completarla en Recetas.";
        }

        foreach ($base as $ing => $qty) {
            DB::table('size_recipe_items')->insert($this->stamp(['size_id' => $sizeId, 'ingredient_id' => $ing, 'quantity' => (string) $qty]));
        }
        $states = [];
        foreach ($own as $v1Flavor => $items) {
            $states[$v1Flavor] = $items === [] ? 'base' : 'items';
            foreach ($items as $ing => $qty) {
                DB::table('flavor_recipe_items')->insert($this->stamp([
                    'flavor_id' => $flavorIds[$v1Flavor], 'size_id' => $sizeId, 'ingredient_id' => $ing, 'quantity' => (string) $qty,
                ]));
            }
        }
        if ($base !== [] || $own !== []) {
            $this->count('recetas por tamaño');
        }

        return $states;
    }

    /**
     * Receta de database/data/recetas_complementarias.php para lo que la v1 no tenía.
     *
     * @return array<int,BigDecimal>|null insumo v2 → cantidad; null si no hay o si un insumo no existe
     */
    private function supplement(string $kind, string $product, string $size, ?string $flavor = null): ?array
    {
        $this->supplements ??= require database_path('data/recetas_complementarias.php');
        $entry = $flavor === null
            ? ($this->supplements[$kind][trim($product)][trim($size)] ?? null)
            : ($this->supplements[$kind][trim($product)][trim($flavor)][trim($size)] ?? null);
        if (! $entry) {
            return null;
        }
        $label = trim("{$product} {$size}".($flavor ? " · {$flavor}" : ''));
        $items = [];
        foreach ($entry as $name => $quantity) {
            $id = DB::table('ingredients')->where('name', $name)->value('id');
            if (! $id) {
                $this->warnings[] = "Receta complementaria de «{$label}»: no existe el insumo «{$name}»; no se aplicó.";

                return null;
            }
            $items[(int) $id] = Dec::qty($quantity);
        }
        $this->count('recetas complementarias');

        return $items;
    }

    /**
     * @param  array<int,array<int,BigDecimal>>  $recipes  sabor → (insumo → cantidad)
     * @return array{0: array<int,BigDecimal>, 1: array<int,array<int,BigDecimal>>} [base, propio de cada sabor]
     */
    public static function splitRecipes(array $recipes): array
    {
        if ($recipes === []) {
            return [[], []];
        }
        $base = reset($recipes);
        foreach ($recipes as $items) {
            foreach ($base as $ing => $qty) {
                if (! isset($items[$ing])) {
                    unset($base[$ing]);
                } elseif ($items[$ing]->isLessThan($qty)) {
                    $base[$ing] = $items[$ing];
                }
            }
        }
        $own = [];
        foreach ($recipes as $flavor => $items) {
            $own[$flavor] = [];
            foreach ($items as $ing => $qty) {
                $rest = $qty->minus($base[$ing] ?? BigDecimal::zero());
                if ($rest->isPositive()) {
                    $own[$flavor][$ing] = $rest;
                }
            }
        }

        return [$base, $own];
    }

    /** @param array<int,BigDecimal> $a  @param array<int,BigDecimal> $b */
    private static function addMaps(array $a, array $b): array
    {
        foreach ($b as $ing => $qty) {
            $a[$ing] = ($a[$ing] ?? BigDecimal::zero())->plus($qty);
        }

        return $a;
    }

    // ----------------------------------------------------------------- Extras

    private function extras(int $v1Branch): void
    {
        $modifiers = $this->v1->table('modifiers')->where('branch_id', $v1Branch)->where('active', 1)->orderBy('id')->get();
        foreach ($modifiers as $i => $m) {
            $extraId = DB::table('extras')->insertGetId($this->stamp(['name' => trim($m->name), 'kind' => 'add', 'sort_order' => $i + 1]));
            $this->count('extras');
            $recipe = $this->v1->table('modifier_recipe_items')->where('modifier_id', $m->id)->get();
            $rules = $this->v1->table('product_modifier_rules')->where('modifier_id', $m->id)->where('allowed', 1)->get();
            foreach ($rules as $rule) {
                $sizeId = $this->sizeMap[$rule->product_variant_id] ?? null;
                if (! $sizeId) {
                    continue;
                }
                $sizeExtra = DB::table('size_extras')->insertGetId($this->stamp([
                    'size_id' => $sizeId, 'extra_id' => $extraId, 'price' => (string) Dec::money($rule->price_override ?? $m->price),
                ]));
                foreach ($recipe as $item) {
                    $qty = $this->qty((int) $item->ingredient_id, $item->quantity);
                    if ($qty !== null && $qty->isPositive()) {
                        DB::table('size_extra_recipe_items')->insert([
                            'size_extra_id' => $sizeExtra, 'ingredient_id' => $this->ingredientMap[$item->ingredient_id], 'quantity' => (string) $qty,
                        ]);
                    }
                }
            }
        }
    }

    // ---------------------------------------------------------------- Paquetes

    private function combos(int $v1Branch): void
    {
        $combos = $this->v1->table('combos')->where('branch_id', $v1Branch)->orderBy('id')->get();
        foreach ($combos as $i => $combo) {
            if (! $combo->active) {
                $this->warnings[] = "Paquete «{$combo->name}»: estaba desactivado; no se pasó.";

                continue;
            }
            $items = $this->v1->table('combo_items')->where('combo_id', $combo->id)->where('active', 1)->orderBy('id')->get();
            $unknown = $items->first(fn ($it) => ! isset($this->sizeMap[$it->product_variant_id]));
            if ($items->isEmpty() || $unknown) {
                $this->warnings[] = "Paquete «{$combo->name}»: lleva un producto que no se pasó; no se pasó.";

                continue;
            }
            $comboId = DB::table('combos')->insertGetId($this->stamp([
                'name' => trim($combo->name), 'price' => (string) Dec::money($combo->price),
                'image_path' => $this->image($combo->image_data_uri, 'combos'), 'sort_order' => $i + 1,
            ]));
            $this->count('paquetes');
            // La v1 repetía renglones («1 cono» + «1 cono»); en la v2 un renglón con cantidad 2 ya pide cada pieza por separado.
            $lines = [];
            foreach ($items as $it) {
                $qty = (float) $it->quantity;
                if ($qty != floor($qty)) {
                    $this->warnings[] = "Paquete «{$combo->name}»: tenía una cantidad con decimales ({$qty}); quedó en ".max(1, (int) round($qty)).'.';
                }
                $allowed = $this->v1->table('combo_allowed_options')->where('combo_item_id', $it->id)->whereNotNull('product_flavor_id')->pluck('product_flavor_id')
                    ->map(fn ($f) => $this->flavorMap[$f] ?? null)->filter()->unique()->sort()->values()->all();
                $key = $this->sizeMap[$it->product_variant_id].':'.implode(',', $allowed);
                $lines[$key] ??= ['size_id' => $this->sizeMap[$it->product_variant_id], 'quantity' => 0, 'flavors' => $allowed];
                $lines[$key]['quantity'] += max(1, (int) round($qty));
            }
            $n = 0;
            foreach ($lines as $line) {
                $itemId = DB::table('combo_items')->insertGetId($this->stamp([
                    'combo_id' => $comboId, 'size_id' => $line['size_id'], 'quantity' => $line['quantity'],
                    'restrict_flavors' => $line['flavors'] === [] ? 0 : 1, 'sort_order' => ++$n,
                ]));
                foreach ($line['flavors'] as $flavorId) {
                    DB::table('combo_item_flavors')->insert(['combo_item_id' => $itemId, 'flavor_id' => $flavorId]);
                }
            }
        }
    }

    // ----------------------------------------------------------------- Ajustes

    private function settings(int $v1Branch): void
    {
        $s = $this->v1->table('settings')->where('branch_id', $v1Branch)->pluck('value', 'key');
        $bool = fn ($v, bool $default) => $v === null ? $default : filter_var($v, FILTER_VALIDATE_BOOLEAN);

        DB::table('branch_settings')->where('branch_id', $this->branchId)->update([
            'half_and_half_price' => (string) Dec::money($s['half_and_half_extra'] ?? 0),
            'kitchen_lead_minutes' => (int) ($s['kitchen_lead_minutes'] ?? 30),
            'delivery_lead_minutes' => (int) ($s['delivery_lead_minutes'] ?? 20),
            'show_prices_in_kitchen' => $bool($s['show_kitchen_prices'] ?? null, false) ? 1 : 0,
            'loyalty_enabled' => $bool($s['loyalty_enabled'] ?? null, true) ? 1 : 0,
            'loyalty_point_value' => (string) Dec::money($s['loyalty_point_value'] ?? 1),
            'updated_at' => $this->now,
        ]);
        $this->count('ajustes de venta');

        $zones = json_decode((string) ($s['delivery_zones'] ?? '[]'), true) ?: [];
        $seen = [];
        foreach ($zones as $i => $zone) {
            $name = trim((string) ($zone['name'] ?? ''));
            if ($name === '' || isset($seen[mb_strtolower($name)])) {
                continue;
            }
            $seen[mb_strtolower($name)] = true;
            DB::table('delivery_zones')->insert($this->stamp([
                'branch_id' => $this->branchId, 'name' => Str::limit($name, 100, ''), 'fee' => (string) Dec::money($zone['fee'] ?? 0),
                'sort_order' => $i + 1, 'active' => ($zone['active'] ?? true) ? 1 : 0,
            ]));
            $this->count('zonas de reparto');
        }

        $profile = $this->v1->table('business_profiles')->where('branch_id', $v1Branch)->first();
        if ($profile) {
            DB::table('business_profiles')->where('branch_id', $this->branchId)->update(array_filter([
                'display_name' => $profile->name ? Str::limit(trim($profile->name), 120, '') : null,
                'phone' => $profile->phone ? Str::limit(trim($profile->phone), 20, '') : null,
                'address' => $profile->address ? Str::limit(trim($profile->address), 255, '') : null,
                'receipt_footer' => $profile->receipt_footer ? Str::limit(trim($profile->receipt_footer), 500, '') : null,
            ]) + ['updated_at' => $this->now]);
            $this->count('datos del negocio');
        }
    }

    // ------------------------------------------------------------------ Fotos

    /** La v1 guardaba la foto dentro de la base («data:image/...;base64,...»); la v2 la guarda como archivo. */
    private function image(?string $dataUri, string $folder): ?string
    {
        if (! $dataUri || ! preg_match('#^data:image/(png|jpe?g|webp);base64,#', $dataUri, $m)) {
            return null;
        }
        $bytes = base64_decode(substr($dataUri, strlen($m[0])), true);
        if ($bytes === false || @getimagesizefromstring($bytes) === false) {
            $this->warnings[] = 'Una foto del sistema anterior no se pudo leer; se omitió.';

            return null;
        }
        if ($this->dryRun) {
            $this->count('fotos');

            return null;
        }
        $path = $folder.'/'.Str::uuid().'.'.($m[1] === 'jpeg' ? 'jpg' : $m[1]);
        Storage::disk('public')->put($path, $bytes);
        $this->files[] = $path;
        $this->count('fotos');

        return $path;
    }
}
