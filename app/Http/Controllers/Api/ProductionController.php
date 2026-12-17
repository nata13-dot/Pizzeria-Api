<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Ingredient;
use App\Models\ProductionBatch;
use App\Models\ProductionRecipe;
use App\Services\Production;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProductionController extends Controller
{
    public function recipes(Request $request): JsonResponse
    {
        return response()->json(['data' => ProductionRecipe::query()->with('output:id,name,unit', 'items.ingredient:id,name,unit')
            ->when(! $request->boolean('all'), fn ($q) => $q->where('active', true))->orderBy('name')->get()]);
    }

    public function storeRecipe(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(null));
        $recipe = DB::transaction(function () use ($data): ProductionRecipe {
            $this->checkOutput($data);
            $recipe = ProductionRecipe::query()->create(collect($data)->except('items')->all());
            $recipe->items()->createMany($data['items']);

            return $recipe;
        });

        return response()->json($recipe->load('output:id,name,unit', 'items.ingredient:id,name,unit'), 201);
    }

    public function updateRecipe(Request $request, ProductionRecipe $recipe): JsonResponse
    {
        $data = $request->validate($this->rules($recipe));
        DB::transaction(function () use ($recipe, $data): void {
            $this->checkOutput($data + ['output_ingredient_id' => $recipe->output_ingredient_id]);
            $recipe->update(collect($data)->except('items')->all());
            if (isset($data['items'])) {
                $recipe->items()->delete();
                $recipe->items()->createMany($data['items']);
            }
        });

        return response()->json($recipe->load('output:id,name,unit', 'items.ingredient:id,name,unit'));
    }

    public function produce(Request $request, Production $production): JsonResponse
    {
        $data = $request->validate([
            'production_recipe_id' => ['required', 'integer', 'exists:production_recipes,id'],
            'batches' => ['required', 'numeric', 'gt:0', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], ['batches.required' => 'Escribe cuántas tandas hiciste.']);
        $key = $this->idempotencyKey($request) ?? throw new BusinessRuleException('Falta la clave de la operación. Actualiza la app.', 'idempotency_required', 422);
        $result = $production->produce($request->user(), ProductionRecipe::query()->findOrFail($data['production_recipe_id']), (string) $data['batches'], $key, $data['notes'] ?? null);

        return response()->json($result['batch']->load('recipe.output:id,name,unit')->toArray() + ['replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
    }

    public function history(Request $request): JsonResponse
    {
        return response()->json(ProductionBatch::query()->where('branch_id', $request->user()->branch_id)
            ->with('recipe:id,name,output_ingredient_id', 'recipe.output:id,name,unit', 'user:id,name')
            ->orderByDesc('produced_at')->paginate($this->perPage($request)));
    }

    private function rules(?ProductionRecipe $recipe): array
    {
        $req = $recipe ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'max:120', Rule::unique('production_recipes', 'name')->ignore($recipe?->id)],
            'output_ingredient_id' => [$recipe ? 'prohibited' : 'required', 'integer', 'exists:ingredients,id'],
            'yield_quantity' => [$req, 'numeric', 'gt:0', 'max:10000000'],
            'shelf_life_days' => ['sometimes', 'integer', 'between:1,365'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'active' => ['sometimes', 'boolean'],
            'items' => [$req, 'array', 'min:1', 'max:40'],
            'items.*.ingredient_id' => ['required', 'integer', 'distinct', 'exists:ingredients,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:10000000'],
        ];
    }

    private function checkOutput(array $data): void
    {
        $output = Ingredient::query()->findOrFail($data['output_ingredient_id']);
        if (! $output->is_produced) {
            $output->update(['is_produced' => true]);
        }
        if (collect($data['items'] ?? [])->contains('ingredient_id', $output->id)) {
            throw new BusinessRuleException("{$output->name} no puede ser ingrediente de sí mismo.", 'circular_recipe', 422, [], 'items');
        }
    }
}
