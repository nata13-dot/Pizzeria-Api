<?php

namespace Tests\Feature;

use App\Models\InventoryBatch;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->catalog();
        $this->stock();
    }

    public function test_half_and_half_price_is_fixed_and_recipe_uses_half_of_each_flavor(): void
    {
        $response = $this->placeOrder(['items' => [$this->halfAndHalfItem(), ['size_id' => $this->ids['refresco_size'], 'quantity' => 2]]])
            ->assertCreated()
            ->assertJsonPath('subtotal', '304.00')   // 189 + 20 + 45 + 2 × 25
            ->assertJsonPath('total', '304.00')
            ->assertJsonPath('daily_number', 1)
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('payment_status', 'unpaid');

        $pizza = $response->json('items.0');
        $this->assertSame('189.00', $pizza['unit_price']);
        $this->assertSame('20.00', $pizza['half_and_half_price']);
        $this->assertSame('45.00', $pizza['extras_price']);
        $this->assertSame('0.5000', $pizza['flavors'][0]['fraction']);

        // queso: base 250 + orilla 100 · jamón: 100×½ + 150×½ = 125 · piña: 80×½ = 40
        $this->assertSame('3650.000', $this->stockOf('queso'));
        $this->assertSame('1875.000', $this->stockOf('jamon'));
        $this->assertSame('960.000', $this->stockOf('pina'));
        $this->assertSame('19.000', $this->stockOf('masa'));
        $this->assertSame('22.000', $this->stockOf('refresco'));
    }

    public function test_cheese_is_taken_from_the_batch_that_expires_first(): void
    {
        $this->placeOrder(['items' => [$this->halfAndHalfItem()]])->assertCreated();

        $this->assertSame('650.000', (string) InventoryBatch::find($this->ids['queso_lote_pronto'])->remaining_quantity);
        $this->assertSame('3000.000', (string) InventoryBatch::find($this->ids['queso_lote_tarde'])->remaining_quantity);
    }

    public function test_extra_flavor_count_and_base_only_flavor(): void
    {
        $this->placeOrder(['items' => [['size_id' => $this->ids['grande'], 'flavors' => [$this->ids['queso_flavor']]]]])
            ->assertCreated()->assertJsonPath('total', '189.00');

        $this->placeOrder(['items' => [['size_id' => $this->ids['grande'], 'flavors' => []]]])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_item')
            ->assertJsonPath('message', 'Elige de 1 a 2 sabores para Pizza tradicional grande.')
            ->assertJsonStructure(['errors' => ['items.0.flavors']]);
    }

    public function test_same_idempotency_key_creates_only_one_order(): void
    {
        $payload = ['items' => [['size_id' => $this->ids['refresco_size']]]];
        $first = $this->placeOrder($payload, key: 'reintento-1')->assertCreated();
        $this->placeOrder($payload, key: 'reintento-1')->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('id', $first->json('id'));

        $this->assertSame(1, Order::count());
        $this->assertSame('23.000', $this->stockOf('refresco'));
    }

    public function test_daily_numbers_increase(): void
    {
        foreach ([1, 2, 3] as $expected) {
            $this->placeOrder(['items' => [['size_id' => $this->ids['refresco_size']]]])->assertJsonPath('daily_number', $expected);
        }
    }

    public function test_combo_needs_every_piece_and_charges_extras(): void
    {
        $part = fn (array $extras = []) => ['combo_item_id' => $this->ids['combo_item'], 'flavors' => [$this->ids['jamon_flavor']], 'extras' => $extras];

        $this->placeOrder(['items' => [['type' => 'combo', 'combo_id' => $this->ids['combo'], 'parts' => [$part()]]]])
            ->assertStatus(422)->assertJsonPath('message', 'Dos grandes: elige 2 × Pizza tradicional Grande.');

        $response = $this->placeOrder(['items' => [['type' => 'combo', 'combo_id' => $this->ids['combo'], 'parts' => [$part([$this->ids['orilla']]), $part()]]]])
            ->assertCreated()->assertJsonPath('total', '365.00') // 320 + orilla 45
            ->assertJsonCount(2, 'items.0.parts');
        $this->assertSame('combo', $response->json('items.0.line_type'));
        $this->assertSame('3400.000', $this->stockOf('queso')); // 2 × 250 + 100
        $this->assertSame('1700.000', $this->stockOf('jamon'));  // 2 × 150
    }

    public function test_combo_pieces_can_mix_flavors_and_pay_the_same_surcharge_as_alone(): void
    {
        $two = ['combo_item_id' => $this->ids['combo_item'], 'flavors' => [$this->ids['hawaiana'], $this->ids['jamon_flavor']]];
        $one = ['combo_item_id' => $this->ids['combo_item'], 'flavors' => [$this->ids['jamon_flavor']]];

        // Pizza del paquete en mitad y mitad: se suma el precio fijo, igual que fuera del paquete.
        $this->placeOrder(['items' => [['type' => 'combo', 'combo_id' => $this->ids['combo'], 'parts' => [$two, $one]]]])
            ->assertCreated()->assertJsonPath('total', '340.00') // 320 + mitad y mitad 20
            ->assertJsonPath('items.0.half_and_half_price', '20.00');

        // Tamaño sin mitad y mitad (como alitas en el tricombo): se cobra cada sabor extra.
        DB::table('product_sizes')->where('id', $this->ids['grande'])->update(['allows_half_and_half' => false, 'extra_flavor_price' => 15]);
        $this->placeOrder(['items' => [['type' => 'combo', 'combo_id' => $this->ids['combo'], 'parts' => [$two, $one]]]])
            ->assertCreated()->assertJsonPath('total', '335.00') // 320 + 1 sabor extra 15
            ->assertJsonPath('items.0.extra_flavors_price', '15.00');

        // Si el tamaño ya incluye 2 sabores (como 24 alitas incluyen 3), elegir 2 no cuesta extra.
        DB::table('product_sizes')->where('id', $this->ids['grande'])->update(['included_flavors' => 2]);
        $this->placeOrder(['items' => [['type' => 'combo', 'combo_id' => $this->ids['combo'], 'parts' => [$two, $one]]]])
            ->assertCreated()->assertJsonPath('total', '320.00');
    }

    public function test_included_flavors_cannot_exceed_the_maximum(): void
    {
        $this->as('administrador')->putJson("/api/v2/sizes/{$this->ids['grande']}", ['included_flavors' => 5])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_flavors')
            ->assertJsonPath('message', 'Los sabores incluidos en el precio no pueden ser más que el máximo de sabores.');
    }

    public function test_combo_not_available_on_other_days(): void
    {
        DB::table('combos')->update(['available_days' => 'mon']);
        if (strtolower(now('America/Mexico_City')->format('D')) === 'mon') {
            DB::table('combos')->update(['available_days' => 'tue']);
        }
        $parts = array_fill(0, 2, ['combo_item_id' => $this->ids['combo_item'], 'flavors' => [$this->ids['jamon_flavor']]]);
        $this->placeOrder(['items' => [['type' => 'combo', 'combo_id' => $this->ids['combo'], 'parts' => $parts]]])
            ->assertStatus(422)->assertJsonPath('code', 'combo_unavailable');
    }

    public function test_product_without_recipe_cannot_be_sold(): void
    {
        DB::table('flavor_recipe_items')->where('flavor_id', $this->ids['hawaiana'])->delete();
        $this->placeOrder(['items' => [['size_id' => $this->ids['grande'], 'flavors' => [$this->ids['hawaiana']]]]])
            ->assertStatus(422)->assertJsonPath('code', 'recipe_missing')
            ->assertJsonPath('message', 'Hawaiana en tamaño Grande no tiene receta. Un administrador debe completarla en Recetas.');
    }

    public function test_missing_stock_blocks_sale_unless_an_admin_authorizes(): void
    {
        $item = ['size_id' => $this->ids['refresco_size'], 'quantity' => 30];
        $this->placeOrder(['items' => [$item]])
            ->assertStatus(409)->assertJsonPath('code', 'insufficient_stock')
            ->assertJsonPath('details.missing.0.name', 'Refresco 600')
            ->assertJsonPath('details.missing.0.missing', '6.000');
        $this->assertSame('24.000', $this->stockOf('refresco'));

        $this->user('administrador');
        $this->placeOrder(['items' => [$item], 'allow_shortage' => true, 'approval' => ['username' => 'administrador', 'password' => 'incorrecta']])
            ->assertStatus(409)->assertJsonPath('details.approval', 'approval_invalid');

        // Aunque tenga permiso, al administrador también se le avisa antes de vender sin insumo.
        $this->placeOrder(['items' => [$item]], 'administrador')
            ->assertStatus(409)->assertJsonPath('details.can_override', true);

        $response = $this->placeOrder(['items' => [$item], 'allow_shortage' => true, 'approval' => ['username' => 'administrador', 'password' => 'Secreta123']])->assertCreated();
        $this->assertSame('-6.000', $this->stockOf('refresco'));
        $this->assertSame($this->user('administrador')->id, Order::find($response->json('id'))->stock_override_by);
    }

    public function test_cash_payment_requires_open_cash_and_computes_change(): void
    {
        $payload = ['items' => [$this->halfAndHalfItem()], 'payments' => [['method' => 'cash', 'amount' => 254, 'received_amount' => 300]]];
        $this->placeOrder($payload)->assertStatus(409)->assertJsonPath('code', 'cash_closed');
        $this->assertSame(0, Order::count(), 'Si no se pudo cobrar, el pedido no debe quedar a medias.');

        $this->openCash();
        $response = $this->placeOrder($payload)->assertCreated()->assertJsonPath('payment_status', 'paid')->assertJsonPath('paid_total', '254.00');
        $this->assertSame('46.00', $response->json('payments.0.change_amount'));
    }

    public function test_mixed_payment_and_overpayment(): void
    {
        $this->openCash();
        $id = $this->placeOrder(['items' => [$this->halfAndHalfItem()]])->json('id');

        $this->as('cajero')->postJson("/api/v2/orders/{$id}/payments", ['payments' => [['method' => 'transfer', 'amount' => 300]]])
            ->assertStatus(422)->assertJsonPath('code', 'overpayment');
        $this->as('cajero')->postJson("/api/v2/orders/{$id}/payments", ['payments' => [['method' => 'transfer', 'amount' => 154, 'reference' => 'ABC123'], ['method' => 'cash', 'amount' => 100]]])
            ->assertOk()->assertJsonPath('payment_status', 'paid');
    }

    public function test_pickup_flow_through_kitchen_and_cannot_hand_over_unpaid(): void
    {
        $this->openCash();
        $id = $this->placeOrder(['items' => [$this->halfAndHalfItem()]])->json('id');

        $this->as('cocina')->getJson('/api/v2/kitchen/orders')->assertOk()->assertJsonPath('data.0.id', $id)
            ->assertJsonMissingPath('data.0.items.0.line_total');
        $this->as('cocina')->postJson("/api/v2/orders/{$id}/status", ['status' => 'preparing'])->assertOk()->assertJsonPath('status', 'preparing');
        $this->as('cocina')->postJson("/api/v2/orders/{$id}/status", ['status' => 'ready'])->assertOk();
        $this->as('cocina')->postJson("/api/v2/orders/{$id}/status", ['status' => 'completed'])->assertForbidden();

        $this->as('cajero')->postJson("/api/v2/orders/{$id}/status", ['status' => 'completed'])
            ->assertStatus(409)->assertJsonPath('code', 'payment_pending')->assertJsonPath('message', 'Falta cobrar $254.00 antes de entregar el pedido.');
        $this->as('cajero')->postJson("/api/v2/orders/{$id}/status", ['status' => 'completed', 'payments' => [['method' => 'cash', 'amount' => 254]]])
            ->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('payment_status', 'paid');

        $this->as('cocina')->postJson("/api/v2/orders/{$id}/status", ['status' => 'preparing'])->assertStatus(409)->assertJsonPath('code', 'invalid_transition');
    }

    public function test_delivery_order_charges_zone_fee_and_driver_collects(): void
    {
        $this->openCash();
        $response = $this->placeOrder([
            'type' => 'delivery',
            'customer' => ['phone' => '55 1234 5678', 'name' => 'Ana'],
            'delivery' => ['address' => 'Calle 1 #2', 'zone_id' => $this->ids['zone'], 'collect_on_delivery' => true, 'cash_to_bring' => 500],
            'items' => [$this->halfAndHalfItem()],
        ])->assertCreated()->assertJsonPath('delivery_fee', '30.00')->assertJsonPath('total', '284.00')
            ->assertJsonPath('contact_phone', '5512345678');
        $id = $response->json('id');
        $this->assertDatabaseHas('customer_addresses', ['address' => 'Calle 1 #2', 'is_default' => 1]);

        $this->as('cocina')->postJson("/api/v2/orders/{$id}/status", ['status' => 'ready'])->assertOk();
        $this->as('repartidor')->getJson('/api/v2/delivery/orders')->assertOk()->assertJsonPath('data.0.amount_to_collect', '284.00');
        $this->as('repartidor')->postJson("/api/v2/orders/{$id}/status", ['status' => 'out_for_delivery'])->assertOk()
            ->assertJsonPath('delivery.driver_id', $this->user('repartidor')->id);
        $this->as('repartidor')->postJson("/api/v2/orders/{$id}/status", ['status' => 'completed', 'payments' => [['method' => 'cash', 'amount' => 284, 'received_amount' => 500]]])
            ->assertOk()->assertJsonPath('status', 'completed');
        // El repartidor no ve pagos ni referencias
        $this->as('repartidor')->getJson("/api/v2/orders/{$id}")->assertOk()->assertJsonMissingPath('payments');
    }

    public function test_delivery_requires_zone_when_zones_exist(): void
    {
        $this->placeOrder(['type' => 'delivery', 'contact_phone' => '5512345678', 'delivery' => ['address' => 'Calle 1'], 'items' => [$this->halfAndHalfItem()]])
            ->assertStatus(422)->assertJsonPath('code', 'zone_required')->assertJsonStructure(['errors' => ['delivery.zone_id']]);
    }

    public function test_cancel_before_kitchen_returns_stock_to_same_batches(): void
    {
        $this->user('administrador');
        $id = $this->placeOrder(['items' => [$this->halfAndHalfItem()]])->json('id');

        $this->as('cajero')->postJson("/api/v2/orders/{$id}/cancel", ['reason' => 'Cliente se arrepintió'])
            ->assertStatus(403)->assertJsonPath('code', 'approval_required');
        $this->as('cajero')->postJson("/api/v2/orders/{$id}/cancel", ['reason' => 'Cliente se arrepintió', 'approval' => ['username' => 'administrador', 'password' => 'Secreta123']])
            ->assertOk()->assertJsonPath('status', 'cancelled');

        $this->assertSame('4000.000', $this->stockOf('queso'));
        $this->assertSame('1000.000', (string) InventoryBatch::find($this->ids['queso_lote_pronto'])->remaining_quantity);
    }

    public function test_cancel_after_kitchen_started_keeps_stock_used(): void
    {
        $id = $this->placeOrder(['items' => [$this->halfAndHalfItem()]])->json('id');
        $this->as('cocina')->postJson("/api/v2/orders/{$id}/status", ['status' => 'preparing'])->assertOk();
        $this->as('administrador')->postJson("/api/v2/orders/{$id}/cancel", ['reason' => 'Se quemó'])->assertOk();

        $this->assertSame('3650.000', $this->stockOf('queso'));
    }

    public function test_points_are_earned_when_paid_and_reversed_on_cancel(): void
    {
        $this->openCash();
        $response = $this->placeOrder([
            'customer' => ['phone' => '5511112222', 'name' => 'Luis'],
            'items' => [$this->halfAndHalfItem()],
            'payments' => [['method' => 'cash', 'amount' => 254]],
        ])->assertCreated();
        $customerId = $response->json('customer_id');
        $this->assertSame('25.00', DB::table('customers')->where('id', $customerId)->value('points_balance')); // 254 / 10

        // Canjear 10 puntos = $10
        $second = $this->placeOrder(['customer_id' => $customerId, 'redeem_points' => 10, 'items' => [['size_id' => $this->ids['refresco_size']]]])
            ->assertCreated()->assertJsonPath('points_discount', '10.00')->assertJsonPath('total', '15.00');
        $this->assertSame('15.00', DB::table('customers')->where('id', $customerId)->value('points_balance'));

        $this->as('administrador')->postJson("/api/v2/orders/{$second->json('id')}/cancel", ['reason' => 'Error'])->assertOk();
        $this->assertSame('25.00', DB::table('customers')->where('id', $customerId)->value('points_balance'));
    }

    public function test_points_expire_after_configured_days_using_oldest_first(): void
    {
        $this->as('administrador')->putJson('/api/v2/settings', ['loyalty_points_expire_days' => 30])->assertOk()
            ->assertJsonPath('loyalty_points_expire_days', 30);
        $this->openCash();
        $first = $this->placeOrder([
            'customer' => ['phone' => '5533334444', 'name' => 'Marta'],
            'items' => [$this->halfAndHalfItem()],
            'payments' => [['method' => 'cash', 'amount' => 254]],
        ])->assertCreated(); // gana 25
        $customerId = $first->json('customer_id');

        // Canjea 10: se toman de los puntos que vencen primero.
        $this->placeOrder(['customer_id' => $customerId, 'redeem_points' => 10, 'items' => [['size_id' => $this->ids['refresco_size']]]])->assertCreated();

        $this->travel(20)->days();
        $this->placeOrder(['customer_id' => $customerId, 'items' => [$this->halfAndHalfItem()], 'payments' => [['method' => 'cash', 'amount' => 254]]])
            ->assertCreated(); // gana 25 más, vencen 20 días después
        $this->assertSame('40.00', DB::table('customers')->where('id', $customerId)->value('points_balance'));

        // A los 31 días vencen los 15 que quedaban del primer pedido; los 25 nuevos siguen.
        $this->travel(11)->days();
        $this->artisan('pizzeria:vencer-puntos')->assertSuccessful();
        $this->assertSame('25.00', DB::table('customers')->where('id', $customerId)->value('points_balance'));
        $this->assertDatabaseHas('loyalty_movements', ['customer_id' => $customerId, 'type' => 'expire', 'points' => '-15.00', 'balance_after' => '25.00']);

        // Volver a correrlo no vence de nuevo.
        $this->artisan('pizzeria:vencer-puntos')->assertSuccessful();
        $this->assertSame(1, DB::table('loyalty_movements')->where('customer_id', $customerId)->where('type', 'expire')->count());

        $this->travel(30)->days();
        $this->artisan('pizzeria:vencer-puntos')->assertSuccessful();
        $this->assertSame('0.00', DB::table('customers')->where('id', $customerId)->value('points_balance'));
    }

    public function test_discount_needs_permission_and_reason(): void
    {
        $this->placeOrder(['items' => [$this->halfAndHalfItem()], 'discount' => 20, 'discount_reason' => 'Cliente frecuente'])
            ->assertStatus(403)->assertJsonPath('code', 'approval_required');
        $this->placeOrder(['items' => [$this->halfAndHalfItem()], 'discount' => 20], 'administrador')
            ->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $this->placeOrder(['items' => [$this->halfAndHalfItem()], 'discount' => 20, 'discount_reason' => 'Cliente frecuente'], 'administrador')
            ->assertCreated()->assertJsonPath('total', '234.00');
    }

    public function test_courtesy_needs_admin(): void
    {
        $this->placeOrder(['items' => [$this->halfAndHalfItem()], 'courtesy' => true])->assertStatus(403);
        $this->placeOrder(['items' => [$this->halfAndHalfItem()], 'courtesy' => true], 'administrador')
            ->assertCreated()->assertJsonPath('payment_status', 'courtesy');
    }

    public function test_scheduled_order_waits_for_kitchen(): void
    {
        $later = now('America/Mexico_City')->addHours(3)->format('Y-m-d H:i');
        $id = $this->placeOrder(['scheduled_for' => $later, 'items' => [$this->halfAndHalfItem()]])->assertCreated()->json('id');

        $this->as('cocina')->getJson('/api/v2/kitchen/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->travel(155)->minutes(); // 3 h − 30 min de anticipación de cocina
        $this->artisan('pizzeria:avisar-programados')->assertSuccessful();
        $this->as('cocina')->getJson('/api/v2/kitchen/orders')->assertOk()->assertJsonPath('data.0.id', $id);

        $this->placeOrder(['scheduled_for' => now('America/Mexico_City')->subHour()->format('Y-m-d H:i'), 'items' => [$this->halfAndHalfItem()]])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_schedule');
    }

    public function test_kitchen_cannot_take_orders_and_errors_are_in_spanish(): void
    {
        $this->placeOrder(['items' => [$this->halfAndHalfItem()]], 'cocina')
            ->assertForbidden()->assertJsonPath('message', 'No tienes permiso para hacer esto. Pide ayuda a un administrador.');
        $this->placeOrder(['items' => []])->assertStatus(422)->assertJsonPath('errors.items.0', 'Agrega al menos un producto al pedido.');
        $this->as('cajero')->getJson('/api/v2/orders/999999')->assertNotFound()->assertJsonPath('code', 'not_found');
    }

    public function test_price_comes_from_server_not_from_app(): void
    {
        $item = $this->halfAndHalfItem() + ['price' => 1, 'unit_price' => 1, 'line_total' => 1];
        $this->placeOrder(['items' => [$item], 'total' => 1, 'subtotal' => 1])->assertCreated()->assertJsonPath('total', '254.00');
    }
}
