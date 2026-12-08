<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Volt\Volt;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

require_once __DIR__.'/../../Support/Passkeys.php';

/**
 * Intent: the settings.passkeys Volt page (GET settings/passkeys) and its component. It renders the
 * 'Passkeys' heading, the 'No passkeys yet' empty state and only the signed-in user's own passkeys;
 * it is behind auth and password.confirm; the delete flow (confirmDelete -> deletePasskey, or
 * closeDeleteModal to cancel) removes only the user's own rows and a foreign id is refused without
 * deleting. The settings navigation lists 'Passkeys' (hidden in demo mode, covered with the other
 * demo-mode checks).
 *
 * Assumptions beyond the Contract: component state `passkeys` is a list of rows carrying `id` and
 * `name`; a foreign or missing passkey id surfaces as ModelNotFoundException or a 4xx HttpException
 * or a quiet no-op, never any other error; deletePasskey with nothing selected deletes nothing.
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite();
});

/** @return TestResponse<Response> */
function settingsPasskeysPageAs(User $user): TestResponse
{
    return test()->actingAs($user)
        ->withSession(passwordConfirmed())
        ->get(route('settings.passkeys'));
}

/**
 * Runs a component call, tolerating only the refusals a "not found" answer can take. Anything else
 * (a TypeError, a 500) propagates and fails the test.
 *
 * @param  Testable<Component>  $component
 * @return Testable<Component>
 */
function callTolerantly(Testable $component, string $method, mixed ...$args): Testable
{
    try {
        return $component->call($method, ...$args);
    } catch (ModelNotFoundException) {
        return $component;
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBeIn([403, 404]);

        return $component;
    }
}

/**
 * @param  Testable<Component>  $component
 * @return list<array{id: int|string, name: string}>
 */
function passkeyRowsInState(Testable $component): array
{
    /** @var list<array{id: int|string, name: string}> $rows */
    $rows = $component->get('passkeys');

    return $rows;
}

/**
 * @param  Testable<Component>  $component
 * @return list<int>
 */
function passkeyIdsInState(Testable $component): array
{
    return array_map(fn (array $row): int => (int) $row['id'], passkeyRowsInState($component));
}

/** Unix time of a confirmation that is one second past the configured timeout. */
function expiredPasswordConfirmation(): int
{
    return time() - (int) config('auth.password_timeout', 10800) - 1;
}

describe('the page', function (): void {
    it('shows the Passkeys heading and the empty state to a user without passkeys', function (): void {
        settingsPasskeysPageAs(User::factory()->create())
            ->assertOk()
            ->assertSee('Passkeys')
            ->assertSee('No passkeys yet');
    });

    it('lists the user\'s own passkeys and drops the empty state', function (): void {
        $user = User::factory()->create();
        insertPasskey($user, ['name' => 'Work laptop']);
        insertPasskey($user, ['name' => 'Phone']);

        settingsPasskeysPageAs($user)
            ->assertOk()
            ->assertSee('Work laptop')
            ->assertSee('Phone')
            ->assertDontSee('No passkeys yet');
    });

    it('never lists another user\'s passkeys', function (): void {
        $user = User::factory()->create();
        insertPasskey(User::factory()->create(), ['name' => 'Someone else laptop']);

        settingsPasskeysPageAs($user)
            ->assertOk()
            ->assertDontSee('Someone else laptop')
            ->assertSee('No passkeys yet');
    });

    it('offers adding a passkey', function (): void {
        $html = (string) settingsPasskeysPageAs(User::factory()->create())->assertOk()->getContent();

        expect(htmlMentionsUrl($html, route('passkey.registration-options')))->toBeTrue()
            ->and(htmlMentionsUrl($html, route('passkey.store')))->toBeTrue();
    });

    it('is not reachable by guests', function (): void {
        /** @var TestCase $this */
        $this->get(route('settings.passkeys'))->assertRedirect(route('login'));
    });

    it('sends a signed-in user without a recent password confirmation to confirm it', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->get(route('settings.passkeys'))
            ->assertRedirect(route('password.confirm'));
    });

    it('is named settings.passkeys at settings/passkeys', function (): void {
        expect(route('settings.passkeys', absolute: false))->toBe('/settings/passkeys');
    });
});

