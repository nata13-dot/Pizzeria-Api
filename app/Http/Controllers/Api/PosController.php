<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BranchSetting;
use App\Models\Combo;
use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\ProductCategory;
use App\Services\BusinessClock;
use App\Services\CatalogCache;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Datos que el punto de venta necesita para armar un pedido. */
class PosController extends Controller
{
    public function catalog(Request $request, CatalogCache $cache, BusinessClock $clock): JsonResponse
    {
        $branchId = $request->user()->branch_id;
        $today = $clock->today($branchId);
        $data = $cache->remember("pos:{$branchId}", function () use ($branchId): array {
            $url = fn (?string $p) => $p ? Storage::disk('public')->url($p) : null;
            $categories = ProductCategory::query()->where('active', true)->orderBy('sort_order')->orderBy('name')
                ->with(['products' => fn ($q) => $q->where('active', true)->orderBy('sort_order')->orderBy('name')->with([
                    'sizes' => fn ($q) => $q->where('active', true)->orderBy('sort_order')->with(['sizeExtras' => fn ($q) => $q->where('active', true)->whereHas('extra', fn ($e) => $e->where('active', true))->with('extra:id,name,kind,sort_order')]),
                    'flavors' => fn ($q) => $q->where('active', true)->orderBy('sort_order')->orderBy('name'),
                ])])->get();

            return [
                'categories' => $categories->map(fn ($c) => [
                    'id' => $c->id, 'name' => $c->name,
                    'products' => $c->products->filter(fn ($p) => $p->sizes->isNotEmpty())->map(fn ($p) => [
                        'id' => $p->id, 'name' => $p->name, 'description' => $p->description, 'image_url' => $url($p->image_path),
                        'sizes' => $p->sizes->map(fn ($s) => [
                            'id' => $s->id, 'name' => $s->name, 'price' => $s->price,
                            'min_flavors' => $s->min_flavors, 'max_flavors' => $s->max_flavors,
                            'included_flavors' => $s->included_flavors, 'extra_flavor_price' => $s->extra_flavor_price, 'allows_half_and_half' => $s->allows_half_and_half,
                            'extras' => $s->sizeExtras->sortBy(fn ($e) => $e->extra->sort_order)->values()->map(fn ($e) => [
                                'id' => $e->id, 'name' => $e->extra->name, 'kind' => $e->extra->kind, 'price' => $e->price,
                            ]),
                        ])->values(),
                        'flavors' => $p->flavors->map(fn ($f) => ['id' => $f->id, 'name' => $f->name, 'description' => $f->description, 'image_url' => $url($f->image_path)])->values(),
                    ])->values(),
                ])->filter(fn ($c) => $c['products']->isNotEmpty())->values(),
                'combos' => Combo::query()->where('active', true)->orderBy('sort_order')->orderBy('name')
                    ->with(['items' => fn ($q) => $q->orderBy('sort_order')->with('size.product:id,name', 'flavors:id,name')])->get()
                    ->map(fn (Combo $c) => [
                        'id' => $c->id, 'name' => $c->name, 'description' => $c->description, 'price' => $c->price,
                        'image_url' => $url($c->image_path), 'available_days' => explode(',', $c->available_days),
                        'starts_on' => $c->starts_on?->toDateString(), 'ends_on' => $c->ends_on?->toDateString(),
                        'items' => $c->items->map(fn ($i) => [
                            'id' => $i->id, 'size_id' => $i->size_id, 'quantity' => $i->quantity, 'allows_extras' => $i->allows_extras,
                            'name' => $i->size->product->name.' '.mb_strtolower($i->size->name),
                            'flavor_ids' => $i->restrict_flavors ? $i->flavors->pluck('id') : null,
                        ]),
                    ]),
                'zones' => DeliveryZone::query()->where('branch_id', $branchId)->where('active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'fee']),
                'settings' => BranchSetting::query()->findOrFail($branchId)->only(['half_and_half_price', 'loyalty_enabled', 'loyalty_point_value', 'allow_sale_without_stock']),
            ];
        });

        // La disponibilidad de paquetes depende del día: se calcula fuera de la caché.
        $data['combos'] = collect($data['combos'])->map(function (array $c) use ($today): array {
            $day = strtolower(CarbonImmutable::parse($today)->format('D'));
            $c['available_today'] = in_array($day, $c['available_days'], true)
                && (! $c['starts_on'] || $c['starts_on'] <= $today) && (! $c['ends_on'] || $c['ends_on'] >= $today);

            return $c;
        })->values();

        return response()->json($data + ['version' => $cache->version(), 'business_date' => $today]);
    }

    /** Buscar cliente por teléfono mientras se escribe (desde 4 dígitos). */
    public function customers(Request $request): JsonResponse
    {
        $phone = Phone::normalize($request->string('phone')->toString());
        if (! $phone || strlen($phone) < 4) {
            return response()->json(['data' => []]);
        }
        $customers = Customer::query()->where('active', true)->where('phone', 'like', $phone.'%')
            ->with(['addresses' => fn ($q) => $q->where('active', true)->orderByDesc('is_default')->with('zone:id,name,fee')])
            ->orderBy('phone')->limit(8)->get();

        return response()->json(['data' => $customers]);
    }
}
