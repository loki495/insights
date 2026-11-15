<?php

declare(strict_types=1);

use App\Models\User;
use Livewire\Volt\Volt;
use Tests\TestCase;

require_once __DIR__.'/../../Support/Passkeys.php';

/**
 * Intent: the passkey sign-in surface on the login page and the two guest endpoints
 * (passkey.login-options, passkey.login). Happy path: the page shows the passkey area and the
 * options endpoint returns browser-ready JSON bound to the APP_URL host. Sad paths: malformed or
 * forged assertions are handled 422s (never a 500) that leave the user a guest; signed-in users are
 * turned away; the throttle:6,1 limit is enforced. Existing password login keeps working. No real
 * WebAuthn ceremony is performed here (the browser check does that).
 *
 * Assumptions beyond the Contract: the assertion body is {"credential": {id, rawId, type, response}}
 * and validation errors are keyed under "credential"; options JSON may sit under "options" or at the
 * top level.
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite();
});

describe('login page', function (): void {
    it('shows the passkey button area wired to the login routes', function (): void {
        /** @var TestCase $this */
        $html = $this->get(route('login'))
            ->assertOk()
            ->assertSee('Sign in with a passkey')
            ->getContent();

        expect(htmlMentionsUrl((string) $html, route('passkey.login-options')))->toBeTrue()
            ->and(htmlMentionsUrl((string) $html, route('passkey.login')))->toBeTrue();
    });

    it('keeps the password form next to the passkey area', function (): void {
        /** @var TestCase $this */
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Email address')
            ->assertSee('Password')
            ->assertSee('Log in')
            ->assertSee('Sign up');
    });

    it('still signs in with a password', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();

        Volt::test('auth.login')
            ->set('email', $user->email)
            ->set('password', 'password')
            ->call('login')
            ->assertHasNoErrors()
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
    });

    it('still rejects a wrong password', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();

        Volt::test('auth.login')
            ->set('email', $user->email)
            ->set('password', 'not-the-password')
            ->call('login')
            ->assertHasErrors(['email']);

        $this->assertGuest();
    });
});

describe('login options endpoint', function (): void {
    it('returns json options whose rpId is the host of APP_URL', function (): void {
        /** @var TestCase $this */
        $response = $this->getJson(route('passkey.login-options'))->assertOk();

        $challenge = passkeyOptionsField($response, 'challenge');

        expect(passkeyOptionsField($response, 'rpId'))->toBe(appUrlHost())
            ->and($challenge)->toBeString()
            ->and($challenge)->not->toBe('');
    });

    it('issues a fresh challenge on every request', function (): void {
        /** @var TestCase $this */
        $first = passkeyOptionsField($this->getJson(route('passkey.login-options'))->assertOk(), 'challenge');
        $second = passkeyOptionsField($this->getJson(route('passkey.login-options'))->assertOk(), 'challenge');

        expect($first)->not->toBe($second);
    });

    it('is reachable by a guest without a password confirmation', function (): void {
        /** @var TestCase $this */
        $this->assertGuest();

        $this->getJson(route('passkey.login-options'))->assertOk();
    });

    it('is rejected for a signed-in user, who stays signed in', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('passkey.login-options'));

        expect($response->getStatusCode())->toBeIn([302, 403]);
        $this->assertAuthenticatedAs($user);
    });
});

describe('login with an invalid assertion', function (): void {
    it('rejects an empty body with a validation error', function (): void {
        /** @var TestCase $this */
        $this->postJson(route('passkey.login'), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);

        $this->assertGuest();
    });

    it('rejects a credential that is not an array', function (): void {
        /** @var TestCase $this */
        $this->postJson(route('passkey.login'), ['credential' => 'nope'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);

        $this->assertGuest();
    });

    it('rejects a credential missing its id', function (): void {
        /** @var TestCase $this */
        $payload = forgedPasskeyAssertion();
        unset($payload['credential']['id']);

        $this->postJson(route('passkey.login'), $payload)->assertStatus(422);

        $this->assertGuest();
    });

    it('rejects a credential whose type is not public-key', function (): void {
        /** @var TestCase $this */
        $payload = forgedPasskeyAssertion();
        $payload['credential']['type'] = 'password';

        $this->postJson(route('passkey.login'), $payload)->assertStatus(422);

        $this->assertGuest();
    });

    it('rejects an assertion when no options were issued first', function (): void {
        /** @var TestCase $this */
        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())
            ->assertStatus(422)
            ->assertJsonStructure(['errors']);

        $this->assertGuest();
    });

    it('rejects a forged assertion for an unknown credential after options were issued', function (): void {
        /** @var TestCase $this */
        $this->getJson(route('passkey.login-options'))->assertOk();

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())
            ->assertStatus(422)
            ->assertJsonStructure(['errors']);

        $this->assertGuest();
    });

    it('rejects a forged assertion for a real stored credential id and does not sign the owner in', function (): void {
        /** @var TestCase $this */
        $owner = User::factory()->create();
        $credentialId = base64UrlEncode(random_bytes(32));
        insertPasskey($owner, ['credential_id' => $credentialId]);

        $this->getJson(route('passkey.login-options'))->assertOk();

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion($credentialId))
            ->assertStatus(422)
            ->assertJsonStructure(['errors']);

        $this->assertGuest();
        $this->assertDatabaseHas('passkeys', ['credential_id' => $credentialId, 'last_used_at' => null]);
    });

    it('gives a replayed submission the same handled rejection', function (): void {
        /** @var TestCase $this */
        $this->getJson(route('passkey.login-options'))->assertOk();

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())->assertStatus(422);
        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())->assertStatus(422);

        $this->assertGuest();
    });

    it('answers a non-json form post with a redirect and errors, not a server error', function (): void {
        /** @var TestCase $this */
        $this->post(route('passkey.login'), forgedPasskeyAssertion())
            ->assertSessionHasErrors()
            ->assertRedirect();

        $this->assertGuest();
    });

    it('turns away a signed-in user posting an assertion', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson(route('passkey.login'), forgedPasskeyAssertion());

        expect($response->getStatusCode())->toBeIn([302, 403]);
        $this->assertAuthenticatedAs($user);
    });

    it('is limited to six attempts a minute', function (): void {
        /** @var TestCase $this */
        for ($i = 0; $i < 6; $i++) {
            $this->postJson(route('passkey.login'), forgedPasskeyAssertion())->assertStatus(422);
        }

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())->assertStatus(429);

        $this->assertGuest();
    });
});
