<?php

namespace App\Http\Middleware;

use App\Support\TwoFactor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A user who needs two-step sign-in (TwoFactor::requiredFor) reaches no
 * signed-in page until this session has passed it: they are sent to set up
 * their authenticator app, or to enter its code. Covers every way in
 * (password, Google or Microsoft sign-in, a remember-me cookie), since it
 * runs on every signed-in request rather than at the login form.
 */
class EnsureTwoFactorPassed
{
    /** Routes a user still mid-sign-in may reach. */
    public const ALLOWED = ['two-factor', 'two-factor.*', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! TwoFactor::requiredFor($user) || TwoFactor::passed($user)) {
            return $next($request);
        }

        // The sign-in step's own Livewire calls; any other component's are refused below.
        if ($request->routeIs(...self::ALLOWED) || ($request->is('livewire/update') && $this->fromTwoFactorPage($request))) {
            return $next($request);
        }

        if ($request->hasHeader('X-Livewire')) {
            abort(403, 'Confirm your sign-in with your authenticator app first.');
        }

        return redirect()->guest(route('two-factor'));
    }

    protected function fromTwoFactorPage(Request $request): bool
    {
        return str_contains((string) json_encode($request->input('components')), 'pages.auth.two-factor');
    }
}
