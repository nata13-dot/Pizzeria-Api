<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CashController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PosController;
use App\Http\Controllers\Api\ProductionController;
use App\Http\Controllers\Api\PurchaseController;
use App\Http\Controllers\Api\RecipeController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

// Prefijo: /api/v2 (ver bootstrap/app.php)

Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    // Mi cuenta
    Route::get('me', [AuthController::class, 'me']);
    Route::put('me/password', [AuthController::class, 'changePassword']);
    Route::put('me/preferences', [AuthController::class, 'updatePreferences']);
    Route::post('auth/logout', [AuthController::class, 'logout']);

    // Dispositivos y avisos
    Route::get('devices', [DeviceController::class, 'index']);
    Route::post('devices', [DeviceController::class, 'store']);
    Route::put('devices/{device}', [DeviceController::class, 'update']);
    Route::delete('devices/{device}', [DeviceController::class, 'destroy']);
    Route::post('devices/{device}/test', [DeviceController::class, 'test'])->middleware('throttle:6,1');
    Route::get('notifications', [DeviceController::class, 'notifications']);
    Route::post('notifications/read', [DeviceController::class, 'markRead']);

    // Punto de venta
    Route::middleware('permission:pos.sell')->group(function (): void {
        Route::get('pos/catalog', [PosController::class, 'catalog']);
        Route::get('pos/customers', [PosController::class, 'customers']);
        Route::post('orders', [OrderController::class, 'store']);
        Route::post('orders/{order}/payments', [OrderController::class, 'pay']);
    });

    // Pedidos
    Route::get('orders', [OrderController::class, 'index'])->middleware('permission:orders.view,pos.sell');
    Route::get('orders/{order}', [OrderController::class, 'show'])->middleware('permission:orders.view,pos.sell,kitchen.use,delivery.use');
    Route::get('orders/{order}/receipt', [OrderController::class, 'receipt'])->middleware('permission:orders.view,pos.sell,kitchen.use,delivery.use');
    Route::get('business/logo', [SettingsController::class, 'logo'])->middleware('permission:orders.view,pos.sell,kitchen.use,delivery.use');
    Route::post('orders/{order}/status', [OrderController::class, 'status'])->middleware('permission:pos.sell,kitchen.use,delivery.use');
    Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->middleware('permission:pos.sell,orders.cancel');
    Route::put('orders/{order}/driver', [OrderController::class, 'assignDriver'])->middleware('permission:delivery.assign');
    Route::get('kitchen/orders', [OrderController::class, 'kitchen'])->middleware('permission:kitchen.use');
    Route::get('delivery/orders', [OrderController::class, 'delivery'])->middleware('permission:delivery.use,delivery.assign');

    // Caja
    Route::middleware('permission:cash.operate')->group(function (): void {
        Route::get('cash/current', [CashController::class, 'current']);
        Route::post('cash/open', [CashController::class, 'open']);
        Route::post('cash/{session}/close', [CashController::class, 'close']);
        Route::post('cash/movements', [CashController::class, 'storeMovement']);
        Route::delete('cash/movements/{movement}', [CashController::class, 'voidMovement']);
    });
    Route::get('cash/sessions', [CashController::class, 'history'])->middleware('permission:cash.history');
    Route::get('cash/sessions/{session}', [CashController::class, 'show'])->middleware('permission:cash.history,cash.operate');

    // Clientes
    Route::middleware('permission:customers.manage')->group(function (): void {
        Route::get('customers', [CustomerController::class, 'index']);
        Route::post('customers', [CustomerController::class, 'store']);
        Route::get('customers/{customer}', [CustomerController::class, 'show']);
        Route::put('customers/{customer}', [CustomerController::class, 'update']);
        Route::post('customers/{customer}/addresses', [CustomerController::class, 'storeAddress']);
        Route::put('customers/{customer}/addresses/{address}', [CustomerController::class, 'updateAddress']);
        Route::get('customers/{customer}/loyalty', [CustomerController::class, 'loyalty']);
    });
    Route::post('customers/{customer}/loyalty', [CustomerController::class, 'adjustPoints'])->middleware('permission:loyalty.adjust');

    // Catálogo
    Route::middleware('permission:catalog.manage')->group(function (): void {
        Route::get('product-categories', [CatalogController::class, 'categories']);
        Route::post('product-categories', [CatalogController::class, 'storeCategory']);
        Route::put('product-categories/{category}', [CatalogController::class, 'updateCategory']);
        Route::get('products', [CatalogController::class, 'products']);
        Route::post('products', [CatalogController::class, 'storeProduct']);
        Route::get('products/{product}', [CatalogController::class, 'product']);
        Route::put('products/{product}', [CatalogController::class, 'updateProduct']);
        Route::post('products/{product}/image', [CatalogController::class, 'uploadProductImage']);
        Route::delete('products/{product}/image', [CatalogController::class, 'removeProductImage']);
        Route::post('products/{product}/sizes', [CatalogController::class, 'storeSize']);
        Route::put('sizes/{size}', [CatalogController::class, 'updateSize']);
        Route::put('sizes/{size}/extras', [CatalogController::class, 'syncSizeExtras']);
        Route::post('products/{product}/flavors', [CatalogController::class, 'storeFlavor']);
        Route::put('flavors/{flavor}', [CatalogController::class, 'updateFlavor']);
        Route::post('flavors/{flavor}/image', [CatalogController::class, 'uploadFlavorImage']);
        Route::delete('flavors/{flavor}/image', [CatalogController::class, 'removeFlavorImage']);
        Route::get('extras', [CatalogController::class, 'extras']);
        Route::post('extras', [CatalogController::class, 'storeExtra']);
        Route::put('extras/{extra}', [CatalogController::class, 'updateExtra']);
        Route::get('combos', [CatalogController::class, 'combos']);
        Route::post('combos', [CatalogController::class, 'storeCombo']);
        Route::put('combos/{combo}', [CatalogController::class, 'updateCombo']);
        Route::post('combos/{combo}/image', [CatalogController::class, 'uploadComboImage']);
        Route::delete('combos/{combo}/image', [CatalogController::class, 'removeComboImage']);
    });

    // Recetas
    Route::middleware('permission:recipes.manage')->group(function (): void {
        Route::get('recipes', [RecipeController::class, 'status']);
        Route::get('recipes/products/{product}', [RecipeController::class, 'show']);
        Route::put('recipes/sizes/{size}/base', [RecipeController::class, 'updateBase']);
        Route::put('recipes/flavors/{flavor}/sizes/{size}', [RecipeController::class, 'updateFlavor']);
        Route::put('recipes/size-extras/{sizeExtra}', [RecipeController::class, 'updateExtra']);
        Route::post('recipes/products/{product}/copy', [RecipeController::class, 'copy']);
    });

    // Inventario
    Route::middleware('permission:inventory.view')->group(function (): void {
        Route::get('inventory', [InventoryController::class, 'overview']);
        Route::get('inventory/movements', [InventoryController::class, 'movements']);
        Route::get('inventory/ingredients/{ingredient}/batches', [InventoryController::class, 'batches']);
    });
    Route::post('inventory/adjustments', [InventoryController::class, 'adjust'])->middleware('permission:inventory.adjust');
    Route::get('ingredients', [InventoryController::class, 'ingredients'])->middleware('permission:inventory.view,recipes.manage,purchases.manage,production.manage');
    Route::get('ingredient-categories', [InventoryController::class, 'categories'])->middleware('permission:inventory.view,recipes.manage,purchases.manage');
    Route::middleware('permission:ingredients.manage')->group(function (): void {
        Route::post('ingredients', [InventoryController::class, 'storeIngredient']);
        Route::put('ingredients/{ingredient}', [InventoryController::class, 'updateIngredient']);
        Route::post('ingredients/{ingredient}/presentations', [InventoryController::class, 'storePresentation']);
        Route::put('presentations/{presentation}', [InventoryController::class, 'updatePresentation']);
        Route::post('ingredient-categories', [InventoryController::class, 'storeCategory']);
        Route::put('ingredient-categories/{category}', [InventoryController::class, 'updateCategory']);
    });

    // Compras y proveedores
    Route::middleware('permission:purchases.manage')->group(function (): void {
        Route::get('purchases', [PurchaseController::class, 'index']);
        Route::get('purchases/suggestions', [PurchaseController::class, 'suggestions']);
        Route::post('purchases', [PurchaseController::class, 'store']);
        Route::get('purchases/{purchase}', [PurchaseController::class, 'show']);
        Route::post('purchases/{purchase}/cancel', [PurchaseController::class, 'cancel']);
        Route::get('suppliers', [InventoryController::class, 'suppliers']);
        Route::post('suppliers', [InventoryController::class, 'storeSupplier']);
        Route::put('suppliers/{supplier}', [InventoryController::class, 'updateSupplier']);
    });

    // Producción
    Route::middleware('permission:production.manage')->group(function (): void {
        Route::get('production/recipes', [ProductionController::class, 'recipes']);
        Route::post('production/recipes', [ProductionController::class, 'storeRecipe']);
        Route::put('production/recipes/{recipe}', [ProductionController::class, 'updateRecipe']);
        Route::post('production/batches', [ProductionController::class, 'produce']);
        Route::get('production/batches', [ProductionController::class, 'history']);
    });

    // Reportes
    Route::middleware('permission:reports.view')->group(function (): void {
        Route::get('dashboard', [ReportController::class, 'dashboard']);
        Route::get('reports/sales', [ReportController::class, 'sales']);
        Route::get('audit', [ReportController::class, 'audit']);
    });

    // Usuarios y puestos
    Route::middleware('permission:users.manage')->group(function (): void {
        Route::get('users', [UserController::class, 'index']);
        Route::post('users', [UserController::class, 'store']);
        Route::put('users/{user}', [UserController::class, 'update']);
        Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword']);
        Route::get('roles', [UserController::class, 'roles']);
        Route::post('roles', [UserController::class, 'storeRole']);
        Route::put('roles/{role}', [UserController::class, 'updateRole']);
    });

    // Configuración
    Route::get('delivery-zones', [SettingsController::class, 'zones'])->middleware('permission:settings.manage,customers.manage,pos.sell');
    Route::middleware('permission:settings.manage')->group(function (): void {
        Route::get('settings', [SettingsController::class, 'show']);
        Route::put('settings', [SettingsController::class, 'update']);
        Route::post('settings/profile', [SettingsController::class, 'updateProfile']);
        Route::post('delivery-zones', [SettingsController::class, 'storeZone']);
        Route::put('delivery-zones/{zone}', [SettingsController::class, 'updateZone']);
    });
});
