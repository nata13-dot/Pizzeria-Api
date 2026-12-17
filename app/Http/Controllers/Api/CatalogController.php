<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Combo;
use App\Models\Extra;
use App\Models\Flavor;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductSize;
use App\Models\SizeExtra;
use App\Services\Audit;
use App\Services\CatalogCache;
use App\Support\Dec;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Administración del catálogo: categorías, productos, tamaños, sabores, extras y paquetes. */
class CatalogController extends Controller
{
    public function __construct(private readonly CatalogCache $cache, private readonly Audit $audit) {}

    // ---------- Categorías ----------

    public function categories(): JsonResponse
    {
        return response()->json(['data' => ProductCategory::query()->withCount('products')->orderBy('sort_order')->orderBy('name')->get()]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $category = ProductCategory::query()->create($request->validate($this->categoryRules(null)));
        $this->cache->bump();

        return response()->json($category, 201);
    }

    public function updateCategory(Request $request, ProductCategory $category): JsonResponse
    {
        $category->update($request->validate($this->categoryRules($category)));
        $this->cache->bump();

        return response()->json($category);
    }

    // ---------- Productos ----------

    public function products(Request $request): JsonResponse
    {
        $products = Product::query()
            ->with(['category:id,name', 'sizes' => fn ($q) => $q->orderBy('sort_order')->orderBy('price'), 'flavors' => fn ($q) => $q->orderBy('sort_order')->orderBy('name')])
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->integer('category_id')))
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->string('search').'%'))
            ->when($request->has('active'), fn ($q) => $q->where('active', $request->boolean('active')))
            ->orderByDesc('active')->orderBy('sort_order')->orderBy('name')
            ->paginate($this->perPage($request, 50));
        $products->getCollection()->each(fn (Product $p) => $this->withImageUrls($p));

        return response()->json($products);
    }

    public function product(Product $product): JsonResponse
    {
        $product->load(['category:id,name', 'sizes' => fn ($q) => $q->orderBy('sort_order')->with('sizeExtras.extra'), 'flavors' => fn ($q) => $q->orderBy('sort_order')->orderBy('name')]);
        $this->withImageUrls($product);

        return response()->json($product);
    }

    /**
     * Alta guiada: producto + tamaños + sabores en un solo paso.
     * Si no se manda ningún tamaño se crea uno llamado "Única".
     */
    public function storeProduct(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category_id' => ['required', 'integer', 'exists:product_categories,id'],
            'name' => ['required', 'string', 'max:120', 'unique:products,name'],
            'description' => ['nullable', 'string', 'max:500'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'sizes' => ['required', 'array', 'min:1', 'max:20'],
            ...$this->sizeRules('sizes.*.'),
            'flavors' => ['sometimes', 'array', 'max:100'],
            ...$this->flavorRules('flavors.*.'),
        ], ['name.unique' => 'Ya existe un producto con ese nombre.']);
        $this->assertDistinctNames($data['sizes'], 'sizes', 'tamaño');
        $this->assertDistinctNames($data['flavors'] ?? [], 'flavors', 'sabor');

        $product = DB::transaction(function () use ($data): Product {
            $product = Product::query()->create(collect($data)->only(['category_id', 'name', 'description', 'sort_order'])->all());
            foreach ($data['sizes'] as $i => $size) {
                $this->checkFlavorRules($size, "sizes.{$i}");
                $product->sizes()->create($size + ['sort_order' => $i]);
            }
            foreach ($data['flavors'] ?? [] as $i => $flavor) {
                $product->flavors()->create($flavor + ['sort_order' => $i]);
            }

            return $product;
        });
        $this->cache->bump();

        return $this->product($product)->setStatusCode(201);
    }

    public function updateProduct(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'category_id' => ['sometimes', 'integer', 'exists:product_categories,id'],
            'name' => ['sometimes', 'string', 'max:120', Rule::unique('products', 'name')->ignore($product->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $product->update($data);
        $this->cache->bump();

        return $this->product($product);
    }

    public function uploadProductImage(Request $request, Product $product): JsonResponse
    {
        return $this->storeImage($request, $product, 'products');
    }

    public function removeProductImage(Product $product): JsonResponse
    {
        return $this->removeImage($product);
    }

    // ---------- Tamaños ----------

    public function storeSize(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([...$this->sizeRules(''), 'name' => ['required', 'string', 'max:80', Rule::unique('product_sizes')->where('product_id', $product->id)]]);
        $this->checkFlavorRules($data, '');
        $size = $product->sizes()->create($data + ['sort_order' => $product->sizes()->count()]);
        $this->cache->bump();

        return response()->json($size, 201);
    }

    public function updateSize(Request $request, ProductSize $size): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80', Rule::unique('product_sizes')->where('product_id', $size->product_id)->ignore($size->id)],
            'price' => ['sometimes', 'numeric', 'min:0', 'max:99999'],
            'min_flavors' => ['sometimes', 'integer', 'between:0,10'],
            'max_flavors' => ['sometimes', 'integer', 'between:0,10'],
            'included_flavors' => ['sometimes', 'integer', 'between:1,10'],
            'extra_flavor_price' => ['sometimes', 'numeric', 'min:0', 'max:9999'],
            'allows_half_and_half' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $this->checkFlavorRules($data + $size->only(['min_flavors', 'max_flavors', 'included_flavors', 'allows_half_and_half']), '');
        $old = $size->only(array_keys($data));
        $size->update($data);
        if (isset($data['price']) && ! Dec::money($old['price'])->isEqualTo(Dec::money($data['price']))) {
            $this->audit->log($request->user(), 'size.price_changed', 'product_size', $size->id, ['price' => $old['price']], ['price' => (string) Dec::money($data['price'])]);
        }
        $this->cache->bump();

        return response()->json($size);
    }

    // ---------- Sabores ----------

    public function storeFlavor(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([...$this->flavorRules(''), 'name' => ['required', 'string', 'max:80', Rule::unique('flavors')->where('product_id', $product->id)]]);
        $flavor = $product->flavors()->create($data + ['sort_order' => $product->flavors()->count()]);
        $this->cache->bump();

        return response()->json($flavor, 201);
    }

    public function updateFlavor(Request $request, Flavor $flavor): JsonResponse
    {
        $flavor->update($request->validate([
            'name' => ['sometimes', 'string', 'max:80', Rule::unique('flavors')->where('product_id', $flavor->product_id)->ignore($flavor->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'base_only' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'active' => ['sometimes', 'boolean'],
        ]));
        $this->cache->bump();

        return response()->json($flavor);
    }

    // ---------- Extras ----------

    public function extras(): JsonResponse
    {
        return response()->json(['data' => Extra::query()->orderByDesc('active')->orderBy('sort_order')->orderBy('name')->get()]);
    }

    public function storeExtra(Request $request): JsonResponse
    {
        $extra = Extra::query()->create($request->validate([
            'name' => ['required', 'string', 'max:80', 'unique:extras,name'],
            'kind' => ['required', 'in:add,remove,note'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
        ]));
        $this->cache->bump();

        return response()->json($extra, 201);
    }

    public function updateExtra(Request $request, Extra $extra): JsonResponse
    {
        $extra->update($request->validate([
            'name' => ['sometimes', 'string', 'max:80', Rule::unique('extras', 'name')->ignore($extra->id)],
            'kind' => ['sometimes', 'in:add,remove,note'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'active' => ['sometimes', 'boolean'],
        ]));
        $this->cache->bump();

        return response()->json($extra);
    }

    /** Define qué extras se ofrecen en un tamaño y a qué precio (reemplaza la lista). */
    public function syncSizeExtras(Request $request, ProductSize $size): JsonResponse
    {
        $data = $request->validate([
            'extras' => ['present', 'array', 'max:50'],
            'extras.*.extra_id' => ['required', 'integer', 'distinct', 'exists:extras,id'],
            'extras.*.price' => ['required', 'numeric', 'min:0', 'max:9999'],
        ]);
        DB::transaction(function () use ($size, $data): void {
            $keep = collect($data['extras'])->pluck('extra_id');
            // Los que se quitan se desactivan (pueden estar en pedidos pasados).
            SizeExtra::query()->where('size_id', $size->id)->whereNotIn('extra_id', $keep)->update(['active' => false]);
            foreach ($data['extras'] as $row) {
                SizeExtra::query()->updateOrCreate(['size_id' => $size->id, 'extra_id' => $row['extra_id']], ['price' => $row['price'], 'active' => true]);
            }
        });
        $this->cache->bump();

        return response()->json(['data' => $size->sizeExtras()->with('extra')->where('active', true)->get()]);
    }

    // ---------- Paquetes ----------

    public function combos(Request $request): JsonResponse
    {
        $combos = Combo::query()->with(['items' => fn ($q) => $q->orderBy('sort_order')->with('size.product:id,name', 'flavors:id,name')])
            ->orderByDesc('active')->orderBy('sort_order')->orderBy('name')->paginate($this->perPage($request, 50));
        $combos->getCollection()->each(fn (Combo $c) => $c->setAttribute('image_url', $this->imageUrl($c->image_path)));

        return response()->json($combos);
    }

    public function storeCombo(Request $request): JsonResponse
    {
        $data = $request->validate($this->comboRules(null));
        $combo = DB::transaction(function () use ($data): Combo {
            $combo = Combo::query()->create($this->comboFields($data));
            $this->syncComboItems($combo, $data['items']);

            return $combo;
        });
        $this->cache->bump();

        return response()->json($combo->load('items.flavors:id,name'), 201);
    }

    public function updateCombo(Request $request, Combo $combo): JsonResponse
    {
        $data = $request->validate($this->comboRules($combo));
        DB::transaction(function () use ($combo, $data): void {
            $combo->update($this->comboFields($data));
            if (isset($data['items'])) {
                $this->syncComboItems($combo, $data['items']);
            }
        });
        $this->cache->bump();

        return response()->json($combo->load('items.flavors:id,name'));
    }

    public function uploadComboImage(Request $request, Combo $combo): JsonResponse
    {
        return $this->storeImage($request, $combo, 'combos');
    }

    public function removeComboImage(Combo $combo): JsonResponse
    {
        return $this->removeImage($combo);
    }

    /** Foto de una especialidad (sabor): se ve al elegirla en el punto de venta. */
    public function uploadFlavorImage(Request $request, Flavor $flavor): JsonResponse
    {
        return $this->storeImage($request, $flavor, 'flavors');
    }

    public function removeFlavorImage(Flavor $flavor): JsonResponse
    {
        return $this->removeImage($flavor);
    }

    /** La app ya reduce la foto antes de subirla; aquí solo se valida y se reemplaza la anterior. */
    private function storeImage(Request $request, Model $model, string $folder): JsonResponse
    {
        $request->validate(['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072']], [
            'image.max' => 'La foto pesa demasiado. Usa una de menos de 3 MB.',
            'image.mimes' => 'La foto debe ser JPG, PNG o WEBP.',
            'image.image' => 'El archivo no es una foto.',
        ]);
        $old = $model->getAttribute('image_path');
        $model->update(['image_path' => $request->file('image')->store($folder, 'public')]);
        if ($old) {
            Storage::disk('public')->delete($old);
        }
        $this->cache->bump();

        return response()->json(['image_url' => $this->imageUrl($model->getAttribute('image_path'))]);
    }

    private function removeImage(Model $model): JsonResponse
    {
        $old = $model->getAttribute('image_path');
        if ($old) {
            $model->update(['image_path' => null]);
            Storage::disk('public')->delete($old);
            $this->cache->bump();
        }

        return response()->json(['image_url' => null]);
    }

    private function withImageUrls(Product $product): Product
    {
        $product->setAttribute('image_url', $this->imageUrl($product->image_path));
        if ($product->relationLoaded('flavors')) {
            $product->flavors->each(fn (Flavor $f) => $f->setAttribute('image_url', $this->imageUrl($f->image_path)));
        }

        return $product;
    }

    private function comboRules(?Combo $combo): array
    {
        $req = $combo ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'max:120', Rule::unique('combos', 'name')->ignore($combo?->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'price' => [$req, 'numeric', 'min:0', 'max:99999'],
            'available_days' => ['sometimes', 'array', 'min:1'],
            'available_days.*' => ['in:mon,tue,wed,thu,fri,sat,sun'],
            'starts_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'active' => ['sometimes', 'boolean'],
            'items' => [$req, 'array', 'min:1', 'max:20'],
            'items.*.size_id' => ['required', 'integer', 'exists:product_sizes,id'],
            'items.*.quantity' => ['required', 'integer', 'between:1,20'],
            'items.*.allows_extras' => ['sometimes', 'boolean'],
            'items.*.flavor_ids' => ['sometimes', 'array'],
            'items.*.flavor_ids.*' => ['integer', 'exists:flavors,id'],
        ];
    }

    private function comboFields(array $data): array
    {
        $fields = collect($data)->only(['name', 'description', 'price', 'starts_on', 'ends_on', 'sort_order', 'active'])->all();
        if (isset($data['available_days'])) {
            $fields['available_days'] = implode(',', array_unique($data['available_days']));
        }

        return $fields;
    }

    private function syncComboItems(Combo $combo, array $items): void
    {
        // Las piezas de pedidos pasados apuntan a combo_items: no se borran si ya se vendieron.
        $sold = DB::table('order_items')->whereIn('combo_item_id', $combo->items()->select('id'))->exists();
        if ($sold) {
            throw new BusinessRuleException(
                'Este paquete ya se vendió, así que su contenido no se puede cambiar. Desactívalo y crea uno nuevo; el precio y los días sí se pueden cambiar.',
                'combo_sold', 409, [], 'items',
            );
        }
        $combo->items()->delete();
        foreach ($items as $i => $row) {
            $size = ProductSize::query()->findOrFail($row['size_id']);
            $flavorIds = array_values(array_unique($row['flavor_ids'] ?? []));
            if (Flavor::query()->whereIn('id', $flavorIds)->where('product_id', '!=', $size->product_id)->exists()) {
                throw new BusinessRuleException('Uno de los sabores elegidos no pertenece a ese producto.', 'invalid_flavor', 422, [], "items.{$i}.flavor_ids");
            }
            $item = $combo->items()->create([
                'size_id' => $size->id, 'quantity' => $row['quantity'], 'sort_order' => $i,
                'restrict_flavors' => $flavorIds !== [], 'allows_extras' => $row['allows_extras'] ?? true,
            ]);
            $item->flavors()->sync($flavorIds);
        }
    }

    // ---------- Reglas compartidas ----------

    private function categoryRules(?ProductCategory $category): array
    {
        return [
            'name' => [$category ? 'sometimes' : 'required', 'string', 'max:80', Rule::unique('product_categories', 'name')->ignore($category?->id)],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    private function sizeRules(string $prefix): array
    {
        return [
            "{$prefix}name" => ['required', 'string', 'max:80'],
            "{$prefix}price" => ['required', 'numeric', 'min:0', 'max:99999'],
            "{$prefix}min_flavors" => ['sometimes', 'integer', 'between:0,10'],
            "{$prefix}max_flavors" => ['sometimes', 'integer', 'between:0,10'],
            "{$prefix}included_flavors" => ['sometimes', 'integer', 'between:1,10'],
            "{$prefix}extra_flavor_price" => ['sometimes', 'numeric', 'min:0', 'max:9999'],
            "{$prefix}allows_half_and_half" => ['sometimes', 'boolean'],
        ];
    }

    private function flavorRules(string $prefix): array
    {
        return [
            "{$prefix}name" => ['required', 'string', 'max:80'],
            "{$prefix}description" => ['sometimes', 'nullable', 'string', 'max:255'],
            "{$prefix}base_only" => ['sometimes', 'boolean'],
        ];
    }

    private function checkFlavorRules(array $size, string $field): void
    {
        $min = (int) ($size['min_flavors'] ?? 0);
        $max = (int) ($size['max_flavors'] ?? 0);
        $prefix = $field === '' ? '' : "{$field}.";
        if ($min > $max) {
            throw new BusinessRuleException('El mínimo de sabores no puede ser mayor que el máximo.', 'invalid_flavors', 422, [], "{$prefix}min_flavors");
        }
        if ($max > 0 && (int) ($size['included_flavors'] ?? 1) > $max) {
            throw new BusinessRuleException('Los sabores incluidos en el precio no pueden ser más que el máximo de sabores.', 'invalid_flavors', 422, [], "{$prefix}included_flavors");
        }
        if (! empty($size['allows_half_and_half']) && $max < 2) {
            throw new BusinessRuleException('Para permitir mitad y mitad, el máximo de sabores debe ser 2 o más.', 'invalid_flavors', 422, [], "{$prefix}max_flavors");
        }
    }

    private function assertDistinctNames(array $rows, string $field, string $label): void
    {
        $names = array_map(fn ($r) => mb_strtolower(trim($r['name'])), $rows);
        if (count($names) !== count(array_unique($names))) {
            throw new BusinessRuleException("Hay un {$label} repetido.", 'duplicate', 422, [], $field);
        }
    }

    private function imageUrl(?string $path): ?string
    {
        return $path ? Storage::disk('public')->url($path) : null;
    }
}
