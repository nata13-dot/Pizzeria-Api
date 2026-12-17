<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Services\Cash;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CashController extends Controller
{
    public function __construct(private readonly Cash $cash) {}

    /** Caja abierta con su resumen; null si no hay caja abierta. */
    public function current(Request $request): JsonResponse
    {
        $session = $this->cash->current($request->user()->branch_id);

        return response()->json(['session' => $session ? $this->view($session) : null]);
    }

    public function open(Request $request): JsonResponse
    {
        $data = $request->validate(['opening_amount' => ['required', 'numeric', 'min:0', 'max:100000']],
            ['opening_amount.required' => 'Escribe con cuánto efectivo empieza la caja (puede ser 0).']);
        $session = $this->cash->open($request->user(), (string) $data['opening_amount']);

        return response()->json(['session' => $this->view($session)], 201);
    }

    public function close(Request $request, CashSession $session): JsonResponse
    {
        $this->own($request, $session);
        $data = $request->validate([
            'counted_cash' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], ['counted_cash.required' => 'Cuenta el efectivo de la caja y escribe el total.']);
        $session = $this->cash->close($session, $request->user(), (string) $data['counted_cash'], $data['notes'] ?? null);

        return response()->json(['session' => $this->view($session)]);
    }

    public function storeMovement(Request $request): JsonResponse
    {
        $data = $request->validate([
            'direction' => ['required', 'in:in,out'],
            'category' => ['required', 'in:expense,withdrawal,deposit,other'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'description' => ['required', 'string', 'min:3', 'max:255'],
        ], ['description.required' => 'Escribe para qué fue el movimiento.']);
        $session = $this->cash->requireOpen($request->user()->branch_id, 'registrar una entrada o salida de efectivo');
        $movement = $this->cash->movement($session, $request->user(), $data['direction'], $data['category'], (string) $data['amount'], $data['description']);

        return response()->json($movement, 201);
    }

    public function voidMovement(Request $request, CashMovement $movement): JsonResponse
    {
        $session = CashSession::query()->findOrFail($movement->cash_session_id);
        $this->own($request, $session);
        if ($session->status !== 'open') {
            throw new BusinessRuleException('Solo se pueden anular movimientos de la caja abierta.', 'cash_closed', 409);
        }
        if ($movement->purchase_id) {
            throw new BusinessRuleException('Este movimiento es de una compra. Cancela la compra en Compras.', 'purchase_movement', 409);
        }
        $movement->forceFill(['voided_by' => $request->user()->id, 'voided_at' => now()])->save();

        return response()->json(['message' => 'Movimiento anulado.']);
    }

    public function history(Request $request): JsonResponse
    {
        $page = CashSession::query()->where('branch_id', $request->user()->branch_id)
            ->with('opener:id,name', 'closer:id,name')->orderByDesc('opened_at')
            ->paginate($this->perPage($request, 20));

        return response()->json($page);
    }

    public function show(Request $request, CashSession $session): JsonResponse
    {
        $this->own($request, $session);

        return response()->json(['session' => $this->view($session)]);
    }

    private function view(CashSession $session): array
    {
        $session->load('opener:id,name', 'closer:id,name');

        return $session->toArray() + [
            'summary' => $this->cash->summary($session),
            'movements' => $session->movements()->with('user:id,name')->orderByDesc('id')->get(),
        ];
    }

    private function own(Request $request, CashSession $session): void
    {
        abort_if($session->branch_id !== $request->user()->branch_id, 404);
    }
}
