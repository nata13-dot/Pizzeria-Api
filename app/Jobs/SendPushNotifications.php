<?php

namespace App\Jobs;

use App\Models\Device;
use App\Models\Notification;
use App\Models\PushDelivery;
use App\Services\FcmClient;
use App\Services\Notifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SendPushNotifications implements ShouldQueue
{
    use Queueable;

    /** @param list<int> $notificationIds */
    public function __construct(public readonly array $notificationIds, public readonly ?int $onlyDeviceId = null) {}

    public function handle(FcmClient $fcm): void
    {
        if (! $fcm->configured()) {
            Log::warning('Avisos push sin enviar: falta configurar la cuenta de servicio de Firebase.');

            return;
        }

        $notifications = Notification::query()->whereIn('id', $this->notificationIds)->get();
        foreach ($notifications as $notification) {
            $devices = Device::query()->where('user_id', $notification->user_id)->where('active', true)
                ->when($this->onlyDeviceId, fn ($q) => $q->whereKey($this->onlyDeviceId))->get()
                ->reject(fn (Device $d): bool => in_array($notification->event, (array) $d->muted_events, true));

            foreach ($devices as $device) {
                $this->sendTo($fcm, $notification, $device);
            }
        }
    }

    private function sendTo(FcmClient $fcm, Notification $notification, Device $device): void
    {
        $delivery = PushDelivery::query()->firstOrCreate(
            ['notification_id' => $notification->id, 'device_id' => $device->id],
            ['status' => 'pending'],
        );
        if ($delivery->status === 'sent') {
            return;
        }

        $urgent = in_array($notification->event, Notifier::URGENT, true);
        $data = collect((array) $notification->data)
            ->map(fn ($v): string => is_scalar($v) ? (string) $v : (string) json_encode($v))
            ->put('notification_id', (string) $notification->id)
            ->all();
        $result = $fcm->send(
            $device->fcm_token, $notification->title, $notification->body, $data,
            $urgent ? 'pedidos_'.$device->sound : 'avisos', $device->sound, $urgent,
        );

        $delivery->forceFill([
            'status' => $result['ok'] ? 'sent' : 'failed',
            'fcm_message_id' => $result['message_id'] ?? null,
            'error_code' => $result['error'] ?? null,
            'attempts' => $delivery->attempts + 1,
            'sent_at' => $result['ok'] ? now() : null,
        ])->save();

        if (! $result['ok'] && ($result['dead_token'] ?? false)) {
            $device->forceFill(['active' => false, 'token_failed_at' => now()])->save();
        }
    }
}