describe('the settings navigation', function (): void {
    it('lists Passkeys next to the other settings pages', function (): void {
        /** @var TestCase $this */
        $this->blade('<x-settings.layout heading="Heading">body</x-settings.layout>')
            ->assertSee('Profile')
            ->assertSee('Password')
            ->assertSee('Appearance')
            ->assertSee('Passkeys')
            ->assertSee(route('settings.passkeys'), false);
    });

    it('still renders the existing settings pages for a signed-in user', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());

        $this->get(route('settings.profile'))->assertOk()->assertSee('Passkeys');
        $this->get(route('settings.password'))->assertOk();
        $this->get(route('settings.appearance'))->assertOk();
    });
});

describe('the component state', function (): void {
    it('loads only the user\'s own passkeys', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $this->actingAs($user);

        $mine = insertPasskey($user, ['name' => 'Work laptop']);
        insertPasskey(User::factory()->create(), ['name' => 'Foreign']);

        $component = Volt::test('settings.passkeys')->call('loadPasskeys');

        expect(passkeyIdsInState($component))->toBe([$mine])
            ->and(array_column(passkeyRowsInState($component), 'name'))->toBe(['Work laptop']);
    });

    it('starts with an empty list and no delete selection for a user without passkeys', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());

        Volt::test('settings.passkeys')
            ->call('loadPasskeys')
            ->assertSet('passkeys', [])
            ->assertSet('deletingPasskeyId', null);
    });
});

describe('deleting through the confirmation modal', function (): void {
    beforeEach(function (): void {
        /** @var TestCase $this */
        $this->withSession(passwordConfirmed());
    });

    it('deletes the user\'s own passkey and keeps the others', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $this->actingAs($user);

        $mine = insertPasskey($user, ['name' => 'Work laptop']);
        $kept = insertPasskey($user, ['name' => 'Phone']);

        $component = Volt::test('settings.passkeys')
            ->call('confirmDelete', $mine)
            ->assertSet('deletingPasskeyId', $mine)
            ->call('deletePasskey')
            ->assertSet('deletingPasskeyId', null);

        $this->assertDatabaseMissing('passkeys', ['id' => $mine]);
        $this->assertDatabaseHas('passkeys', ['id' => $kept]);
        expect(passkeyIdsInState($component))->toBe([$kept]);
    });

    it('deletes nothing when the modal is cancelled', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $this->actingAs($user);

        $mine = insertPasskey($user);

        $component = Volt::test('settings.passkeys')
            ->call('confirmDelete', $mine)
            ->call('closeDeleteModal')
            ->assertSet('deletingPasskeyId', null);

        callTolerantly($component, 'deletePasskey');

        $this->assertDatabaseHas('passkeys', ['id' => $mine]);
    });

    it('deletes nothing when no passkey was selected', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $this->actingAs($user);

        $mine = insertPasskey($user);

        callTolerantly(Volt::test('settings.passkeys'), 'deletePasskey');

        $this->assertDatabaseHas('passkeys', ['id' => $mine]);
    });

    it('refuses to open the modal for another user\'s passkey', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());

        $foreign = insertPasskey(User::factory()->create(), ['name' => 'Foreign']);

        $component = callTolerantly(Volt::test('settings.passkeys'), 'confirmDelete', $foreign);
        callTolerantly($component, 'deletePasskey');

        $this->assertDatabaseHas('passkeys', ['id' => $foreign]);
    });

    it('cannot delete another user\'s passkey by forging the selected id', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());

        $foreign = insertPasskey(User::factory()->create(), ['name' => 'Foreign']);

        $component = Volt::test('settings.passkeys');

        try {
            $component->set('deletingPasskeyId', $foreign);
        } catch (Throwable) {
            // A locked or validated property refusing the write is as good as an ownership check.
        }

        callTolerantly($component, 'deletePasskey');

        $this->assertDatabaseHas('passkeys', ['id' => $foreign]);
    });

    it('leaves the whole table untouched when a foreign id is refused', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $this->actingAs($user);

        insertPasskey($user);
        $foreign = insertPasskey(User::factory()->create());

        callTolerantly(Volt::test('settings.passkeys'), 'confirmDelete', $foreign);

        expect(DB::table('passkeys')->count())->toBe(2);
    });
});

