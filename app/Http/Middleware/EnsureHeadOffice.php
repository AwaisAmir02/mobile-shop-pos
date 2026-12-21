<?php

namespace App\Http\Middleware;

use App\Support\CourierNetwork;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Screens about shippers' money in a courier network (courier.office): for
 * the owner and staff given every branch, so anyone kept to one gets 403. The
 * actions behind them check it again. Every other shop passes straight through.
 */
class EnsureHeadOffice
{
    public function handle(Request $request, Closure $next): Response
    {
        $shopId = $request->user()?->shop_id;

        abort_unless($shopId === null || CourierNetwork::atHeadOffice($shopId), 403);

        return $next($request);
    }
}
