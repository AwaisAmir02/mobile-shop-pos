<?php

namespace App\Http\Middleware;

use App\Actions\ShipperAccess;
use App\Http\Controllers\Store\StoreApiController;
use App\Support\ApiShopContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The courier booking API (docs/courier-api-v1.md): the key picks one shipper of one courier, and the request runs inside that courier. */
class AuthenticateShipperToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = ShipperAccess::byToken((string) $request->bearerToken());

        if ($token === null) {
            return StoreApiController::error('unauthenticated', 'The API key is missing, wrong or turned off.', 401);
        }

        // Not a write on every request just to note the time.
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set('shipper', $token->customer);

        return ApiShopContext::current()->run($token->shop_id, fn () => $next($request));
    }
}
