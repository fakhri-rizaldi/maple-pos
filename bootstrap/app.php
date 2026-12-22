<?php

use App\Http\Middleware\EnsurePinIsOwn;
use App\Http\Middleware\EnsureUserCanSignIn;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Channel auth runs behind the same sign-in checks as staff pages.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['web', 'auth', EnsureUserCanSignIn::class, EnsurePinIsOwn::class]])
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind Dokploy/Traefik: honour X-Forwarded-* from Docker (private) networks only; TRUSTED_PROXIES=* is an explicit opt-in.
        $proxies = env('TRUSTED_PROXIES') ?: '10.0.0.0/8,172.16.0.0/12,192.168.0.0/16';
        $middleware->trustProxies(at: $proxies === '*' ? '*' : array_filter(array_map('trim', explode(',', $proxies))));

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(prepend: [\App\Http\Middleware\UseReturnUrl::class], append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A failed validation flashes its input to the session table; PINs must never land there.
        $exceptions->dontFlash(['pin', 'pin_confirmation', 'current_pin', 'approver_pin']);
        // Inertia XHRs get HTTP errors (403, 404, 409, 429…) as JSON so the page can toast their message; validation still redirects back.
        // A page visit that finds nothing gets Maple's own 404 (guests on a stale table QR get the table version); XHRs keep the JSON below.
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, Request $request) {
            if ($request->expectsJson() || $request->inertia() || $request->is('api/*') || ! $request->isMethod('GET')) {
                return null;
            }

            return \Inertia\Inertia::render('errors/not-found', ['guest' => $request->is('t/*')])->toResponse($request)->setStatusCode(404);
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $e) => $request->is('api/*') || $request->expectsJson() || ($request->inertia() && $e instanceof HttpExceptionInterface),
        );
    })->create();
