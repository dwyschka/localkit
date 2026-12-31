<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: [
            'path' => __DIR__.'/../routes/api.php',
            'prefix' => '6'
        ],
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: '6',
    )
    ->withMiddleware(function (Middleware $middleware) {
        /*
         * Trusted only when asked for: the shipped image terminates TLS itself
         * and sets HTTPS, so trusting forwarded headers by default would let
         * any client claim its connection is secure. A panel behind another
         * reverse proxy opts in with LOCALKIT_TRUSTED_PROXIES - and must, or
         * the https hint (App\Localkit\HttpsUpgrade) never sees the proxy's
         * X-Forwarded-Proto and cannot tell that the connection is already
         * encrypted.
         *
         * Guarded because this callback also runs when the console kernel is
         * resolved, before the config repository exists. The value only ever
         * matters for HTTP requests, which resolve their kernel afterwards.
         */
        $middleware->trustProxies(at: app()->bound('config')
            ? config('localkit.https.trusted_proxies')
            : null);

        $middleware->append(\App\Http\Middleware\SeparateSecureSessionCookie::class);

        $middleware->validateCsrfTokens(except: [
           't6/*',
           'oci/*',
           'd3/*',
           'd4/*',
           'd4h/*',
           'd4sh/*',
        ]);
        $middleware->appendToGroup('api', \App\Http\Middleware\LogDeviceHttpRequests::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Petkit devices choke on Laravel's HTML error pages (no Accept
        // header to trigger the default JSON-on-expectsJson() behavior), so
        // force an empty JSON body for any error on the device API routes.
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('6/*')) {
                $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;

                return response()->json([], $status);
            }
        });
    })->create();
