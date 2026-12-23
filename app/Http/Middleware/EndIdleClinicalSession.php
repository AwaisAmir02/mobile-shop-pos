<?php

namespace App\Http\Middleware;

use App\Support\TwoFactor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a clinical user out after IDLE_MINUTES without a request, so a
 * patient's chart isn't left open on a shared reception computer. The rest
 * of the app keeps the normal session lifetime (config/session.php). The
 * same users as two-step sign-in (TwoFactor::requiredFor), so signing back
 * in asks for the code again. Health screens never poll, or this would
 * never fire.
 */
class EndIdleClinicalSession
{
    public const IDLE_MINUTES = 15;

    public const KEY = 'clinical_seen_at';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! TwoFactor::requiredFor($user)) {
            return $next($request);
        }

        $seen = (int) $request->session()->get(self::KEY, 0);

        if ($seen > 0 && now()->getTimestamp() - $seen > self::IDLE_MINUTES * 60) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $message = 'You were signed out after '.self::IDLE_MINUTES.' minutes without use, to keep patient records private.';

            if ($request->hasHeader('X-Livewire')) {
                abort(401, $message);
            }

            return redirect()->route('login')->with('status', $message);
        }

        $request->session()->put(self::KEY, now()->getTimestamp());

        return $next($request);
    }
}
