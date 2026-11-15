<?php

declare(strict_types=1);

use App\Models\User;
use Tests\TestCase;

require_once __DIR__.'/../../Support/Passkeys.php';

/**
 * Intent: the passkey feature must not change AutoLoginForTrustedRequests (its own cases stay in
 * tests/Feature/AutoLoginTest.php). A LAN request with auto-login configured is signed in as the
 * owner but still has to confirm the password before it reaches settings/passkeys; a request carrying
 * CF-Ray or CF-Connecting-IP is never auto-logged-in, sees the login page with the passkey button
 * area, cannot reach the page and can still request guest passkey login options.
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite();
    User::factory()->create(['email' => 'owner@example.com']);
    config(['app.auto_login_lan' => true, 'app.auto_login_email' => 'owner@example.com']);
});

const LAN_PEER = ['REMOTE_ADDR' => '192.168.1.50'];

describe('a LAN request with auto login configured', function (): void {
    it('is signed in and may open settings/passkeys only after a password confirmation', function (): void {
        /** @var TestCase $this */
        $this->withSession(passwordConfirmed())
            ->call('GET', route('settings.passkeys'), server: LAN_PEER)
            ->assertOk()
            ->assertSee('Passkeys');

        $this->assertAuthenticated();
        expect(auth()->user()?->email)->toBe('owner@example.com');
    });

    it('is redirected to confirm the password when it has not confirmed it', function (): void {
        /** @var TestCase $this */
        $this->call('GET', route('settings.passkeys'), server: LAN_PEER)
            ->assertRedirect(route('password.confirm'));

        $this->assertAuthenticated();
    });

    it('cannot delete a passkey without a password confirmation', function (): void {
        /** @var TestCase $this */
        $owner = User::query()->where('email', 'owner@example.com')->firstOrFail();
        $id = insertPasskey($owner);

        $this->call('DELETE', route('passkey.destroy', $id), server: LAN_PEER)
            ->assertRedirect(route('password.confirm'));

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });

    it('is signed in already, so the guest login options are turned away', function (): void {
        /** @var TestCase $this */
        $response = $this->call('GET', route('passkey.login-options'), server: LAN_PEER + ['HTTP_ACCEPT' => 'application/json']);

        expect($response->getStatusCode())->toBeIn([302, 403]);
    });
});

describe('a request carrying Cloudflare headers', function (): void {
    it('is not auto-logged-in and sees the login page with the passkey button area', function (string $header): void {
        /** @var TestCase $this */
        $this->call('GET', route('login'), server: LAN_PEER + [$header => 'abc123'])
            ->assertOk()
            ->assertSee('Sign in with a passkey')
            ->assertSee('Log in');

        $this->assertGuest();
    })->with(['CF-Ray' => ['HTTP_CF_RAY'], 'CF-Connecting-IP' => ['HTTP_CF_CONNECTING_IP']]);

    it('is sent to login when it asks for settings/passkeys', function (string $header): void {
        /** @var TestCase $this */
        $this->withSession(passwordConfirmed())
            ->call('GET', route('settings.passkeys'), server: LAN_PEER + [$header => 'abc123'])
            ->assertRedirect(route('login'));

        $this->assertGuest();
    })->with(['CF-Ray' => ['HTTP_CF_RAY'], 'CF-Connecting-IP' => ['HTTP_CF_CONNECTING_IP']]);

    it('can still fetch guest passkey login options', function (): void {
        /** @var TestCase $this */
        $response = $this->call('GET', route('passkey.login-options'), server: LAN_PEER + ['HTTP_CF_RAY' => 'abc123', 'HTTP_ACCEPT' => 'application/json'])
            ->assertOk();

        expect(passkeyOptionsField($response, 'rpId'))->toBe(appUrlHost());
        $this->assertGuest();
    });

    it('is not signed in by a forged passkey assertion either', function (): void {
        /** @var TestCase $this */
        $this->call('GET', route('passkey.login-options'), server: LAN_PEER + ['HTTP_CF_RAY' => 'abc123', 'HTTP_ACCEPT' => 'application/json'])->assertOk();

        $this->call(
            'POST',
            route('passkey.login'),
            forgedPasskeyAssertion(),
            server: LAN_PEER + ['HTTP_CF_RAY' => 'abc123', 'HTTP_ACCEPT' => 'application/json'],
        )->assertStatus(422);

        $this->assertGuest();
    });
});
