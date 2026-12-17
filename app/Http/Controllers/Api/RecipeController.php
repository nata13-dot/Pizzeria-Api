<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Flavor;
use App\Models\FlavorRecipeItem;
use App\Models\Product;
use App\Models\ProductSize;
use App\Models\SizeExtra;
use App\Models\SizeExtraRecipeItem;
use App\Models\SizeRecipeItem;
use App\Services\Audit;
use App\Services\CatalogCache;
use App\Support\Dec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Recetas de venta. Flujo guiado: producto/tamaño → base → sabores → extras.
 * Cada PUT reemplaza la lista completa de ingredientes de esa parte.
 */
class RecipeController extends Controller
{
    public function __construct(private readonly CatalogCache $cache, private readonly Audit $audit) {}

    /** Qué productos tienen la receta completa y cuáles no (para la lista de "pendientes"). */
    public function status(): JsonResponse
    {
        $products = Product::query()->where('active', true)
            ->with(['sizes' => fn ($q) => $q->where('active', true)->orderBy('sort_order'), 'flavors' => fn ($q) => $q->where('active', true)->orderBy('sort_order')])
            ->orderBy('sort_order')->orderBy('name')->get();
        $base = SizeRecipeItem::query()->selectRaw('size_id, COUNT(*) AS n')->groupBy('size_id')->pluck('n', 'size_id');
        $own = FlavorRecipeItem::query()->selectRaw("CONCAT(flavor_id, ':', size_id) AS k, COUNT(*) AS n")->groupBy('flavor_id', 'size_id')->pluck('n', 'k');

        return response()->json(['data' => $products->map(function (Product $product) use ($base, $own): array {
            $missing = [];
            foreach ($product->sizes as $size) {
                $hasBase = ($base[$size->id] ?? 0) > 0;
                if ($size->max_flavors === 0 || $product->flavors->isEmpty()) {
                    if (! $hasBase) {
                        $missing[] = ['size_id' => $size->id, 'flavor_id' => null, 'text' => "{$size->name}: falta la receta"];
                    }

                    continue;
                }
                foreach ($product->flavors as $flavor) {
                    $hasOwn = ($own[$flavor->id.':'.$size->id] ?? 0) > 0;
                    if (! $hasOwn && ! ($flavor->base_only && $hasBase)) {
                        $missing[] = ['size_id' => $size->id, 'flavor_id' => $flavor->id, 'text' => "{$flavor->name} {$size->name}: ".($flavor->base_only ? 'falta la base del tamaño' : 'faltan sus ingredientes')];
                    }
                }
            }

            return ['product_id' => $product->id, 'name' => $product->name, 'complete' => $missing === [], 'missing' => $missing];
        })]);
    }

    /** Todo lo necesario para editar las recetas de un producto. */
    public function show(Product $product): JsonResponse
    {
        $product->load([
            'sizes' => fn ($q) => $q->orderBy('sort_order')->with([
                'recipeItems.ingredient:id,name,unit',
                'sizeExtras' => fn ($q) => $q->where('active', true)->with('extra:id,name,kind', 'recipeItems.ingredient:id,name,unit'),
            ]),
            'flavors' => fn ($q) => $q->orderBy('sort_order'),
        ]);
        $flavorItems = FlavorRecipeItem::query()->with('ingredient:id,name,unit')
            ->whereIn('flavor_id', $product->flavors->pluck('id'))->get()
            ->groupBy(fn ($r) => $r->flavor_id.':'.$r->size_id);

        return response()->json([
            'product' => $product->only(['id', 'name']),
            'sizes' => $product->sizes->map(fn (ProductSize $s) => [
                'id' => $s->id, 'name' => $s->name, 'max_flavors' => $s->max_flavors,
                'base' => $s->recipeItems->map(fn ($i) => $this->itemView($i)),
                'extras' => $s->sizeExtras->map(fn (SizeExtra $e) => [
                    'size_extra_id' => $e->id, 'name' => $e->extra->name, 'kind' => $e->extra->kind,
                    'items' => $e->recipeItems->map(fn ($i) => $this->itemView($i)),
                ]),
            ]),
            'flavors' => $product->flavors->map(fn (Flavor $f) => [
                'id' => $f->id, 'name' => $f->name, 'base_only' => $f->base_only, 'active' => $f->active,
                'by_size' => $product->sizes->mapWithKeys(fn ($s) => [$s->id => ($flavorItems[$f->id.':'.$s->id] ?? collect())->map(fn ($i) => $this->itemView($i))->values()]),
            ]),
        ]);
    }

    public function updateBase(Request $request, ProductSize $size): JsonResponse
    {
        $items = $this->validItems($request);
        $this->replace(SizeRecipeItem::query()->where('size_id', $size->id), $items, ['size_id' => $size->id], true);
        $this->changed($request, 'recipe.base_updated', 'product_size', $size->id, $items);

        return response()->json(['message' => 'Base guardada.']);
    }

