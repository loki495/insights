<?php

use App\Http\Middleware\AutoLoginForTrustedRequests;
use App\Http\Middleware\DisableRegistrationInDemoMode;
use App\Http\Middleware\ResolveDemoDatabase;
use App\Http\Middleware\UseStaticAssetsForRemoteHost;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Webauthn\Exception\WebauthnException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(prepend: [
            UseStaticAssetsForRemoteHost::class,
        ]);

        // Demo mode only (config('app.demo_mode')) - no-op otherwise. Appended (not
        // prepended) so it runs after session start but before any route-specific
        // middleware (e.g. 'auth') that queries the users table.
        $middleware->appendToGroup('web', [
            ResolveDemoDatabase::class,
            AutoLoginForTrustedRequests::class,
        ]);

        // Registration order above is NOT execution order: Laravel's built-in middleware
        // priority list forces 'auth' (Illuminate\Auth\Middleware\Authenticate, via the
        // AuthenticatesRequests contract) to run before SubstituteBindings regardless of where
        // it's registered - which put it before ResolveDemoDatabase too, since ResolveDemoDatabase
        // wasn't in the priority list at all. 'guest' (RedirectIfAuthenticated) doesn't implement
        // that contract, so it wasn't reordered and correctly ran after ResolveDemoDatabase. Net
        // effect: a logged-in demo visitor was seen as authenticated by /login's guest check
        // (correct, post-swap database) but unauthenticated by /'s auth check (wrong, pre-swap
        // database) - an infinite redirect loop. Must target the *contract* FQCN here, not
        // Authenticate::class - addToMiddlewarePriorityBefore/After match by exact string only
        // (no interface resolution, unlike the actual per-request sort), and the contract is what
        // literally appears in the framework's default priority list.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: ResolveDemoDatabase::class,
        );
        // Inserted directly before the contract again, so it lands after ResolveDemoDatabase.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: AutoLoginForTrustedRequests::class,
        );

        // The passkey routes bind {passkey} (DELETE /user/passkeys/{passkey}). Without this the model
        // binding queries the passkeys table before the demo-mode 404, which fails on the demo database.
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: DisableRegistrationInDemoMode::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // laravel/passkeys only turns its own InvalidPasskeyException into a 422; a failed WebAuthn
        // verification (bad challenge, origin, signature, counter, attestation) throws a
        // WebauthnException that would otherwise surface as a 500. The original exception is still
        // reported (render callbacks do not stop reporting).
        $exceptions->render(function (WebauthnException $e, Request $request) {
            if (! $request->routeIs('passkey.*')) {
                return null;
            }

            return app(ExceptionHandler::class)->render(
                $request,
                InvalidPasskeyException::make('Unable to verify passkey. Please try again.'),
            );
        });
    })->create();
