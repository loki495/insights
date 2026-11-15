<?php

declare(strict_types=1);
use App\Http\Middleware\DisableRegistrationInDemoMode;

// Only the route middleware is overridden; everything else (relying party, guard, throttle, redirect)
// keeps the laravel/passkeys defaults. DisableRegistrationInDemoMode makes every passkey route 404 in
// demo mode, where the shared login allows no account changes.
return [
    'middleware' => ['web', DisableRegistrationInDemoMode::class],
];
