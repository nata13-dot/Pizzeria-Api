<?php

namespace Tests\Feature;

use App\Models\InventoryBatch;
use App\Models\ProductionRecipe;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Caja, compras, producción e inventario. */
class OperationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->catalog();
        $this->stock();
    }

    public function test_cash_close_computes_expected_and_difference(): void
    {
        $sessionId = $this->openCash('500');
        $this->as('cajero')->postJson('/api/v2/cash/open', ['opening_amount' => 0])->assertStatus(409)->assertJsonPath('code', 'cash_already_open');

        $this->placeOrder(['items' => [$this->halfAndHalfItem()], 'payments' => [['method' => 'cash', 'amount' => 254, 'received_amount' => 300]]])->assertCreated();
        $this->placeOrder(['items' => [['size_id' => $this->ids['refresco_size']]], 'payments' => [['method' => 'transfer', 'amount' => 25]]])->assertCreated();
        $this->as('cajero')->postJson('/api/v2/cash/movements', ['direction' => 'out', 'category' => 'expense', 'amount' => 50, 'description' => 'Gas'])->assertCreated();
        $voided = $this->as('cajero')->postJson('/api/v2/cash/movements', ['direction' => 'out', 'category' => 'expense', 'amount' => 999, 'description' => 'Error de captura'])->json('id');
        $this->as('cajero')->deleteJson("/api/v2/cash/movements/{$voided}")->assertOk();

        $this->as('cajero')->getJson('/api/v2/cash/current')->assertOk()
            ->assertJsonPath('session.summary.expected_cash', '704.00') // 500 + 254 − 50
            ->assertJsonPath('session.summary.transfer_sales', '25.00');

        $this->as('cajero')->postJson("/api/v2/cash/{$sessionId}/close", ['counted_cash' => 700])->assertOk()
            ->assertJsonPath('session.status', 'closed')
            ->assertJsonPath('session.difference', '-4.00');

        $this->user('administrador');
        $this->assertDatabaseHas('notifications', ['user_id' => $this->user('administrador')->id, 'event' => 'cash_difference', 'title' => 'Faltan $4.00 en caja']);
        $this->assertDatabaseMissing('notifications', ['user_id' => $this->user('administrador')->id, 'event' => 'cash_closed']); // sin aviso repetido
        $this->as('cajero')->postJson("/api/v2/cash/{$sessionId}/close", ['counted_cash' => 700])->assertStatus(409);
    }

    public function test_purchase_by_presentation_creates_batch_and_takes_cash(): void
    {
        $this->openCash('1000');
        $presentation = $this->as('administrador')->postJson("/api/v2/ingredients/{$this->ids['queso']}/presentations", ['name' => 'Bolsa 5 kg', 'content_quantity' => 5000])->assertCreated()->json('id');

        $payload = ['purchased_on' => now('America/Mexico_City')->toDateString(), 'paid_with' => 'cash_register', 'items' => [
            ['ingredient_id' => $this->ids['queso'], 'presentation_id' => $presentation, 'presentation_quantity' => 2, 'unit_price' => 450, 'expires_on' => now()->addDays(15)->toDateString()],
        ]];
        $response = $this->as('administrador')->postJson('/api/v2/purchases', $payload, ['Idempotency-Key' => 'compra-1'])->assertCreated()->assertJsonPath('total', '900.00');
        $this->as('administrador')->postJson('/api/v2/purchases', $payload, ['Idempotency-Key' => 'compra-1'])->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame('14000.000', $this->stockOf('queso'));
        $this->assertSame('0.090000', (string) DB::table('ingredients')->where('id', $this->ids['queso'])->value('last_unit_cost'));
        $this->as('cajero')->getJson('/api/v2/cash/current')->assertJsonPath('session.summary.expected_cash', '100.00');

        // Cancelar mientras nadie la ha usado
        $this->as('administrador')->postJson("/api/v2/purchases/{$response->json('id')}/cancel", ['reason' => 'Se capturó dos veces'])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame('4000.000', $this->stockOf('queso'));
        $this->as('cajero')->getJson('/api/v2/cash/current')->assertJsonPath('session.summary.expected_cash', '1000.00');
    }

    public function test_purchase_cannot_be_cancelled_after_use(): void
    {
        $response = $this->as('administrador')->postJson('/api/v2/purchases', ['purchased_on' => now('America/Mexico_City')->toDateString(), 'paid_with' => 'owner', 'items' => [
            ['ingredient_id' => $this->ids['refresco'], 'quantity' => 12, 'total_cost' => 108, 'expires_on' => now()->addDay()->toDateString()],
        ]], ['Idempotency-Key' => 'compra-2'])->assertCreated();
        $this->placeOrder(['items' => [['size_id' => $this->ids['refresco_size']]]])->assertCreated(); // sale del lote que caduca antes

        $this->as('administrador')->postJson("/api/v2/purchases/{$response->json('id')}/cancel", ['reason' => 'x x x'])
            ->assertStatus(409)->assertJsonPath('code', 'purchase_used');
    }

    public function test_purchase_suggestions_list_what_is_missing(): void
    {
        DB::table('ingredients')->where('id', $this->ids['masa'])->update(['min_stock' => 30]);
        $this->as('administrador')->postJson("/api/v2/ingredients/{$this->ids['masa']}/presentations", ['name' => 'Charola 12', 'content_quantity' => 12])->assertCreated();

        $this->as('administrador')->getJson('/api/v2/purchases/suggestions')->assertOk()
            ->assertJsonPath('data.0.name', 'Masa grande')
            ->assertJsonPath('data.0.suggested_quantity', '40.000') // 30 × 2 − 20
            ->assertJsonPath('data.0.presentation.suggested_count', 4);
    }

    public function test_production_consumes_inputs_and_creates_output_batch_with_cost(): void
    {
        $recipe = $this->as('administrador')->postJson('/api/v2/production/recipes', [
            'name' => 'Masa grande (tanda)', 'output_ingredient_id' => $this->ids['masa'], 'yield_quantity' => 10, 'shelf_life_days' => 2,
            'items' => [['ingredient_id' => $this->ids['harina'], 'quantity' => 2500]],
        ])->assertCreated()->json('id');

        $this->as('cocina')->postJson('/api/v2/production/batches', ['production_recipe_id' => $recipe, 'batches' => 2], ['Idempotency-Key' => 'prod-1'])
            ->assertCreated()->assertJsonPath('output_quantity', '20.000')->assertJsonPath('unit_cost', '5.000000'); // 5000 g × 0.02 / 20
        $this->as('cocina')->postJson('/api/v2/production/batches', ['production_recipe_id' => $recipe, 'batches' => 2], ['Idempotency-Key' => 'prod-1'])->assertOk();

        $this->assertSame('5000.000', $this->stockOf('harina'));
        $this->assertSame('40.000', $this->stockOf('masa'));
        $this->as('cocina')->postJson('/api/v2/production/batches', ['production_recipe_id' => $recipe, 'batches' => 3], ['Idempotency-Key' => 'prod-2'])
            ->assertStatus(409)->assertJsonPath('message', 'No alcanza para producir: Harina (faltan 2.5 kg). Registra la compra o produce menos.');
        $this->assertTrue(ProductionRecipe::find($recipe)->output->is_produced);
    }

    public function test_waste_needs_note_and_count_adjusts_difference(): void
    {
        $this->as('administrador')->postJson('/api/v2/inventory/adjustments', ['ingredient_id' => $this->ids['queso'], 'type' => 'waste', 'quantity' => 100])
            ->assertStatus(422)->assertJsonPath('code', 'note_required');
        $this->as('administrador')->postJson('/api/v2/inventory/adjustments', ['ingredient_id' => $this->ids['queso'], 'type' => 'waste', 'quantity' => 100, 'note' => 'Se cayó'])
            ->assertOk()->assertJsonPath('stock', '3900.000');
        $this->as('administrador')->postJson('/api/v2/inventory/adjustments', ['ingredient_id' => $this->ids['queso'], 'type' => 'count', 'counted_quantity' => 3700])
            ->assertOk()->assertJsonPath('stock', '3700.000');
        $this->as('administrador')->postJson('/api/v2/inventory/adjustments', ['ingredient_id' => $this->ids['queso'], 'type' => 'count', 'counted_quantity' => 4200])
            ->assertOk()->assertJsonPath('stock', '4200.000');

        $batches = InventoryBatch::where('ingredient_id', $this->ids['queso'])->sum('remaining_quantity');
        $this->assertSame('4200.000', number_format((float) $batches, 3, '.', ''), 'La suma de lotes debe coincidir con la existencia.');
        $this->as('administrador')->getJson("/api/v2/inventory/movements?ingredient_id={$this->ids['queso']}")->assertOk()->assertJsonPath('data.0.type', 'count_correction');
    }

    public function test_overview_answers_what_is_missing(): void
    {
        DB::table('ingredients')->where('id', $this->ids['masa'])->update(['min_stock' => 30]);
        $this->as('cocina')->getJson('/api/v2/inventory?status=attention')->assertOk()
            ->assertJsonPath('data.0.name', 'Masa grande')->assertJsonPath('data.0.status', 'low')
            ->assertJsonPath('summary.low', 1);
    }

    public function test_stock_low_alert_is_sent_once(): void
    {
        $admin = $this->user('administrador');
        // Queso: mínimo 1000. Bajar a 950 con mermas.
        $this->as('administrador')->postJson('/api/v2/inventory/adjustments', ['ingredient_id' => $this->ids['queso'], 'type' => 'waste', 'quantity' => 3050, 'note' => 'Echado a perder'])->assertOk();
        $this->as('administrador')->postJson('/api/v2/inventory/adjustments', ['ingredient_id' => $this->ids['queso'], 'type' => 'waste', 'quantity' => 10, 'note' => 'Echado a perder'])->assertOk();

        $this->assertSame(1, DB::table('notifications')->where('user_id', $admin->id)->where('event', 'stock_low')->count());
        $this->assertDatabaseHas('stock_alerts', ['ingredient_id' => $this->ids['queso'], 'type' => 'low', 'resolved_at' => null]);

        $this->as('administrador')->postJson('/api/v2/inventory/adjustments', ['ingredient_id' => $this->ids['queso'], 'type' => 'initial', 'quantity' => 5000, 'unit_cost' => 0.1])->assertOk();
        $this->assertDatabaseMissing('stock_alerts', ['ingredient_id' => $this->ids['queso'], 'resolved_at' => null]);
    }

    public function test_expiry_check_warns_about_batches(): void
    {
        $this->user('administrador');
        $this->artisan('pizzeria:revisar-inventario')->assertSuccessful();
        $this->assertDatabaseHas('notifications', ['event' => 'stock_expiring', 'title' => 'Revisa caducidades']);
        $this->artisan('pizzeria:revisar-inventario')->assertSuccessful();
        $this->assertSame(1, DB::table('notifications')->where('event', 'stock_expiring')->count(), 'No debe repetir el mismo aviso.');
    }
}
