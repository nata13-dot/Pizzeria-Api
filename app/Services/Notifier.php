<?php

namespace App\Services;

use App\Jobs\SendPushNotifications;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Avisa a los roles suscritos a un evento: guarda el aviso en la bandeja de
 * cada usuario y lo manda por push cuando la transacción se confirma (así no
 * se avisa de un pedido que al final no se guardó).
 */
class Notifier
{
    public const EVENTS = [
        'order_to_kitchen' => 'Pedido nuevo para cocina',
        'order_ready_for_delivery' => 'Pedido listo para repartir',
        'order_ready_for_pickup' => 'Pedido listo para entregar en mostrador',
        'stock_low' => 'Insumo por acabarse o agotado',
        'stock_expiring' => 'Insumo por caducar o caducado',
        'order_cancelled' => 'Pedido cancelado',
        'cash_difference' => 'Diferencia al cerrar caja',
        'cash_closed' => 'Caja cerrada',
    ];

    /** Eventos que deben sonar aunque el teléfono esté en reposo. */
    public const URGENT = ['order_to_kitchen', 'order_ready_for_delivery', 'order_ready_for_pickup'];

    /**
     * @param  array<string, scalar|null>  $data
     * @param  list<int>  $onlyUserIds  Limita a estos usuarios (ej. el repartidor asignado).
     */
    /** @param string|null $unlessEvent no avisa a quien ya recibe ese otro evento (evita avisos repetidos). */
    public function notify(int $branchId, string $event, string $title, string $body, array $data = [], array $onlyUserIds = [], ?string $unlessEvent = null): void
    {
        $users = User::query()
            ->where('branch_id', $branchId)
            ->where('active', true)
            ->whereIn('role_id', DB::table('role_notification_events')->where('event', $event)->select('role_id'))
            ->when($onlyUserIds !== [], fn ($q) => $q->whereIn('id', $onlyUserIds))
            ->when($unlessEvent !== null, fn ($q) => $q->whereNotIn('role_id', DB::table('role_notification_events')->where('event', $unlessEvent)->select('role_id')))
            ->pluck('id');
        if ($users->isEmpty()) {
            return;
        }

        $ids = [];
        foreach ($users as $userId) {
            $ids[] = Notification::query()->create([
                'branch_id' => $branchId,
                'user_id' => $userId,
                'event' => $event,
                'title' => mb_substr($title, 0, 120),
                'body' => mb_substr($body, 0, 500),
                'data' => $data + ['event' => $event],
            ])->id;
        }

        DB::afterCommit(fn () => $this->dispatch($ids));
    }

    /** @param list<int> $notificationIds */
    private function dispatch(array $notificationIds): void
    {
        match (config('services.firebase.send_mode', 'after_response')) {
            'sync' => SendPushNotifications::dispatchSync($notificationIds),
            'queue' => SendPushNotifications::dispatch($notificationIds),
            default => SendPushNotifications::dispatchAfterResponse($notificationIds),
        };
    }
}
