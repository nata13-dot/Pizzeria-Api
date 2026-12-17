<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\LoyaltyMovement;
use App\Models\Order;
use App\Services\Audit;
use App\Services\Loyalty;
use App\Support\Dec;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $search = trim($request->string('search')->toString());
        $phone = Phone::normalize($search);
        $customers = Customer::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")
                ->when($phone && strlen($phone) >= 3, fn ($x) => $x->orWhere('phone', 'like', "%{$phone}%"))))
            ->when($request->has('active'), fn ($q) => $q->where('active', $request->boolean('active')))
            ->orderByDesc('last_order_at')->orderBy('name')
            ->paginate($this->perPage($request));

        return response()->json($customers);
    }

    public function show(Customer $customer): JsonResponse
    {
        return response()->json($customer->load(['addresses' => fn ($q) => $q->where('active', true)->orderByDesc('is_default')->with('zone:id,name,fee')])->toArray() + [
            'recent_orders' => Order::query()->where('customer_id', $customer->id)->orderByDesc('confirmed_at')->limit(10)
                ->get(['id', 'daily_number', 'business_date', 'status', 'total', 'type']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $customer = Customer::query()->create($data);

        return response()->json($customer, 201);
    }

    public function update(Request $request, Customer $customer): JsonResponse
    {
        $customer->update($this->validated($request, $customer));

        return response()->json($customer);
    }

    public function storeAddress(Request $request, Customer $customer): JsonResponse
    {
        $data = $this->addressData($request, true);
        $address = DB::transaction(function () use ($customer, $data): CustomerAddress {
            $isDefault = ($data['is_default'] ?? false) || ! $customer->addresses()->where('active', true)->exists();
            if ($isDefault) {
                $customer->addresses()->update(['is_default' => false]);
            }

            return $customer->addresses()->create(['is_default' => $isDefault] + $data);
        });

        return response()->json($address->load('zone:id,name,fee'), 201);
    }

    public function updateAddress(Request $request, Customer $customer, CustomerAddress $address): JsonResponse
    {
        abort_if($address->customer_id !== $customer->id, 404);
        $data = $this->addressData($request, false);
        DB::transaction(function () use ($customer, $address, $data): void {
            if ($data['is_default'] ?? false) {
                $customer->addresses()->where('id', '!=', $address->id)->update(['is_default' => false]);
            }
            $address->update($data);
        });

        return response()->json($address->load('zone:id,name,fee'));
    }

    public function loyalty(Request $request, Customer $customer): JsonResponse
    {
        return response()->json(LoyaltyMovement::query()->where('customer_id', $customer->id)->orderByDesc('id')->paginate($this->perPage($request)));
    }

    public function adjustPoints(Request $request, Customer $customer, Loyalty $loyalty, Audit $audit): JsonResponse
    {
        $data = $request->validate([
            'points' => ['required', 'numeric', 'not_in:0', 'between:-100000,100000'],
            'note' => ['required', 'string', 'min:3', 'max:255'],
        ], ['note.required' => 'Escribe el motivo del ajuste.', 'points.not_in' => 'Los puntos no pueden ser 0.']);
        $movement = DB::transaction(fn () => $loyalty->adjust($request->user()->branch_id, $customer, Dec::money($data['points']), $data['note'], $request->user()->id));
        $audit->log($request->user(), 'loyalty.adjusted', 'customer', $customer->id, null, $data);

        return response()->json(['movement' => $movement, 'points_balance' => $movement->balance_after]);
    }

    private function validated(Request $request, ?Customer $customer): array
    {
        $data = $request->validate([
            'phone' => [$customer ? 'sometimes' : 'required', 'string', 'max:20'],
            'name' => [$customer ? 'sometimes' : 'required', 'string', 'max:120'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['phone'])) {
            if (! Phone::isValid($data['phone'])) {
                throw new BusinessRuleException('El teléfono debe tener 10 dígitos.', 'invalid_phone', 422, [], 'phone');
            }
            $data['phone'] = Phone::normalize($data['phone']);
            $taken = Customer::query()->where('phone', $data['phone'])->when($customer, fn ($q) => $q->where('id', '!=', $customer->id))->first();
            if ($taken) {
                throw new BusinessRuleException("Ese teléfono ya es de {$taken->name}.", 'duplicate_phone', 422, ['customer_id' => $taken->id], 'phone');
            }
        }

        return $data;
    }

    private function addressData(Request $request, bool $creating): array
    {
        return $request->validate([
            'label' => ['sometimes', 'string', 'max:40'],
            'address' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'references' => ['sometimes', 'nullable', 'string', 'max:255'],
            'map_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'delivery_zone_id' => ['sometimes', 'nullable', 'integer', 'exists:delivery_zones,id'],
            'is_default' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
        ]);
    }
}
