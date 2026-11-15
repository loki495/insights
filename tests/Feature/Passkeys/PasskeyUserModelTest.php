<?php

declare(strict_types=1);

use App\Http\Middleware\DisableRegistrationInDemoMode;
use App\Models\User;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

require_once __DIR__.'/../../Support/Passkeys.php';

/**
 * Whether a route carries a middleware, given as its alias (with or without parameters) or its class.
 *
 * @param  list<string>  $middleware
 */
function routeHasMiddleware(array $middleware, string $alias, string $class): bool
{
    return array_any($middleware, fn (string $item): bool => ($item === $class || $item === $alias || str_starts_with($item, $alias.':') || str_starts_with($item, $class.':')));
}

/**
 * @return list<string>
 */
function passkeyRouteMiddleware(string $name): array
{
    expect(Route::has($name))->toBeTrue("route {$name} is not registered");

    return array_values(array_filter(
        Route::getRoutes()->getByName($name)?->gatherMiddleware() ?? [],
        is_string(...),
    ));
}

/**
 * Intent: the data and wiring side of the passkey feature. The User model is a PasskeyUser with the
 * PasskeyAuthenticatable behaviour (passkeys() relation, hasPasskeysEnabled()); the passkeys table has
 * the Contract's columns, a unique credential_id and cascades with the user; config/passkeys.php
 * overrides only the middleware (web + the demo-mode 404) and the routes carry the Contract's
 * throttle and password confirmation.
 *
 * Assumption beyond the Contract: hasPasskeysEnabled() is true exactly when the user has at least one
 * passkey.
 */
describe('the User model', function (): void {
    it('is a PasskeyUser using PasskeyAuthenticatable', function (): void {
        expect(class_implements(User::class))->toContain(PasskeyUser::class)
            ->and(class_uses_recursive(User::class))->toContain(PasskeyAuthenticatable::class);
    });

    it('has a passkeys relation returning only its own rows', function (): void {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $first = insertPasskey($user, ['name' => 'Laptop']);
        $second = insertPasskey($user, ['name' => 'Phone']);
        insertPasskey($other, ['name' => 'Foreign']);

        expect($user->passkeys()::class)->toBe(HasMany::class)
            ->and($user->passkeys()->pluck('id')->map(intval(...))->sort()->values()->all())->toBe([$first, $second])
            ->and($user->passkeys()->pluck('name')->sort()->values()->all())->toBe(['Laptop', 'Phone'])
            ->and($other->passkeys()->count())->toBe(1);
    });

    it('reports passkeys enabled only once it has one', function (): void {
        $user = User::factory()->create();

        expect($user->hasPasskeysEnabled())->toBeFalse();

        insertPasskey($user);

        expect($user->fresh()->hasPasskeysEnabled())->toBeTrue();
    });

    it('does not report another user\'s passkey as its own', function (): void {
        $user = User::factory()->create();
        insertPasskey(User::factory()->create());

        expect($user->hasPasskeysEnabled())->toBeFalse();
    });
});

describe('the passkeys table', function (): void {
    it('has the Contract columns', function (): void {
        expect(Schema::hasTable('passkeys'))->toBeTrue()
            ->and(Schema::hasColumns('passkeys', [
                'id', 'user_id', 'name', 'credential_id', 'credential', 'last_used_at', 'created_at', 'updated_at',
            ]))->toBeTrue();
    });

    it('refuses a second row with the same credential_id', function (): void {
        $user = User::factory()->create();
        insertPasskey($user, ['credential_id' => 'duplicate-id']);

        expect(fn (): int => insertPasskey(User::factory()->create(), ['credential_id' => 'duplicate-id']))
            ->toThrow(QueryException::class)
            ->and(DB::table('passkeys')->count())->toBe(1);
    });

    it('refuses a passkey for a user that does not exist', function (): void {
        expect(Schema::hasTable('passkeys'))->toBeTrue();

        $ghost = new User;
        $ghost->id = 999_999;

        expect(fn (): int => insertPasskey($ghost))->toThrow(QueryException::class);
    });

    it('deletes a user\'s passkeys with the user and nobody else\'s', function (): void {
        $user = User::factory()->create();
        $other = User::factory()->create();
        insertPasskey($user);
        insertPasskey($user);
        $kept = insertPasskey($other);

        $user->delete();

        expect(DB::table('passkeys')->where('user_id', $user->id)->count())->toBe(0);
        $this->assertDatabaseHas('passkeys', ['id' => $kept]);
    });
});

describe('the package wiring', function (): void {
    it('overrides only the middleware, adding the demo-mode 404', function (): void {
        expect(config('passkeys.middleware'))->toBe(['web', DisableRegistrationInDemoMode::class]);
    });

    it('registers every passkey route by name', function (string $name): void {
        expect(Route::has($name))->toBeTrue();
    })->with([
        'passkey.login-options',
        'passkey.login',
        'passkey.registration-options',
        'passkey.store',
        'passkey.destroy',
        'settings.passkeys',
        'well-known.passkeys',
    ]);

    it('puts the demo-mode 404 on every passkey route', function (string $name): void {
        expect(passkeyRouteMiddleware($name))->toContain(DisableRegistrationInDemoMode::class);
    })->with([
        'passkey.login-options',
        'passkey.login',
        'passkey.registration-options',
        'passkey.store',
        'passkey.destroy',
        'settings.passkeys',
    ]);

    it('throttles the guest login at six attempts a minute', function (): void {
        expect(passkeyRouteMiddleware('passkey.login'))->toContain('throttle:6,1');
    });

    it('requires a password confirmation for management routes and the settings page', function (string $name): void {
        $middleware = passkeyRouteMiddleware($name);

        expect(routeHasMiddleware($middleware, 'password.confirm', RequirePassword::class))->toBeTrue()
            ->and(routeHasMiddleware($middleware, 'auth', Authenticate::class))->toBeTrue();
    })->with([
        'passkey.registration-options',
        'passkey.store',
        'passkey.destroy',
        'settings.passkeys',
    ]);

    it('leaves the guest login routes free of a password confirmation', function (string $name): void {
        expect(routeHasMiddleware(passkeyRouteMiddleware($name), 'password.confirm', RequirePassword::class))->toBeFalse();
    })->with(['passkey.login-options', 'passkey.login']);
});
