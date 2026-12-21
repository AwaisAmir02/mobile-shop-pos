<?php

use App\Http\Controllers\Shipper\ShipperApiController;
use App\Http\Controllers\Store\StoreApiController;
use Illuminate\Support\Facades\Route;

/*
 * The online store API, docs/channel-api-v1.md. Stateless, so no session or branch
 * switcher reaches it. Every route must name store.token, which scopes the request
 * to one shop; a test fails if a route here doesn't.
 */
Route::prefix('channel/v1')->middleware('throttle:store-api')->group(function () {
    Route::get('me', [StoreApiController::class, 'me'])->middleware('store.token')->name('store-api.me');
    Route::get('products', [StoreApiController::class, 'products'])->middleware('store.token:catalog:read')->name('store-api.products');
    Route::get('products/{id}', [StoreApiController::class, 'product'])->middleware('store.token:catalog:read')->name('store-api.product');
    Route::get('inventory', [StoreApiController::class, 'inventory'])->middleware('store.token:inventory:read')->name('store-api.inventory');
    Route::get('menu', [StoreApiController::class, 'menu'])->middleware('store.token:menu:read')->name('store-api.menu');
    Route::get('orders/{externalOrderId}', [StoreApiController::class, 'order'])->middleware('store.token:orders:read')->name('store-api.order');
});

/*
 * A courier's booking API for its own shippers, docs/courier-api-v1.md. The same rule:
 * every route is behind courier.token, which scopes it to one shipper of one courier.
 */
Route::prefix('courier/v1')->middleware(['throttle:courier-api', 'courier.token'])->name('courier-api.')->controller(ShipperApiController::class)->group(function () {
    Route::get('me', 'me')->name('me');
    Route::get('cities', 'cities')->name('cities');
    Route::post('quote', 'quote')->name('quote');
    Route::get('parcels', 'index')->name('parcels');
    Route::post('parcels', 'store')->name('store');
    Route::get('parcels/{tracking}', 'show')->name('parcel');
    Route::get('parcels/{tracking}/label', 'label')->name('label');
    Route::post('parcels/{tracking}/cancel', 'cancel')->name('cancel');
});
