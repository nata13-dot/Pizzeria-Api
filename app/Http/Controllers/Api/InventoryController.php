<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Ingredient;
use App\Models\IngredientCategory;
use App\Models\IngredientPresentation;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\Supplier;
use App\Services\Audit;
use App\Services\BusinessClock;
use App\Services\Inventory;
use App\Support\Dec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Inventario pensado para responder: ¿qué tengo?, ¿qué me falta? y ¿qué caduca?
 */
class InventoryController extends Controller
{
    public function __construct(private readonly Inventory $inventory, private readonly BusinessClock $clock, private readonly Audit $audit) {}

    /** Existencias con su estado: ok, low (por debajo del mínimo) u out (agotado). */
    public function overview(Request $request): JsonResponse
    {
        $branchId = $request->user()->branch_id;
        $today = $this->clock->today($branchId);
        $status = $request->string('status')->toString();

        $query = Ingredient::query()
            ->leftJoin('inventory_stock as s', fn ($j) => $j->on('s.ingredient_id', '=', 'ingredients.id')->where('s.branch_id', $branchId))
            ->leftJoin('ingredient_categories as c', 'c.id', '=', 'ingredients.category_id')
            ->where('ingredients.active', $request->boolean('inactive') ? false : true)
            ->when($request->filled('category_id'), fn ($q) => $q->where('ingredients.category_id', $request->integer('category_id')))
            ->when($request->filled('search'), fn ($q) => $q->where('ingredients.name', 'like', '%'.$request->string('search').'%'))
            ->when($status === 'out', fn ($q) => $q->where('ingredients.min_stock', '>', 0)->whereRaw('COALESCE(s.quantity, 0) <= 0'))
            ->when($status === 'low', fn ($q) => $q->whereRaw('COALESCE(s.quantity, 0) > 0 AND COALESCE(s.quantity, 0) < ingredients.min_stock'))
            ->when($status === 'attention', fn ($q) => $q->whereRaw('COALESCE(s.quantity, 0) < ingredients.min_stock'))
            ->select('ingredients.id', 'ingredients.name', 'ingredients.unit', 'ingredients.min_stock', 'ingredients.is_produced', 'ingredients.last_unit_cost', 'ingredients.category_id',
                'c.name as category', DB::raw('COALESCE(s.quantity, 0) AS stock'))
            ->selectSub(InventoryBatch::query()->selectRaw('MIN(expires_on)')->whereColumn('ingredient_id', 'ingredients.id')
                ->where('branch_id', $branchId)->where('remaining_quantity', '>', 0), 'next_expiry')
            ->orderByRaw('CASE WHEN COALESCE(s.quantity, 0) <= 0 AND ingredients.min_stock > 0 THEN 0 WHEN COALESCE(s.quantity, 0) < ingredients.min_stock THEN 1 ELSE 2 END')
            ->orderBy('ingredients.name');

        $page = $query->paginate($this->perPage($request, 50));
        $page->getCollection()->transform(function ($row) use ($today) {
            $stock = Dec::qty($row->stock);
            $min = Dec::qty($row->min_stock);

            return [
                'id' => $row->id, 'name' => $row->name, 'unit' => $row->unit, 'category' => $row->category, 'category_id' => $row->category_id,
                'is_produced' => (bool) $row->is_produced,
                'stock' => (string) $stock, 'min_stock' => (string) $min,
                'status' => match (true) {
                    $min->isGreaterThan(0) && $stock->isLessThanOrEqualTo(0) => 'out',
                    $stock->isLessThan($min) => 'low',
                    default => 'ok',
                },
                'stock_value' => (string) Dec::money(Dec::max($stock, Dec::qty(0))->multipliedBy(Dec::cost($row->last_unit_cost))),
                'next_expiry' => $row->next_expiry,
                'expired' => $row->next_expiry !== null && $row->next_expiry < $today,
            ];
        });

        $counts = DB::table('ingredients')
            ->leftJoin('inventory_stock as s', fn ($j) => $j->on('s.ingredient_id', '=', 'ingredients.id')->where('s.branch_id', $branchId))
            ->where('ingredients.active', true)
            ->selectRaw('SUM(ingredients.min_stock > 0 AND COALESCE(s.quantity,0) <= 0) AS out_count, SUM(COALESCE(s.quantity,0) > 0 AND COALESCE(s.quantity,0) < ingredients.min_stock) AS low_count')
            ->first();

        return response()->json($page->toArray() + ['summary' => [
            'out' => (int) $counts->out_count,
            'low' => (int) $counts->low_count,
            'expiring' => InventoryBatch::query()->where('branch_id', $branchId)->where('remaining_quantity', '>', 0)
                ->whereNotNull('expires_on')->where('expires_on', '<=', now()->addDays(3)->toDateString())->count(),
        ]]);
    }

