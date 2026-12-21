<?php

namespace App\Http\Middleware;

use App\Actions\ShipperAccess;
use App\Enums\CourierTool;
use App\Models\CourierSetting;
use App\Models\ShipperLogin;
use App\Models\Shop;
use App\Support\ApiShopContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The shipper portal at one courier's address (/ship/{code}). Everything
 * under it runs inside that courier's ApiShopContext, whoever else is signed
 * in on the same browser. shipper.portal:guest is the sign-in page; without
 * it, a shipper of this very courier must be signed in.
 */
class AuthenticateShipper
{
    /** The password a session was opened with, so changing it ends every other session. */
    public const PASSWORD_KEY = 'shipper_password';

    public function handle(Request $request, Closure $next, ?string $who = null): Response
    {
        $shop = Shop::find(CourierSetting::withoutGlobalScopes()->where('portal_code', (string) $request->route('portal'))->value('shop_id'));
        abort_unless(ShipperAccess::isOpen($shop, CourierTool::ShipperPortal), 404);

        // Inside the courier first: the login is looked up in its shop, whichever shop's staff may be signed in on this browser.
        return ApiShopContext::current()->run($shop->id, function () use ($request, $next, $shop, $who) {
            /** @var ShipperLogin|null $login */
            $login = Auth::guard('shipper')->user();
            $good = $login !== null && $login->shop_id === $shop->id && $login->is_active && $login->customer !== null && hash_equals((string) $request->session()->get(self::PASSWORD_KEY), self::mark($login));

            // Turned off or its password changed: this session is over, and doesn't come back if the login does.
            if ($login?->shop_id === $shop->id && ! $good) {
                Auth::guard('shipper')->logout();
                $request->session()->forget(self::PASSWORD_KEY);
            }

            if ($who !== 'guest' && ! $good) {
                return redirect()->route('shipper.login', $request->route('portal'));
            }

            $request->attributes->set('courier', $shop);
            $request->attributes->set('shipperLogin', $good ? $login : null);
            $request->route()->forgetParameter('portal');

            return $next($request);
        });
    }

    public static function mark(ShipperLogin $login): string
    {
        return hash('sha256', $login->password);
    }
}