/*
 * Intent: Livewire actions run through /livewire/update, where the password.confirm route middleware
 * does not apply, so confirmDelete and deletePasskey re-check the confirmation themselves. Missing or
 * older than config('auth.password_timeout') -> nothing opens or deletes, the component redirects to
 * password.confirm and session url.intended is settings.passkeys. A fresh confirmation (including
 * exactly at the timeout boundary minus a second) keeps working. Assumption beyond the Contract: the
 * boundary value is "just inside the timeout" (one second of margin) so the check is not time-flaky.
 */
describe('the password confirmation re-check on Livewire actions', function (): void {
    it('refuses confirmDelete once the confirmation has expired', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $this->actingAs($user);
        $mine = insertPasskey($user);

        $this->withSession(['auth.password_confirmed_at' => expiredPasswordConfirmation()]);

        Volt::test('settings.passkeys')
            ->call('confirmDelete', $mine)
            ->assertRedirect(route('password.confirm'))
            ->assertSet('showDeleteModal', false)
            ->assertSet('deletingPasskeyId', null)
            ->assertSet('deletingPasskeyName', '');

        $this->assertDatabaseHas('passkeys', ['id' => $mine]);
    });

    it('refuses confirmDelete when no confirmation is in the session', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $this->actingAs($user);
        $mine = insertPasskey($user);

        session()->forget('auth.password_confirmed_at');

        Volt::test('settings.passkeys')
            ->call('confirmDelete', $mine)
            ->assertRedirect(route('password.confirm'))
            ->assertSet('showDeleteModal', false)
            ->assertSet('deletingPasskeyId', null);

        $this->assertDatabaseHas('passkeys', ['id' => $mine]);
    });

    it('remembers the settings page as the intended url when it redirects', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $this->actingAs($user);
        $mine = insertPasskey($user);

        $this->withSession(['auth.password_confirmed_at' => expiredPasswordConfirmation()]);

        Volt::test('settings.passkeys')->call('confirmDelete', $mine);

        expect(session('url.intended'))->toBe(route('settings.passkeys'));
    });

    it('refuses deletePasskey when the confirmation expires after the modal was opened', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $this->actingAs($user);
        $mine = insertPasskey($user, ['name' => 'Work laptop']);
        $kept = insertPasskey($user, ['name' => 'Phone']);

        $this->withSession(passwordConfirmed());

        $component = Volt::test('settings.passkeys')
            ->call('confirmDelete', $mine)
            ->assertSet('deletingPasskeyId', $mine)
            ->assertSet('showDeleteModal', true);

        session()->put('auth.password_confirmed_at', expiredPasswordConfirmation());

        $component->call('deletePasskey')->assertRedirect(route('password.confirm'));

        $this->assertDatabaseHas('passkeys', ['id' => $mine]);
        $this->assertDatabaseHas('passkeys', ['id' => $kept]);
        expect(session('url.intended'))->toBe(route('settings.passkeys'));
    });

    it('refuses deletePasskey when the confirmation is removed after the modal was opened', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $this->actingAs($user);
        $mine = insertPasskey($user);

        $this->withSession(passwordConfirmed());

        $component = Volt::test('settings.passkeys')->call('confirmDelete', $mine);

        session()->forget('auth.password_confirmed_at');

        $component->call('deletePasskey')->assertRedirect(route('password.confirm'));

        $this->assertDatabaseHas('passkeys', ['id' => $mine]);
    });

    it('still works with a confirmation just inside the timeout', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $this->actingAs($user);
        $mine = insertPasskey($user);

        $this->withSession(['auth.password_confirmed_at' => time() - (int) config('auth.password_timeout', 10800) + 5]);

        Volt::test('settings.passkeys')
            ->call('confirmDelete', $mine)
            ->assertNoRedirect()
            ->assertSet('deletingPasskeyId', $mine)
            ->assertSet('showDeleteModal', true)
            ->call('deletePasskey')
            ->assertNoRedirect()
            ->assertSet('deletingPasskeyId', null);

        $this->assertDatabaseMissing('passkeys', ['id' => $mine]);
    });

    it('does not redirect loadPasskeys or closeDeleteModal after the confirmation expired', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $this->actingAs($user);
        insertPasskey($user);

        $this->withSession(['auth.password_confirmed_at' => expiredPasswordConfirmation()]);

        Volt::test('settings.passkeys')
            ->call('loadPasskeys')
            ->assertNoRedirect()
            ->call('closeDeleteModal')
            ->assertNoRedirect();
    });
});
