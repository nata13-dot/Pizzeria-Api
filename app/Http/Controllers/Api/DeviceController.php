<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Jobs\SendPushNotifications;
use App\Models\Device;
use App\Models\Notification;
use App\Models\PushDelivery;
use App\Services\FcmClient;
use App\Services\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DeviceController extends Controller
{
    public const SOUNDS = ['default', 'campana', 'cocina', 'suave', 'ding'];

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $request->user()->devices()->orderByDesc('last_seen_at')->get()]);
    }

    /** Registra el token FCM del dispositivo. Si el token era de otro usuario, pasa a este. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fcm_token' => ['required', 'string', 'max:512', 'regex:/^[\x21-\x7E]+$/'],
            'platform' => ['required', 'in:android,ios,web'],
            'name' => ['required', 'string', 'max:120'],
            'app_version' => ['nullable', 'string', 'max:30'],
            'sound' => ['sometimes', Rule::in(self::SOUNDS)],
        ]);

        $device = DB::transaction(function () use ($request, $data): Device {
            $device = Device::query()->where('fcm_token', $data['fcm_token'])->lockForUpdate()->first() ?? new Device(['fcm_token' => $data['fcm_token']]);
            $device->fill([
                'user_id' => $request->user()->id,
                'platform' => $data['platform'],
                'name' => $data['name'],
                'app_version' => $data['app_version'] ?? null,
                'active' => true,
                'token_failed_at' => null,
                'last_seen_at' => now(),
            ]);
            if (isset($data['sound'])) {
                $device->sound = $data['sound'];
            }
            $device->save();

            return $device;
        });

        return response()->json($device, $device->wasRecentlyCreated ? 201 : 200);
    }

    public function update(Request $request, Device $device): JsonResponse
    {
        $this->own($request, $device);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'sound' => ['sometimes', Rule::in(self::SOUNDS)],
            'muted_events' => ['sometimes', 'array'],
            'muted_events.*' => [Rule::in(array_keys(Notifier::EVENTS))],
        ]);
        $device->update($data);

        return response()->json($device);
    }

    public function destroy(Request $request, Device $device): JsonResponse
    {
        $this->own($request, $device);
        $device->update(['active' => false]);

        return response()->json(['message' => 'Este dispositivo ya no recibirá avisos.']);
    }

    /** Manda un aviso de prueba a un dispositivo y responde si llegó a Firebase. */
    public function test(Request $request, Device $device, FcmClient $fcm): JsonResponse
    {
        $this->own($request, $device);
        if (! $fcm->configured()) {
            throw new BusinessRuleException('El servidor todavía no tiene configurada la cuenta de Firebase. Avisa al administrador del sistema.', 'push_not_configured', 503);
        }
        $notification = Notification::query()->create([
            'branch_id' => $request->user()->branch_id, 'user_id' => $request->user()->id, 'event' => 'test',
            'title' => 'Aviso de prueba', 'body' => 'Si ves esto, los avisos funcionan en '.$device->name.'.', 'data' => ['event' => 'test'],
        ]);
        SendPushNotifications::dispatchSync([$notification->id], $device->id);

        $delivery = PushDelivery::query()->where('notification_id', $notification->id)->where('device_id', $device->id)->first();
        if ($delivery?->status !== 'sent') {
            throw new BusinessRuleException(
                'Firebase no aceptó el aviso para este dispositivo. Cierra la app, vuelve a abrirla y permite las notificaciones.',
                'push_failed', 502, ['error' => $delivery?->error_code],
            );
        }

        return response()->json(['message' => 'Aviso enviado. Debe llegar en unos segundos.']);
    }

    public function notifications(Request $request): JsonResponse
    {
        $page = Notification::query()->where('user_id', $request->user()->id)
            ->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            ->orderByDesc('id')->paginate($this->perPage($request, 30));

        return response()->json($page->toArray() + [
            'unread_count' => Notification::query()->where('user_id', $request->user()->id)->whereNull('read_at')->count(),
        ]);
    }

    public function markRead(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['sometimes', 'array', 'max:200'], 'ids.*' => ['integer']]);
        Notification::query()->where('user_id', $request->user()->id)->whereNull('read_at')
            ->when(isset($data['ids']), fn ($q) => $q->whereIn('id', $data['ids']))
            ->update(['read_at' => now()]);

        return response()->json(['message' => 'Avisos marcados como leídos.']);
    }

    private function own(Request $request, Device $device): void
    {
        abort_if($device->user_id !== $request->user()->id, 404);
    }
}
