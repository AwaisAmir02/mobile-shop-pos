<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out anyone whose business HisabOKitab has made inactive or closed
 * (App\Enums\ShopStatus), on any page: a session or remember-me cookie from
 * before the change ends on its next request. Sign-in itself refuses them
 * (LoginForm, SocialLoginController).
 */
class EnsureShopOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $message = $user && ! $user->is_super_admin ? $user->shop?->status()->signInMessage() : null;

        if ($message === null) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // A Livewire action on a page already open: refuse it, and the next page load lands on sign-in.
        if ($request->hasHeader('X-Livewire')) {
            abort(403, $message);
        }

        return redirect()->route('login')->with('status', $message);
    }
}
