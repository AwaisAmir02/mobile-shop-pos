<?php

use App\Http\Controllers\Store\PublicFeedController;
use App\Http\Controllers\WebsiteOrderController;
use Illuminate\Support\Facades\Route;

/*
 * The shop's own website without a backend (docs/channel-api-v1.md, "Your own
 * website"): the public read-only feed and the hosted order page. Stateless
 * (no session or CSRF cookie), so any website can call the feed and frame the
 * page. The feed key is public and opens nothing else.
 */
Route::get('feed/v1/{key}/menu.json', [PublicFeedController::class, 'menu'])->where('key', 'pub_[A-Za-z0-9]{20,40}')->middleware('throttle:website-feed')->name('website-feed.menu');
Route::get('feed/v1/{key}/catalog.json', [PublicFeedController::class, 'catalog'])->where('key', 'pub_[A-Za-z0-9]{20,40}')->middleware('throttle:website-feed')->name('website-feed.catalog');

Route::get('w/{key}', [WebsiteOrderController::class, 'show'])->where('key', 'pub_[A-Za-z0-9]{20,40}')->middleware('throttle:60,1')->name('website-order.show');
Route::post('w/{key}/order', [WebsiteOrderController::class, 'order'])->where('key', 'pub_[A-Za-z0-9]{20,40}')->middleware('throttle:website-order')->name('website-order.order');