    public function updateFlavor(Request $request, Flavor $flavor, ProductSize $size): JsonResponse
    {
        if ($flavor->product_id !== $size->product_id) {
            throw new BusinessRuleException('Ese sabor no es de este producto.', 'invalid_flavor', 422);
        }
        $items = $this->validItems($request, allowEmpty: true);
        $this->replace(FlavorRecipeItem::query()->where('flavor_id', $flavor->id)->where('size_id', $size->id), $items, ['flavor_id' => $flavor->id, 'size_id' => $size->id], true);
        $this->changed($request, 'recipe.flavor_updated', 'flavor', $flavor->id, ['size_id' => $size->id, 'items' => $items]);

        return response()->json(['message' => "Ingredientes de {$flavor->name} ({$size->name}) guardados."]);
    }

    public function updateExtra(Request $request, SizeExtra $sizeExtra): JsonResponse
    {
        $items = $this->validItems($request, allowEmpty: true);
        $this->replace(SizeExtraRecipeItem::query()->where('size_extra_id', $sizeExtra->id), $items, ['size_extra_id' => $sizeExtra->id], false);
        $this->changed($request, 'recipe.extra_updated', 'size_extra', $sizeExtra->id, $items);

        return response()->json(['message' => 'Receta del extra guardada.']);
    }

    /**
     * Copia la receta de un tamaño a otros tamaños del mismo producto,
     * multiplicando por un factor (ej. de mediana a grande × 1.3).
     */
    public function copy(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'from_size_id' => ['required', 'integer'],
            'to_size_ids' => ['required', 'array', 'min:1'],
            'to_size_ids.*' => ['integer', 'distinct'],
            'factor' => ['required', 'numeric', 'gt:0', 'max:20'],
            'include_base' => ['sometimes', 'boolean'],
            'flavor_ids' => ['sometimes', 'array'],
            'flavor_ids.*' => ['integer'],
        ]);
        $sizeIds = $product->sizes()->pluck('id');
        if (! $sizeIds->contains($data['from_size_id']) || collect($data['to_size_ids'])->diff($sizeIds)->isNotEmpty() || in_array($data['from_size_id'], $data['to_size_ids'], true)) {
            throw new BusinessRuleException('Elige tamaños de este mismo producto, distintos al de origen.', 'invalid_sizes', 422, [], 'to_size_ids');
        }
        $flavorIds = $product->flavors()->when(isset($data['flavor_ids']), fn ($q) => $q->whereIn('id', $data['flavor_ids']))->pluck('id');
        $factor = Dec::of($data['factor']);
        $scale = fn ($rows) => $rows->map(fn ($r) => ['ingredient_id' => $r->ingredient_id, 'quantity' => (string) Dec::qty(Dec::qty($r->quantity)->multipliedBy($factor))])
            ->filter(fn ($r) => Dec::qty($r['quantity'])->isGreaterThan(0))->values()->all();

        DB::transaction(function () use ($data, $flavorIds, $scale): void {
            foreach ($data['to_size_ids'] as $to) {
                if ($data['include_base'] ?? true) {
                    $this->replace(SizeRecipeItem::query()->where('size_id', $to), $scale(SizeRecipeItem::query()->where('size_id', $data['from_size_id'])->get()), ['size_id' => $to], true);
                }
                foreach ($flavorIds as $flavorId) {
                    $this->replace(FlavorRecipeItem::query()->where('flavor_id', $flavorId)->where('size_id', $to),
                        $scale(FlavorRecipeItem::query()->where('flavor_id', $flavorId)->where('size_id', $data['from_size_id'])->get()),
                        ['flavor_id' => $flavorId, 'size_id' => $to], true);
                }
            }
        });
        $this->changed($request, 'recipe.copied', 'product', $product->id, $data);

        return response()->json(['message' => 'Receta copiada. Revisa las cantidades de cada tamaño.']);
    }

    /** @return list<array{ingredient_id: int, quantity: string}> */
    private function validItems(Request $request, bool $allowEmpty = false): array
    {
        $data = $request->validate([
            'items' => [$allowEmpty ? 'present' : 'required', 'array', 'max:60'],
            'items.*.ingredient_id' => ['required', 'integer', 'distinct', 'exists:ingredients,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
        ], ['items.*.ingredient_id.distinct' => 'Ese insumo está repetido en la receta.']);

        return array_map(fn ($r) => ['ingredient_id' => (int) $r['ingredient_id'], 'quantity' => (string) Dec::qty($r['quantity'])], $data['items']);
    }

    private function replace($query, array $items, array $keys, bool $timestamps): void
    {
        DB::transaction(function () use ($query, $items, $keys, $timestamps): void {
            (clone $query)->delete();
            $now = now();
            $rows = array_map(fn ($i) => $keys + $i + ($timestamps ? ['created_at' => $now, 'updated_at' => $now] : []), $items);
            if ($rows !== []) {
                $query->getModel()->newQuery()->insert($rows);
            }
        });
    }

    private function changed(Request $request, string $action, string $type, int $id, array $data): void
    {
        $this->cache->bump();
        $this->audit->log($request->user(), $action, $type, $id, null, $data);
    }

    private function itemView($item): array
    {
        return ['ingredient_id' => $item->ingredient_id, 'name' => $item->ingredient->name, 'unit' => $item->ingredient->unit, 'quantity' => $item->quantity];
    }
}
