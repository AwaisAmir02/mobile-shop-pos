<?php

use App\Http\Controllers\Store\StoreApiController;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('api')->group(base_path('routes/store-webhooks.php'));
            // Fingerprint devices (ADMS): fixed paths at the site root, stateless.
            Route::middleware('api')->group(base_path('routes/iclock.php'));
            // The kitchen print agent (Food group P2): it calls out with its token, stateless.
            Route::middleware('api')->group(base_path('routes/print-agent.php'));
            // The shop's own website: its public feed and the hosted order page, stateless so any site can use them.
            Route::middleware('api')->group(base_path('routes/website.php'));
            // The salon / gym booking page and its waitlist, and a school's admission form: stateless so a shop's own site can frame them.
            Route::middleware('api')->group(base_path('routes/booking.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        // Every signed-in page and Livewire action: a paused or closed business signs its users out.
        $middleware->web(append: [\App\Http\Middleware\EnsureShopOpen::class]);
        // Users who can open clinical records: signed out when idle, and through two-step sign-in first.
        $middleware->web(append: [\App\Http\Middleware\EndIdleClinicalSession::class, \App\Http\Middleware\EnsureTwoFactorPassed::class]);

        $middleware->validateCsrfTokens(except: [
            'webhooks/*',
        ]);

        $middleware->alias([
            'super.admin' => \App\Http\Middleware\EnsureSuperAdmin::class,
            'shop.user' => \App\Http\Middleware\EnsureShopUser::class,
            'shop.access' => \App\Http\Middleware\EnsureShopScreenAccess::class,
            'shop.tool' => \App\Http\Middleware\EnsureShopUsesTool::class,
            'courier.office' => \App\Http\Middleware\EnsureHeadOffice::class,
            'shop.module' => \App\Http\Middleware\EnsureShopShowsModule::class,
            'shop.paid' => \App\Http\Middleware\EnsureSubscriptionPaid::class,
            'store.token' => \App\Http\Middleware\AuthenticateStoreToken::class,
            'courier.token' => \App\Http\Middleware\AuthenticateShipperToken::class,
            'shipper.portal' => \App\Http\Middleware\AuthenticateShipper::class,
            'client.portal' => \App\Http\Middleware\AuthenticateClient::class,
            'store.signature' => \App\Http\Middleware\VerifyStoreSignature::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The API's error shape, whatever went wrong. Nothing internal reaches a store.
        $exceptions->render(function (\Throwable $e, Request $request) {
            if (! $request->is('api/*', 'webhooks/channels/*')) {
                return null;
            }

            return match (true) {
                $e instanceof ValidationException => StoreApiController::error('validation_failed', 'Some of the values aren\'t valid.', 422, $e->errors()),
                $e instanceof ThrottleRequestsException => StoreApiController::error('rate_limited', 'Too many requests. Wait and try again.', 429)->withHeaders($e->getHeaders()),
                $e instanceof MethodNotAllowedHttpException => StoreApiController::error('method_not_allowed', 'That method isn\'t allowed here.', 405),
                $e instanceof NotFoundHttpException => StoreApiController::error('not_found', 'There\'s nothing at that address.', 404),
                $e instanceof HttpExceptionInterface => StoreApiController::error('request_failed', 'The request could not be completed.', $e->getStatusCode()),
                default => StoreApiController::error('server_error', 'Something went wrong on our side. Try again.', 500),
            };
        });
    })->create();
