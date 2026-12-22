<?php

namespace App\Http\Middleware;

use App\Actions\ClientAccess;
use App\Models\ClientLogin;
use App\Models\Shop;
use App\Support\ApiShopContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The client portal at one agency's address (/client/{code}), as
 * AuthenticateShipper does a courier's: everything under it runs inside that
 * agency's ApiShopContext, whoever else is signed in on the same browser.
 * client.portal:guest is the sign-in page; without it, a client of this very
 * agency must be signed in.
 */
class AuthenticateClient
{
    /** The password a session was opened with, so changing it ends every other session. */
    public const PASSWORD_KEY = 'client_password';

    public function handle(Request $request, Closure $next, ?string $who = null): Response
    {
        $shop = Shop::where('client_portal_code', (string) $request->route('portal'))->first();
        abort_unless(ClientAccess::isOpen($shop), 404);

        return ApiShopContext::current()->run($shop->id, function () use ($request, $next, $shop, $who) {
            /** @var ClientLogin|null $login */
            $login = Auth::guard('client')->user();
            $good = $login !== null && $login->shop_id === $shop->id && $login->is_active && $login->customer !== null && hash_equals((string) $request->session()->get(self::PASSWORD_KEY), self::mark($login));

            // Turned off or its password changed: this session is over, and doesn't come back if the login does.
            if ($login?->shop_id === $shop->id && ! $good) {
                Auth::guard('client')->logout();
                $request->session()->forget(self::PASSWORD_KEY);
            }

            if ($who !== 'guest' && ! $good) {
                return redirect()->route('client.login', $request->route('portal'));
            }

            $request->attributes->set('agency', $shop);
            $request->attributes->set('clientLogin', $good ? $login : null);
            $request->route()->forgetParameter('portal');

            return $next($request);
        });
    }

    public static function mark(ClientLogin $login): string
    {
        return hash('sha256', $login->password);
    }
}
