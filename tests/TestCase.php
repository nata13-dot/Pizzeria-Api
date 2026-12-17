<?php

namespace Tests;

use App\Models\Combo;
use App\Models\Extra;
use App\Models\Flavor;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductSize;
use App\Models\Role;
use App\Models\SizeExtra;
use App\Models\User;
use App\Services\Inventory;
use App\Support\Dec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** @var array<string, User> */
    protected array $users = [];

    /** @var array<string, int> */
    protected array $ids = [];

    protected function user(string $role): User
    {
        return $this->users[$role] ??= User::query()->create([
            'branch_id' => 1,
            'role_id' => Role::query()->where('slug', $role)->value('id'),
            'name' => ucfirst($role).' Prueba',
            'username' => $role,
            'password' => 'Secreta123',
            'must_change_password' => false,
        ])->refresh();
    }

    protected function as(string $role): static
    {
        return $this->actingAs($this->user($role), 'sanctum');
    }

    /**
     * Catálogo de ejemplo:
     *  Pizza tradicional "Grande" $189 (1–2 sabores, mitad y mitad).
     *   Base: masa 1 pza, queso 250 g, caja 1 pza.
     *   Hawaiana: jamón 100 g, piña 80 g · Jamón: jamón 150 g · Queso: solo base.
     *   Orilla rellena $45: queso 100 g.
     *  Refresco 600 ml $25 (sin sabores): refresco 1 pza.
     *  Paquete "Dos grandes" $320: 2 × Pizza grande (cualquier sabor).
     */
    protected function catalog(): void
    {
        $ing = fn (string $name, string $unit, float $min = 0) => Ingredient::query()->create(['name' => $name, 'unit' => $unit, 'min_stock' => $min, 'category_id' => 1])->id;
        $this->ids += [
            'queso' => $ing('Queso', 'g', 1000), 'masa' => $ing('Masa grande', 'pza', 5), 'caja' => $ing('Caja grande', 'pza'),
            'jamon' => $ing('Jamón', 'g'), 'pina' => $ing('Piña', 'g'), 'refresco' => $ing('Refresco 600', 'pza'),
            'harina' => $ing('Harina', 'g'),
        ];

        $pizzas = ProductCategory::query()->create(['name' => 'Pizzas']);
        $drinks = ProductCategory::query()->create(['name' => 'Bebidas']);
        $pizza = Product::query()->create(['category_id' => $pizzas->id, 'name' => 'Pizza tradicional']);
        $grande = ProductSize::query()->create(['product_id' => $pizza->id, 'name' => 'Grande', 'price' => 189, 'min_flavors' => 1, 'max_flavors' => 2, 'allows_half_and_half' => true]);
        $hawaiana = Flavor::query()->create(['product_id' => $pizza->id, 'name' => 'Hawaiana']);
        $jamon = Flavor::query()->create(['product_id' => $pizza->id, 'name' => 'Jamón']);
        $quesoF = Flavor::query()->create(['product_id' => $pizza->id, 'name' => 'Queso', 'base_only' => true]);
        $refresco = Product::query()->create(['category_id' => $drinks->id, 'name' => 'Refresco']);
        $r600 = ProductSize::query()->create(['product_id' => $refresco->id, 'name' => '600 ml', 'price' => 25]);

        DB::table('size_recipe_items')->insert([
            ['size_id' => $grande->id, 'ingredient_id' => $this->ids['masa'], 'quantity' => 1],
            ['size_id' => $grande->id, 'ingredient_id' => $this->ids['queso'], 'quantity' => 250],
            ['size_id' => $grande->id, 'ingredient_id' => $this->ids['caja'], 'quantity' => 1],
            ['size_id' => $r600->id, 'ingredient_id' => $this->ids['refresco'], 'quantity' => 1],
        ]);
        DB::table('flavor_recipe_items')->insert([
            ['flavor_id' => $hawaiana->id, 'size_id' => $grande->id, 'ingredient_id' => $this->ids['jamon'], 'quantity' => 100],
            ['flavor_id' => $hawaiana->id, 'size_id' => $grande->id, 'ingredient_id' => $this->ids['pina'], 'quantity' => 80],
            ['flavor_id' => $jamon->id, 'size_id' => $grande->id, 'ingredient_id' => $this->ids['jamon'], 'quantity' => 150],
        ]);
        $orilla = Extra::query()->create(['name' => 'Orilla rellena', 'kind' => 'add']);
        $sinCebolla = Extra::query()->create(['name' => 'Sin cebolla', 'kind' => 'remove']);
        $sizeOrilla = SizeExtra::query()->create(['size_id' => $grande->id, 'extra_id' => $orilla->id, 'price' => 45]);
        $sizeSinCebolla = SizeExtra::query()->create(['size_id' => $grande->id, 'extra_id' => $sinCebolla->id, 'price' => 0]);
        DB::table('size_extra_recipe_items')->insert(['size_extra_id' => $sizeOrilla->id, 'ingredient_id' => $this->ids['queso'], 'quantity' => 100]);

        $combo = Combo::query()->create(['name' => 'Dos grandes', 'price' => 320]);
        $comboItem = $combo->items()->create(['size_id' => $grande->id, 'quantity' => 2]);

        DB::table('branch_settings')->where('branch_id', 1)->update(['half_and_half_price' => 20]);
        DB::table('delivery_zones')->insert(['branch_id' => 1, 'name' => 'Centro', 'fee' => 30]);

        $this->ids += [
            'pizza' => $pizza->id, 'grande' => $grande->id, 'hawaiana' => $hawaiana->id, 'jamon_flavor' => $jamon->id, 'queso_flavor' => $quesoF->id,
            'refresco_size' => $r600->id, 'orilla' => $sizeOrilla->id, 'sin_cebolla' => $sizeSinCebolla->id,
            'combo' => $combo->id, 'combo_item' => $comboItem->id, 'zone' => (int) DB::table('delivery_zones')->value('id'),
        ];
    }

    /** Existencia inicial: queso en dos lotes (el que caduca antes debe salir primero). */
    protected function stock(): void
    {
        DB::transaction(function (): void {
            $inv = app(Inventory::class);
            $admin = $this->user('administrador')->id;
            $add = fn (string $k, $qty, $cost, ?string $expires = null) => $inv->receive(1, $this->ids[$k], Dec::qty($qty), Dec::cost($cost), 'initial', 'initial', [], $expires, $admin);
            $this->ids['queso_lote_tarde'] = $add('queso', 3000, 0.10, now()->addDays(20)->toDateString())->id;
            $this->ids['queso_lote_pronto'] = $add('queso', 1000, 0.12, now()->addDays(2)->toDateString())->id;
            $add('masa', 20, 6);
            $add('caja', 50, 4);
            $add('jamon', 2000, 0.15);
            $add('pina', 1000, 0.05);
            $add('refresco', 24, 9);
            $add('harina', 10000, 0.02);
        });
    }

    protected function stockOf(string $ingredient): string
    {
        return (string) Dec::qty(DB::table('inventory_stock')->where('branch_id', 1)->where('ingredient_id', $this->ids[$ingredient])->value('quantity'));
    }

    protected function openCash(string $amount = '500'): int
    {
        return $this->as('cajero')->postJson('/api/v2/cash/open', ['opening_amount' => $amount])->assertCreated()->json('session.id');
    }

    /** Pizza mitad Hawaiana / mitad Jamón con orilla rellena = 189 + 20 + 45 = 254. */
    protected function halfAndHalfItem(): array
    {
        return ['size_id' => $this->ids['grande'], 'flavors' => [$this->ids['hawaiana'], $this->ids['jamon_flavor']], 'extras' => [$this->ids['orilla']]];
    }

    protected function placeOrder(array $payload, string $role = 'cajero', ?string $key = null): TestResponse
    {
        return $this->as($role)->postJson('/api/v2/orders', $payload + ['type' => 'pickup'], ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }
}
