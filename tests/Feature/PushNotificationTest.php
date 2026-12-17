<?php

namespace Tests\Feature;

use App\Models\Device;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PushNotificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->catalog();
        $this->stock();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        config(['services.firebase.credentials_json' => json_encode([
            'project_id' => 'pizzeria-prueba', 'client_email' => 'push@pizzeria-prueba.iam.gserviceaccount.com', 'private_key' => $pem,
        ])]);
    }

    private function fakeFcm(array $sendResponse = ['name' => 'projects/pizzeria-prueba/messages/1'], int $status = 200): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'token-google', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response($sendResponse, $status),
        ]);
    }

    private function registerDevice(string $role, string $token, string $sound = 'cocina'): int
    {
        return $this->as($role)->postJson('/api/v2/devices', ['fcm_token' => $token, 'platform' => 'android', 'name' => 'Tablet '.$role, 'sound' => $sound])
            ->assertSuccessful()->json('id');
    }

    public function test_new_order_is_pushed_to_kitchen_with_order_channel(): void
    {
        $this->fakeFcm();
        $this->registerDevice('cocina', 'token-cocina-1');
        $this->registerDevice('repartidor', 'token-repartidor-1');

        $id = $this->placeOrder(['items' => [$this->halfAndHalfItem()]])->assertCreated()->json('id');

        Http::assertSent(function (Request $request) use ($id): bool {
            if (! str_contains($request->url(), 'fcm.googleapis.com/v1/projects/pizzeria-prueba/messages:send')) {
                return false;
            }
            $message = $request['message'];

            return $request->hasHeader('Authorization', 'Bearer token-google')
                && $message['token'] === 'token-cocina-1'
                && $message['notification']['title'] === 'Pedido nuevo #1'
                && $message['data']['order_id'] === (string) $id
                && $message['data']['event'] === 'order_to_kitchen'
                && $message['android']['priority'] === 'high'
                && $message['android']['notification']['channel_id'] === 'pedidos_cocina';
        });
        // Solo cocina; reparto no recibe pedidos nuevos.
        Http::assertSentCount(2); // token OAuth + 1 mensaje
        $this->assertDatabaseHas('push_deliveries', ['status' => 'sent', 'fcm_message_id' => 'projects/pizzeria-prueba/messages/1']);
    }

    public function test_the_google_token_request_is_a_signed_jwt(): void
    {
        $this->fakeFcm();
        $this->registerDevice('cocina', 'token-cocina-1');
        $this->placeOrder(['items' => [$this->halfAndHalfItem()]])->assertCreated();

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'oauth2.googleapis.com/token')) {
                return false;
            }
            [, $payload] = explode('.', $request['assertion']);
            $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);

            return $request['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
                && $claims['iss'] === 'push@pizzeria-prueba.iam.gserviceaccount.com'
                && $claims['scope'] === 'https://www.googleapis.com/auth/firebase.messaging';
        });
    }

    public function test_dead_token_disables_device(): void
    {
        $this->fakeFcm(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404);
        $device = $this->registerDevice('cocina', 'token-viejo');

        $this->placeOrder(['items' => [$this->halfAndHalfItem()]])->assertCreated();

        $this->assertFalse(Device::find($device)->active);
        $this->assertDatabaseHas('push_deliveries', ['device_id' => $device, 'status' => 'failed', 'error_code' => 'UNREGISTERED']);
    }

    public function test_push_failure_never_breaks_the_sale(): void
    {
        Http::fake(['*' => fn () => throw new ConnectionException('sin internet')]);
        $this->registerDevice('cocina', 'token-cocina-1');

        $this->placeOrder(['items' => [$this->halfAndHalfItem()]])->assertCreated();
        $this->assertDatabaseHas('notifications', ['event' => 'order_to_kitchen']);
    }

    public function test_muted_events_are_not_pushed_but_stay_in_inbox(): void
    {
        $this->fakeFcm();
        $device = $this->registerDevice('cocina', 'token-cocina-1');
        $this->as('cocina')->putJson("/api/v2/devices/{$device}", ['muted_events' => ['order_to_kitchen']])->assertOk();

        $this->placeOrder(['items' => [$this->halfAndHalfItem()]])->assertCreated();

        Http::assertNothingSent();
        $this->as('cocina')->getJson('/api/v2/notifications')->assertOk()->assertJsonPath('unread_count', 1)->assertJsonPath('data.0.event', 'order_to_kitchen');
        $this->as('cocina')->postJson('/api/v2/notifications/read')->assertOk();
        $this->as('cocina')->getJson('/api/v2/notifications')->assertJsonPath('unread_count', 0);
    }

    public function test_ready_delivery_goes_to_assigned_driver_only(): void
    {
        $this->fakeFcm();
        $this->registerDevice('repartidor', 'token-repartidor-1');
        $other = $this->user('repartidor')->replicate()->fill(['username' => 'repartidor2']);
        $other->save();

        $id = $this->placeOrder(['type' => 'delivery', 'contact_phone' => '5512345678', 'delivery' => ['address' => 'Calle 1', 'zone_id' => $this->ids['zone']], 'items' => [$this->halfAndHalfItem()]])->json('id');
        $this->as('administrador')->putJson("/api/v2/orders/{$id}/driver", ['driver_id' => $other->id])->assertOk();
        $this->as('cocina')->postJson("/api/v2/orders/{$id}/status", ['status' => 'ready'])->assertOk();

        $this->assertSame(0, DB::table('notifications')->where('user_id', $this->user('repartidor')->id)->count());
        // Se asignó mientras cocina lo preparaba: solo recibe el aviso de "listo".
        $this->assertSame(1, DB::table('notifications')->where('user_id', $other->id)->count());
    }

    public function test_token_moves_to_new_user_on_shared_device(): void
    {
        $this->registerDevice('cajero', 'token-compartido');
        $this->registerDevice('cocina', 'token-compartido');

        $this->assertSame(1, Device::count());
        $this->assertSame($this->user('cocina')->id, Device::first()->user_id);
    }

    public function test_test_push_reports_result(): void
    {
        $this->fakeFcm();
        $device = $this->registerDevice('cocina', 'token-cocina-1');
        $this->as('cocina')->postJson("/api/v2/devices/{$device}/test")->assertOk();
        $this->as('cajero')->postJson("/api/v2/devices/{$device}/test")->assertNotFound();
    }
}