    /** Lotes con existencia de un insumo, en el orden en que se usarán. */
    public function batches(Request $request, Ingredient $ingredient): JsonResponse
    {
        return response()->json(['data' => InventoryBatch::query()->where('branch_id', $request->user()->branch_id)
            ->where('ingredient_id', $ingredient->id)->where('remaining_quantity', '>', 0)
            ->orderByRaw('expires_on IS NULL, expires_on, received_at, id')->get()]);
    }

    /** Kárdex: historial de entradas y salidas. */
    public function movements(Request $request): JsonResponse
    {
        $request->validate(['from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d']]);
        $branchId = $request->user()->branch_id;
        $range = $request->filled('from') ? $this->clock->utcRangeFor($branchId, $request->input('from'), $request->input('to')) : null;
        $page = InventoryMovement::query()->where('branch_id', $branchId)
            ->with('ingredient:id,name,unit', 'user:id,name')
            ->when($request->filled('ingredient_id'), fn ($q) => $q->where('ingredient_id', $request->integer('ingredient_id')))
            ->when($request->filled('type'), fn ($q) => $q->whereIn('type', explode(',', $request->string('type'))))
            ->when($range, fn ($q) => $q->whereBetween('created_at', $range))
            ->orderByDesc('id')->paginate($this->perPage($request, 50));

