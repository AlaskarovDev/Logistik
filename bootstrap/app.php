<?php

use App\Http\Middleware\AuthenticateApiClient;
use App\Http\Middleware\EnsureIdempotency;
use App\Http\Middleware\EnsureMobileClient;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Routing\Middleware\SubstituteBindings;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->redirectGuestsTo('/app/login');
        $middleware->alias([
            'tenant' => ResolveTenant::class,
            'api.client' => AuthenticateApiClient::class,
            'idempotent' => EnsureIdempotency::class,
            'mobile.client' => EnsureMobileClient::class,
        ]);
        // The tenant must be active before route-model binding runs, otherwise
        // the fail-closed tenant scope would hide every bound record.
        $middleware->prependToPriorityList(SubstituteBindings::class, AuthenticateApiClient::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveTenant::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureMobileClient::class);
        $middleware->appendToPriorityList(AuthenticateApiClient::class, EnsureIdempotency::class);
        // The app sits behind the host nginx reverse proxy.
        $middleware->trustProxies(at: ['127.0.0.1', '172.16.0.0/12', '10.0.0.0/8']);
        // Only the APP_URL host (and subdomains) is accepted, plus loopback for
        // the server's own health checks. Links are built from APP_URL anyway.
        $middleware->trustHosts(at: ['^localhost$', '^127\.0\.0\.1$'], subdomains: true);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
