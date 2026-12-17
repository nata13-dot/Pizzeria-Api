<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BranchSetting;
use App\Models\BusinessProfile;
use App\Models\DeliveryZone;
use App\Services\Audit;
use App\Services\CatalogCache;
use App\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    public function __construct(private readonly Audit $audit, private readonly CatalogCache $catalog) {}

    public function show(Request $request): JsonResponse
    {
        $branchId = $request->user()->branch_id;

        return response()->json([
            'settings' => BranchSetting::query()->findOrFail($branchId),
            'profile' => $this->profileData(BusinessProfile::query()->findOrFail($branchId)),
        ]);
    }

    public function update(Request $request, Settings $settings): JsonResponse
    {
        $data = $request->validate([
            'half_and_half_price' => ['sometimes', 'numeric', 'min:0', 'max:9999'],
            'kitchen_lead_minutes' => ['sometimes', 'integer', 'between:0,240'],
            'delivery_lead_minutes' => ['sometimes', 'integer', 'between:0,240'],
            'show_prices_in_kitchen' => ['sometimes', 'boolean'],
            'courtesy_requires_admin' => ['sometimes', 'boolean'],
            'allow_sale_without_stock' => ['sometimes', 'boolean'],
            'loyalty_enabled' => ['sometimes', 'boolean'],
            'loyalty_amount_per_point' => ['sometimes', 'numeric', 'min:1', 'max:100000'],
            'loyalty_point_value' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'loyalty_points_expire_days' => ['sometimes', 'nullable', 'integer', 'between:1,3650'],
        ]);
        $row = BranchSetting::query()->findOrFail($request->user()->branch_id);
        $old = $row->only(array_keys($data));
        $row->update($data);
        $settings->forget($row->branch_id);
        $this->catalog->bump();
        $this->audit->log($request->user(), 'settings.updated', 'branch_settings', $row->branch_id, $old, $data);

        return response()->json($row);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'display_name' => ['sometimes', 'string', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'whatsapp' => ['sometimes', 'nullable', 'string', 'max:20'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'primary_color' => ['sometimes', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:500'],
            'social_links' => ['sometimes', 'nullable', 'array', 'max:6'],
            'social_links.*' => ['string', 'max:200'],
            'logo' => ['sometimes', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024'],
        ], ['primary_color.regex' => 'El color debe tener el formato #RRGGBB.']);
        $profile = BusinessProfile::query()->findOrFail($request->user()->branch_id);
        if ($request->hasFile('logo')) {
            $old = $profile->logo_path;
            $data['logo_path'] = $request->file('logo')->store('logos', 'public');
            if ($old) {
                Storage::disk('public')->delete($old);
            }
        }
        unset($data['logo']);
        $profile->update($data);

        return response()->json($this->profileData($profile));
    }

    public function zones(Request $request): JsonResponse
    {
        return response()->json(['data' => DeliveryZone::query()->where('branch_id', $request->user()->branch_id)
            ->orderByDesc('active')->orderBy('sort_order')->orderBy('name')->get()]);
    }

    public function storeZone(Request $request): JsonResponse
    {
        $branchId = $request->user()->branch_id;
        $data = $request->validate($this->zoneRules($branchId, null));
        $zone = DeliveryZone::query()->create($data + ['branch_id' => $branchId]);
        $this->catalog->bump();

        return response()->json($zone, 201);
    }

    public function updateZone(Request $request, DeliveryZone $zone): JsonResponse
    {
        abort_if($zone->branch_id !== $request->user()->branch_id, 404);
        $zone->update($request->validate($this->zoneRules($zone->branch_id, $zone)));
        $this->catalog->bump();

        return response()->json($zone);
    }

    private function zoneRules(int $branchId, ?DeliveryZone $zone): array
    {
        return [
            'name' => [$zone ? 'sometimes' : 'required', 'string', 'max:100', Rule::unique('delivery_zones')->where('branch_id', $branchId)->ignore($zone?->id)],
            'fee' => [$zone ? 'sometimes' : 'required', 'numeric', 'min:0', 'max:9999'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * El logo como data URL para dibujarlo dentro del ticket (la imagen del ticket no puede cargar
     * archivos de otro origen). Solo lo pide quien puede imprimir tickets.
     */
    public function logo(Request $request): JsonResponse
    {
        $profile = BusinessProfile::query()->findOrFail($request->user()->branch_id);
        $disk = Storage::disk('public');
        if (! $profile->logo_path || ! $disk->exists($profile->logo_path)) {
            return response()->json(['data_url' => null]);
        }
        $mime = $disk->mimeType($profile->logo_path) ?: 'image/png';
        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return response()->json(['data_url' => null]);
        }

        return response()->json(['data_url' => 'data:'.$mime.';base64,'.base64_encode($disk->get($profile->logo_path))]);
    }

    private function profileData(BusinessProfile $profile): array
    {
        return $profile->toArray() + ['logo_url' => $profile->logo_path ? Storage::disk('public')->url($profile->logo_path) : null];
    }
}
