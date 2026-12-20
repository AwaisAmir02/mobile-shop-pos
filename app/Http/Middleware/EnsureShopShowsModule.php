<?php

namespace App\Http\Middleware;

use App\Enums\TypeModule;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The screens of a module some kinds of business don't have or haven't
 * switched on (shop.module:stock): refused like any screen hidden in
 * Settings › Modules. For Sales and Products, whose permission also opens
 * other screens, so User::hasAccessTo() can't answer it
 * (TypeModule::screens()). Goes after shop.access.
 */
class EnsureShopShowsModule
{
    public function handle(Request $request, Closure $next, string $module): Response
    {
        abort_unless((bool) $request->user()?->shop?->showsModule(TypeModule::from($module)), 403);

        return $next($request);
    }
}