        return response()->json($page);
    }

    /**
     * Ajustes: merma, caducado, uso interno, conteo físico o existencia inicial.
     * - waste|expired|internal_use: quantity que salió (opcional batch_id).
     * - count: counted_quantity, lo que hay físicamente; se ajusta la diferencia.
     * - initial: quantity que entra, con unit_cost y expires_on opcionales.
     */
    public function adjust(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'type' => ['required', 'in:waste,expired,internal_use,count,initial'],
            'quantity' => ['required_unless:type,count', 'nullable', 'numeric', 'gt:0', 'max:10000000'],
            'counted_quantity' => ['required_if:type,count', 'nullable', 'numeric', 'min:0', 'max:10000000'],
            'batch_id' => ['nullable', 'integer'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:255'],
        ], ['counted_quantity.required_if' => 'Escribe cuánto hay físicamente.']);
        if (in_array($data['type'], ['waste', 'internal_use'], true) && trim((string) ($data['note'] ?? '')) === '') {
            throw new BusinessRuleException('Escribe qué pasó (por ejemplo: "se quemó una pizza").', 'note_required', 422, [], 'note');
        }

        $user = $request->user();
        $ingredient = Ingredient::query()->findOrFail($data['ingredient_id']);
        $result = DB::transaction(function () use ($data, $user, $ingredient) {
            $branchId = $user->branch_id;
            $note = $data['note'] ?? null;
            if ($data['type'] === 'initial') {
                $this->inventory->receive($branchId, $ingredient->id, Dec::qty($data['quantity']), Dec::cost($data['unit_cost'] ?? $ingredient->last_unit_cost), 'initial', 'initial', [], $data['expires_on'] ?? null, $user->id, $note);

                return 'Existencia registrada.';
            }
            if ($data['type'] === 'count') {
                $current = $this->inventory->lock($branchId, [$ingredient->id])[$ingredient->id];
                $diff = Dec::qty($data['counted_quantity'])->minus($current);
                if ($diff->isZero()) {
                    return 'El conteo coincide con el sistema. No hubo cambios.';
                }
                $note = trim('Conteo físico. '.($note ?? ''));
                $diff->isPositive()
                    ? $this->inventory->receive($branchId, $ingredient->id, $diff, Dec::cost($ingredient->last_unit_cost), 'adjustment', 'count_correction', [], $data['expires_on'] ?? null, $user->id, $note)
                    : $this->inventory->consume($branchId, $ingredient->id, $diff->abs(), 'count_correction', [], $user->id, $note, true);

                return 'Inventario ajustado al conteo.';
            }
            if (! empty($data['batch_id'])) {
                $batch = InventoryBatch::query()->where('branch_id', $branchId)->where('ingredient_id', $ingredient->id)->findOrFail($data['batch_id']);
                $this->inventory->removeFromBatch($batch, Dec::qty($data['quantity']), $data['type'], [], $user->id, $note);
            } else {
                $this->inventory->consume($branchId, $ingredient->id, Dec::qty($data['quantity']), $data['type'], [], $user->id, $note);
            }

            return 'Salida registrada.';
        });
        $this->audit->log($user, 'inventory.adjusted', 'ingredient', $ingredient->id, null, $data);

        return response()->json(['message' => $result, 'stock' => (string) Dec::qty(DB::table('inventory_stock')->where('branch_id', $user->branch_id)->where('ingredient_id', $ingredient->id)->value('quantity'))]);
    }

    // ---------- Insumos ----------

    public function ingredients(Request $request): JsonResponse
    {
        $page = Ingredient::query()->with(['category:id,name', 'presentations' => fn ($q) => $q->orderByDesc('active')->with('supplier:id,name')])
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->string('search').'%'))
            ->when($request->has('active'), fn ($q) => $q->where('active', $request->boolean('active')))
            ->when($request->has('is_produced'), fn ($q) => $q->where('is_produced', $request->boolean('is_produced')))
            ->orderByDesc('active')->orderBy('name')->paginate($this->perPage($request, 50));

        return response()->json($page);
    }

    public function storeIngredient(Request $request): JsonResponse
    {
        $data = $request->validate($this->ingredientRules(null) + [
            'presentations' => ['sometimes', 'array', 'max:10'],
            'presentations.*.name' => ['required', 'string', 'max:80', 'distinct'],
            'presentations.*.content_quantity' => ['required', 'numeric', 'gt:0', 'max:10000000'],
            'presentations.*.supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
        ]);
        $ingredient = DB::transaction(function () use ($data): Ingredient {
            $ingredient = Ingredient::query()->create(collect($data)->except('presentations')->all());
            foreach ($data['presentations'] ?? [] as $p) {
                $ingredient->presentations()->create($p);
            }

            return $ingredient;
        });

        return response()->json($ingredient->load('presentations'), 201);
    }

    public function updateIngredient(Request $request, Ingredient $ingredient): JsonResponse
    {
        $data = $request->validate($this->ingredientRules($ingredient));
        if (isset($data['unit']) && $data['unit'] !== $ingredient->unit && DB::table('inventory_movements')->where('ingredient_id', $ingredient->id)->exists()) {
            throw new BusinessRuleException('No se puede cambiar la unidad de un insumo que ya tiene movimientos. Crea un insumo nuevo.', 'unit_locked', 422, [], 'unit');
        }
        $ingredient->update($data);

        return response()->json($ingredient->load('presentations'));
    }

    public function storePresentation(Request $request, Ingredient $ingredient): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('ingredient_presentations')->where('ingredient_id', $ingredient->id)],
            'content_quantity' => ['required', 'numeric', 'gt:0', 'max:10000000'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
        ]);

        return response()->json($ingredient->presentations()->create($data), 201);
    }

    public function updatePresentation(Request $request, IngredientPresentation $presentation): JsonResponse
    {
        $presentation->update($request->validate([
            'name' => ['sometimes', 'string', 'max:80', Rule::unique('ingredient_presentations')->where('ingredient_id', $presentation->ingredient_id)->ignore($presentation->id)],
            'content_quantity' => ['sometimes', 'numeric', 'gt:0', 'max:10000000'],
            'supplier_id' => ['sometimes', 'nullable', 'integer', 'exists:suppliers,id'],
            'active' => ['sometimes', 'boolean'],
        ]));

        return response()->json($presentation);
    }

    public function categories(): JsonResponse
    {
        return response()->json(['data' => IngredientCategory::query()->orderBy('sort_order')->orderBy('name')->get()]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        return response()->json(IngredientCategory::query()->create($request->validate([
            'name' => ['required', 'string', 'max:80', 'unique:ingredient_categories,name'],
            'expiry_alert_days' => ['sometimes', 'integer', 'between:0,365'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
        ])), 201);
    }

    public function updateCategory(Request $request, IngredientCategory $category): JsonResponse
    {
        $category->update($request->validate([
            'name' => ['sometimes', 'string', 'max:80', Rule::unique('ingredient_categories', 'name')->ignore($category->id)],
            'expiry_alert_days' => ['sometimes', 'integer', 'between:0,365'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'active' => ['sometimes', 'boolean'],
        ]));

        return response()->json($category);
    }

    // ---------- Proveedores ----------

    public function suppliers(Request $request): JsonResponse
    {
        return response()->json(Supplier::query()
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->string('search').'%'))
            ->orderByDesc('active')->orderBy('name')->paginate($this->perPage($request, 50)));
    }

    public function storeSupplier(Request $request): JsonResponse
    {
        return response()->json(Supplier::query()->create($request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:suppliers,name'],
            'phone' => ['nullable', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:500'],
        ])), 201);
    }

    public function updateSupplier(Request $request, Supplier $supplier): JsonResponse
    {
        $supplier->update($request->validate([
            'name' => ['sometimes', 'string', 'max:120', Rule::unique('suppliers', 'name')->ignore($supplier->id)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'active' => ['sometimes', 'boolean'],
        ]));

        return response()->json($supplier);
    }

    private function ingredientRules(?Ingredient $ingredient): array
    {
        $req = $ingredient ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'max:120', Rule::unique('ingredients', 'name')->ignore($ingredient?->id)],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:ingredient_categories,id'],
            'unit' => [$req, 'in:g,ml,pza'],
            'min_stock' => ['sometimes', 'numeric', 'min:0', 'max:10000000'],
            'shelf_life_days' => ['sometimes', 'nullable', 'integer', 'between:1,3650'],
            'expiry_alert_days' => ['sometimes', 'nullable', 'integer', 'between:0,365'],
            'is_produced' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
