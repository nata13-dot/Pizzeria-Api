<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Services\Purchases;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PurchaseController extends Controller
{
    public function __construct(private readonly Purchases $purchases) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d']]);
        $page = Purchase::query()->where('branch_id', $request->user()->branch_id)
            ->with('supplier:id,name', 'user:id,name')->withCount('items')
            ->when($request->filled('from'), fn ($q) => $q->where('purchased_on', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($q) => $q->where('purchased_on', '<=', $request->input('to')))
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->integer('supplier_id')))
            ->orderByDesc('purchased_on')->orderByDesc('id')->paginate($this->perPage($request));

        return response()->json($page);
    }

    public function show(Request $request, Purchase $purchase): JsonResponse
    {
        abort_if($purchase->branch_id !== $request->user()->branch_id, 404);

        return response()->json($purchase->load('supplier:id,name', 'user:id,name', 'items.ingredient:id,name,unit', 'items.presentation:id,name'));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'purchased_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now()->subDays(90)->toDateString()],
            'paid_with' => ['required', 'in:cash_register,owner,transfer,credit'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:80'],
            'items.*.ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'items.*.presentation_id' => ['nullable', 'integer'],
            'items.*.presentation_quantity' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:10000000'],
            'items.*.total_cost' => ['required_without:items.*.unit_price', 'nullable', 'numeric', 'min:0', 'max:1000000'],
            'items.*.unit_price' => ['required_without:items.*.total_cost', 'nullable', 'numeric', 'min:0', 'max:1000000'],
            'items.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'items.required' => 'Agrega al menos un insumo a la compra.',
            'purchased_on.after_or_equal' => 'Solo se pueden registrar compras de los últimos 90 días.',
            'items.*.total_cost.required_without' => 'Escribe el precio o el total.',
        ]);
        $data['idempotency_key'] = $this->idempotencyKey($request)
            ?? throw new BusinessRuleException('Falta la clave de la operación. Actualiza la app.', 'idempotency_required', 422);
        $result = $this->purchases->create($request->user(), $data);

        return response()->json($result['purchase']->load('items.ingredient:id,name,unit')->toArray() + ['replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
    }

    public function cancel(Request $request, Purchase $purchase): JsonResponse
    {
        abort_if($purchase->branch_id !== $request->user()->branch_id, 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']], ['reason.required' => 'Escribe por qué se cancela la compra.']);

        return response()->json($this->purchases->cancel($purchase, $request->user(), $data['reason']));
    }

    public function suggestions(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->purchases->suggestions($request->user()->branch_id)]);
    }
}
