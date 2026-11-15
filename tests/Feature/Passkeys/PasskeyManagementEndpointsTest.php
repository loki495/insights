<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__.'/../../Support/Passkeys.php';

/**
 * Intent: access rules and handled failures of the passkey management endpoints
 * (passkey.registration-options, passkey.store, passkey.destroy) and the well-known discovery
 * document. Guests are turned away (redirect to login, 401 for JSON); signed-in users need a recent
 * password confirmation (redirect to password.confirm, 423 for JSON); a user can only ever delete
 * their own passkey; invalid registration payloads are 422s and create nothing. No real
 * attestation is produced, only the rejection of garbage.
 *
 * Assumptions beyond the Contract: registration payload is {"name", "credential": {...}} with
 * errors keyed "name"/"credential"; another user's passkey on passkey.destroy answers 403 or 404
 * (the Contract says "not found"); the well-known document is public (guests can read it).
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite();
});

describe('guests', function (): void {
    it('are redirected to login for registration options', function (): void {
        /** @var TestCase $this */
        $this->get(route('passkey.registration-options'))->assertRedirect(route('login'));
    });

    it('get 401 json for registration options', function (): void {
        /** @var TestCase $this */
        $this->getJson(route('passkey.registration-options'))->assertUnauthorized();
    });

    it('cannot store a passkey', function (): void {
        /** @var TestCase $this */
        $this->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Evil'])->assertUnauthorized();

        expect(DB::table('passkeys')->count())->toBe(0);
    });

    it('cannot delete a passkey', function (): void {
        /** @var TestCase $this */
        $id = insertPasskey(User::factory()->create());

        $this->deleteJson(route('passkey.destroy', $id))->assertUnauthorized();
        $this->delete(route('passkey.destroy', $id))->assertRedirect(route('login'));

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });
});

describe('signed-in users without a recent password confirmation', function (): void {
    it('are sent to the password confirmation screen for registration options', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->get(route('passkey.registration-options'))
            ->assertRedirect(route('password.confirm'));
    });

    it('are sent to the password confirmation screen when deleting', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $id = insertPasskey($user);

        $this->actingAs($user)
            ->delete(route('passkey.destroy', $id))
            ->assertRedirect(route('password.confirm'));

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });

    it('get 423 json when deleting through json', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $id = insertPasskey($user);

        $this->actingAs($user)->deleteJson(route('passkey.destroy', $id))->assertStatus(423);

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });

    it('cannot store a passkey', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Laptop'])
            ->assertStatus(423);

        expect(DB::table('passkeys')->count())->toBe(0);
    });
});

describe('registration options', function (): void {
    it('are returned as json for a confirmed user, bound to the APP_URL host', function (): void {
        /** @var TestCase $this */
        $response = $this->actingAs(User::factory()->create())
            ->withSession(passwordConfirmed())
            ->getJson(route('passkey.registration-options'))
            ->assertOk();

        $challenge = passkeyOptionsField($response, 'challenge');

        expect(passkeyOptionsField($response, 'rp.id'))->toBe(appUrlHost())
            ->and($challenge)->toBeString()
            ->and($challenge)->not->toBe('');
    });

    it('exclude credentials the user already registered', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        // 'AAAA' is base64url for three zero bytes, a valid credential id for the exclude list.
        insertPasskey($user, ['credential_id' => 'AAAA']);

        $response = $this->actingAs($user)
            ->withSession(passwordConfirmed())
            ->getJson(route('passkey.registration-options'))
            ->assertOk();

        expect(passkeyOptionsField($response, 'excludeCredentials'))->toHaveCount(1);
    });
});

describe('storing a passkey with invalid input', function (): void {
    afterEach(function (): void {
        expect(DB::table('passkeys')->count())->toBe(0);
    });

    it('rejects an empty body', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->withSession(passwordConfirmed())
            ->postJson(route('passkey.store'), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'credential']);
    });

    it('rejects a missing name', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->withSession(passwordConfirmed())
            ->postJson(route('passkey.store'), forgedPasskeyAssertion())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    });

    it('rejects an oversized name', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->withSession(passwordConfirmed())
            ->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => str_repeat('a', 256)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    });

    it('rejects a submission when no registration options were issued', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->withSession(passwordConfirmed())
            ->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Laptop'])
            ->assertStatus(422)
            ->assertJsonStructure(['errors']);
    });

    it('rejects a forged attestation after options were issued', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())->withSession(passwordConfirmed());

        $this->getJson(route('passkey.registration-options'))->assertOk();

        $this->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Laptop'])
            ->assertStatus(422)
            ->assertJsonStructure(['errors']);
    });
});

describe('deleting a passkey', function (): void {
    it('removes the user\'s own passkey and leaves the others alone', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $gone = insertPasskey($user);
        $kept = insertPasskey($user);

        $this->actingAs($user)
            ->withSession(passwordConfirmed())
            ->deleteJson(route('passkey.destroy', $gone))
            ->assertSuccessful();

        $this->assertDatabaseMissing('passkeys', ['id' => $gone]);
        $this->assertDatabaseHas('passkeys', ['id' => $kept]);
    });

    it('refuses to delete another user\'s passkey', function (): void {
        /** @var TestCase $this */
        $attacker = User::factory()->create();
        $victim = User::factory()->create();
        $victimPasskey = insertPasskey($victim);

        $response = $this->actingAs($attacker)
            ->withSession(passwordConfirmed())
            ->deleteJson(route('passkey.destroy', $victimPasskey));

        expect($response->getStatusCode())->toBeIn([403, 404]);
        $this->assertDatabaseHas('passkeys', ['id' => $victimPasskey, 'user_id' => $victim->id]);
    });

    it('answers 404 for a passkey that does not exist', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->withSession(passwordConfirmed())
            ->deleteJson(route('passkey.destroy', 999999))
            ->assertNotFound();
    });
});

describe('well-known passkey endpoints document', function (): void {
    it('is served as json to guests, pointing at the settings page', function (): void {
        /** @var TestCase $this */
        $this->getJson('/.well-known/passkey-endpoints')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson([
                'enroll' => route('settings.passkeys'),
                'manage' => route('settings.passkeys'),
            ]);
    });

    it('is served to signed-in users too', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->getJson('/.well-known/passkey-endpoints')
            ->assertOk()
            ->assertJsonStructure(['enroll', 'manage']);
    });

    it('is named well-known.passkeys and lives at the well-known path', function (): void {
        expect(route('well-known.passkeys', absolute: false))->toBe('/.well-known/passkey-endpoints');
    });

    it('only answers GET', function (): void {
        /** @var TestCase $this */
        $this->postJson('/.well-known/passkey-endpoints')->assertStatus(405);
    });
});
