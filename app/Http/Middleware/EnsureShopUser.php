<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureShopUser
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->is_super_admin) {
            return redirect()->route('admin.dashboard');
        }

        // A courier's rider has one screen; every other shop page takes them to it. One switched off is signed out.
        if ($request->user()?->is_rider && ! $request->routeIs('rider.*')) {
            return new RedirectResponse(route('rider.home'));
        }

        if ($request->user()?->is_rider && ! $request->user()->is_active) {
            Auth::guard('web')->logout();

            return $request->expectsJson() ? abort(401) : new RedirectResponse(route('login'));
        }

        // Not given a branch yet: nothing of the business to see, on any page or action.
        if ($request->user()?->hasNoBranch()) {
            return $request->expectsJson() && ! $request->hasHeader('X-Livewire') ? abort(403) : new RedirectResponse(route('no-branch'));
        }

        return $next($request);
    }
}
