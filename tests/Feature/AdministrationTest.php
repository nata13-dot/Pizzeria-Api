<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Acceso, usuarios, catálogo, recetas, reportes y esquema. */
class AdministrationTest extends TestCase
{
    public function test_login_returns_token_permissions_and_home_screen(): void
    {
        $this->user('cocina');
        $this->postJson('/api/v2/auth/login', ['username' => 'cocina', 'password' => 'mala'])
            ->assertStatus(401)->assertJsonPath('message', 'El usuario o la contraseña no son correctos.');

        $response = $this->postJson('/api/v2/auth/login', ['username' => 'COCINA', 'password' => 'Secreta123', 'device_name' => 'Tablet'])
            ->assertOk()->assertJsonPath('user.role.home_module', 'kitchen')->assertJsonStructure(['token', 'expires_at', 'permissions']);
        $this->assertContains('kitchen.use', $response->json('permissions'));
        $this->assertNotContains('pos.sell', $response->json('permissions'));

        $this->withToken($response->json('token'))->getJson('/api/v2/me')->assertOk()->assertJsonPath('user.username', 'cocina');
    }

    public function test_flavor_photo_shows_in_pos_and_can_be_removed(): void
    {
        $this->catalog();
        Storage::fake('public');
        // PNG real de 1×1 (la regla "image" revisa el contenido, no solo el nombre).
        $png = UploadedFile::fake()->createWithContent('hawaiana.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));

        $url = $this->as('administrador')->post("/api/v2/flavors/{$this->ids['hawaiana']}/image", ['image' => $png], ['Accept' => 'application/json'])
            ->assertOk()->json('image_url');
        $path = DB::table('flavors')->where('id', $this->ids['hawaiana'])->value('image_path');
        Storage::disk('public')->assertExists($path);

        $flavors = collect($this->as('administrador')->getJson('/api/v2/pos/catalog')->assertOk()->json('categories'))
            ->flatMap(fn ($c) => $c['products'])->flatMap(fn ($p) => $p['flavors']);
        $this->assertSame($url, $flavors->firstWhere('id', $this->ids['hawaiana'])['image_url']);

        $this->as('administrador')->deleteJson("/api/v2/flavors/{$this->ids['hawaiana']}/image")->assertOk()->assertJsonPath('image_url', null);
        Storage::disk('public')->assertMissing($path);

        $this->as('cajero')->post("/api/v2/flavors/{$this->ids['hawaiana']}/image", ['image' => $png], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_business_logo_is_available_for_printing_tickets(): void
    {
        Storage::fake('public');
        $this->as('cajero')->getJson('/api/v2/business/logo')->assertOk()->assertJsonPath('data_url', null);

        $png = UploadedFile::fake()->createWithContent('logo.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        $this->as('administrador')->post('/api/v2/settings/profile', ['logo' => $png], ['Accept' => 'application/json'])->assertOk();

        $data = $this->as('cajero')->getJson('/api/v2/business/logo')->assertOk()->json('data_url');
        $this->assertStringStartsWith('data:image/png;base64,', $data);
    }

    public function test_login_is_rate_limited(): void
    {
        $this->user('cajero');
        foreach (range(1, 5) as $_) {
            $this->postJson('/api/v2/auth/login', ['username' => 'cajero', 'password' => 'mala'])->assertStatus(401);
        }
        $this->postJson('/api/v2/auth/login', ['username' => 'cajero', 'password' => 'Secreta123'])
            ->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');
    }

    public function test_new_user_gets_temporary_password_and_must_change_it(): void
    {
        $roleId = DB::table('roles')->where('slug', 'cajero')->value('id');
        $created = $this->as('administrador')->postJson('/api/v2/users', ['name' => 'Rosa', 'username' => 'rosa', 'role_id' => $roleId])
            ->assertCreated()->assertJsonPath('user.must_change_password', true);
        $temporary = $created->json('temporary_password');

        $token = $this->postJson('/api/v2/auth/login', ['username' => 'rosa', 'password' => $temporary])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v2/pos/catalog')->assertStatus(403)->assertJsonPath('code', 'password_change_required');
        $this->withToken($token)->putJson('/api/v2/me/password', ['current_password' => $temporary, 'password' => 'corta', 'password_confirmation' => 'corta'])->assertStatus(422);
        $this->withToken($token)->putJson('/api/v2/me/password', ['current_password' => $temporary, 'password' => 'NuevaClave9', 'password_confirmation' => 'NuevaClave9'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v2/pos/catalog')->assertOk();
    }

    public function test_deactivated_user_is_logged_out(): void
    {
        $token = $this->user('cajero')->createToken('x')->plainTextToken;
        $this->as('administrador')->putJson("/api/v2/users/{$this->user('cajero')->id}", ['active' => false])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v2/me')->assertStatus(401);
    }

    public function test_admin_cannot_lock_everyone_out(): void
    {
        $admin = DB::table('roles')->where('slug', 'administrador')->value('id');
        $this->as('administrador')->putJson("/api/v2/roles/{$admin}", ['permissions' => ['pos.sell']])
            ->assertStatus(422)->assertJsonPath('code', 'admin_lockout');
        $this->as('administrador')->putJson("/api/v2/users/{$this->user('administrador')->id}", ['active' => false])
            ->assertStatus(422)->assertJsonPath('code', 'self_change');
    }

    public function test_role_permissions_and_notification_events_can_change(): void
    {
        $cocina = DB::table('roles')->where('slug', 'cocina')->value('id');
        $this->as('administrador')->putJson("/api/v2/roles/{$cocina}", ['permissions' => ['kitchen.use', 'inventory.view', 'inventory.adjust'], 'notification_events' => ['order_to_kitchen', 'stock_low']])->assertOk();
        $this->as('administrador')->getJson('/api/v2/roles')->assertOk()->assertJsonFragment(['notification_events' => ['order_to_kitchen', 'stock_low']]);
        $this->user('cocina')->forgetPermissions();
        $this->assertTrue(User::find($this->user('cocina')->id)->hasPermission('inventory.adjust'));
    }

    public function test_product_wizard_creates_sizes_and_flavors_and_validates(): void
    {
        $category = $this->as('administrador')->postJson('/api/v2/product-categories', ['name' => 'Pizzas'])->assertCreated()->json('id');
        $payload = [
            'category_id' => $category, 'name' => 'Pizza especial',
            'sizes' => [
                ['name' => 'Mediana', 'price' => 159, 'min_flavors' => 1, 'max_flavors' => 2, 'allows_half_and_half' => true],
                ['name' => 'Grande', 'price' => 199, 'min_flavors' => 1, 'max_flavors' => 2, 'allows_half_and_half' => true],
            ],
            'flavors' => [['name' => 'Mexicana'], ['name' => 'Pepperoni']],
        ];
        $id = $this->as('administrador')->postJson('/api/v2/products', $payload)->assertCreated()->assertJsonCount(2, 'sizes')->assertJsonCount(2, 'flavors')->json('id');
        $this->as('administrador')->postJson('/api/v2/products', $payload)->assertStatus(422)->assertJsonPath('errors.name.0', 'Ya existe un producto con ese nombre.');
        $this->as('administrador')->postJson('/api/v2/products', ['name' => 'Otra', 'sizes' => [['name' => 'Chica', 'price' => 99, 'max_flavors' => 1, 'allows_half_and_half' => true]]] + $payload)
            ->assertStatus(422)->assertJsonPath('code', 'invalid_flavors');

        $size = $this->as('administrador')->getJson("/api/v2/products/{$id}")->json('sizes.1.id');
        $this->as('administrador')->putJson("/api/v2/sizes/{$size}", ['price' => 209])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'size.price_changed', 'entity_id' => $size]);
    }

    public function test_recipe_status_shows_what_is_missing_and_copy_scales(): void
    {
        $this->catalog();
        $mediana = DB::table('product_sizes')->insertGetId(['product_id' => $this->ids['pizza'], 'name' => 'Mediana', 'price' => 149, 'min_flavors' => 1, 'max_flavors' => 2]);

        $status = $this->as('administrador')->getJson('/api/v2/recipes')->assertOk()->json('data.0');
        $this->assertFalse($status['complete']);
        $this->assertSame(['Hawaiana Mediana: faltan sus ingredientes', 'Jamón Mediana: faltan sus ingredientes', 'Queso Mediana: falta la base del tamaño'], array_column($status['missing'], 'text'));

        $this->as('administrador')->postJson("/api/v2/recipes/products/{$this->ids['pizza']}/copy", ['from_size_id' => $this->ids['grande'], 'to_size_ids' => [$mediana], 'factor' => 0.8])->assertOk();
        $this->assertSame('200.000', (string) DB::table('size_recipe_items')->where('size_id', $mediana)->where('ingredient_id', $this->ids['queso'])->value('quantity'));
        $this->assertSame('120.000', (string) DB::table('flavor_recipe_items')->where('size_id', $mediana)->where('flavor_id', $this->ids['jamon_flavor'])->value('quantity'));
        $this->as('administrador')->getJson('/api/v2/recipes')->assertJsonPath('data.0.complete', true);

        $repeated = $this->as('administrador')->putJson("/api/v2/recipes/flavors/{$this->ids['hawaiana']}/sizes/{$mediana}", ['items' => [
            ['ingredient_id' => $this->ids['jamon'], 'quantity' => 80], ['ingredient_id' => $this->ids['jamon'], 'quantity' => 10],
        ]])->assertStatus(422);
        $this->assertSame('Ese insumo está repetido en la receta.', $repeated->json('errors')['items.1.ingredient_id'][0]);
    }

    public function test_pos_catalog_hides_inactive_and_marks_combo_availability(): void
    {
        $this->catalog();
        DB::table('flavors')->where('id', $this->ids['hawaiana'])->update(['active' => false]);
        // Categorías en orden alfabético: 0 = Bebidas, 1 = Pizzas.
        $response = $this->as('cajero')->getJson('/api/v2/pos/catalog')->assertOk()
            ->assertJsonPath('settings.half_and_half_price', '20.00')
            ->assertJsonPath('combos.0.available_today', true);
        $this->assertSame(['Jamón', 'Queso'], array_column($response->json('categories.1.products.0.flavors'), 'name'));
        $this->assertSame('Orilla rellena', $response->json('categories.1.products.0.sizes.0.extras.0.name'));
    }

    public function test_sales_report_and_dashboard(): void
    {
        $this->catalog();
        $this->stock();
        $this->openCash();
        $this->placeOrder(['items' => [$this->halfAndHalfItem()], 'payments' => [['method' => 'cash', 'amount' => 254]]])->assertCreated();
        $cancelled = $this->placeOrder(['items' => [['size_id' => $this->ids['refresco_size']]]])->json('id');
        $this->as('administrador')->postJson("/api/v2/orders/{$cancelled}/cancel", ['reason' => 'Error'])->assertOk();

        $report = $this->as('administrador')->getJson('/api/v2/reports/sales')->assertOk()
            ->assertJsonPath('orders', 1)->assertJsonPath('sales', '254.00')
            ->assertJsonPath('cancelled.count', 1)->assertJsonPath('top_products.0.name', 'Pizza tradicional grande');
        // Costo: masa 6 + caja 4 + queso 350 × 0.12 + jamón 125 × 0.15 + piña 40 × 0.05 = 72.75
        $this->assertSame('72.75', $report->json('estimated_cost'));

        $this->as('administrador')->getJson('/api/v2/dashboard')->assertOk()->assertJsonPath('sales', '254.00')->assertJsonPath('cash.open', true);
        $this->as('cajero')->getJson('/api/v2/reports/sales')->assertForbidden();
    }

    public function test_initial_migration_skips_when_schema_was_loaded_by_hand(): void
    {
        $this->assertTrue(Schema::hasTable('orders'));
        DB::table('migrations')->where('migration', 'like', '%v2_esquema_inicial')->delete();
        Artisan::call('migrate', ['--force' => true]);
        $this->assertSame(4, DB::table('roles')->count(), 'No debe volver a insertar los datos iniciales.');
    }

    public function test_create_admin_command(): void
    {
        putenv('PIZZERIA_ADMIN_PASSWORD=Clave12345x');
        $this->artisan('pizzeria:crear-admin', ['--name' => 'Dueño', '--username' => 'dueno'])->assertSuccessful();
        putenv('PIZZERIA_ADMIN_PASSWORD=corta');
        $this->artisan('pizzeria:crear-admin', ['--name' => 'Otro', '--username' => 'otro'])->assertFailed();
        putenv('PIZZERIA_ADMIN_PASSWORD');
        $this->postJson('/api/v2/auth/login', ['username' => 'dueno', 'password' => 'Clave12345x'])->assertOk()->assertJsonPath('user.role.slug', 'administrador');
    }
}
