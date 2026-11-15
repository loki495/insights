<?php

declare(strict_types=1);

use App\Http\Middleware\ResolveDemoDatabase;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__.'/../../Support/Passkeys.php';

/**
 * Intent: demo mode (config app.demo_mode) shares one seeded login and allows no account changes, so
 * every passkey surface disappears: the login page hides the passkey button, the settings navigation
 * hides the Passkeys item, and every passkey route plus settings/passkeys answers 404. With demo mode
 * off the same surfaces are present (the contrast keeps the demo assertions honest).
 *
 * The demo database template is an empty sqlite file: the 404 happens before any query, so no
 * migrated template is needed. Demo mode swaps database.default, which afterEach restores.
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite();

    $this->tempDir = sys_get_temp_dir().'/insights-passkey-demo-test-'.uniqid();
    mkdir($this->tempDir, recursive: true);
    $this->templatePath = "{$this->tempDir}/template.sqlite";
    touch($this->templatePath);
    $this->storagePath = "{$this->tempDir}/demo-dbs";
    $this->originalDefaultConnection = config('database.default');

    config([
        'app.demo_mode' => true,
        'app.demo_db_template_path' => $this->templatePath,
        'app.demo_db_storage_path' => $this->storagePath,
    ]);
});

afterEach(function (): void {
    config([
        'app.demo_mode' => false,
        'database.default' => $this->originalDefaultConnection,
    ]);
    DB::purge(ResolveDemoDatabase::CONNECTION_NAME);

    array_map(unlink(...), glob("{$this->storagePath}/*") ?: []);
    @rmdir($this->storagePath);
    @unlink($this->templatePath);
    @rmdir($this->tempDir);
});

describe('in demo mode', function (): void {
    it('hides the passkey button on the login page', function (): void {
        /** @var TestCase $this */
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Log in')
            ->assertDontSee('Sign in with a passkey');
    });

    it('hides Passkeys from the settings navigation', function (): void {
        /** @var TestCase $this */
        $this->blade('<x-settings.layout heading="Heading">body</x-settings.layout>')
            ->assertSee('Profile')
            ->assertSee('Appearance')
            ->assertDontSee('Passkeys');
    });

    it('answers 404 on the guest passkey routes', function (): void {
        /** @var TestCase $this */
        $this->getJson(route('passkey.login-options'))->assertNotFound();
        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())->assertNotFound();

        $this->assertGuest();
    });

    it('answers 404 on the management routes and the settings page, even for a confirmed user', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())->withSession(passwordConfirmed());

        $this->getJson(route('passkey.registration-options'))->assertNotFound();
        $this->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Laptop'])->assertNotFound();
        $this->deleteJson(route('passkey.destroy', 1))->assertNotFound();
        $this->get(route('settings.passkeys'))->assertNotFound();
    });
});

describe('with demo mode off', function (): void {
    beforeEach(function (): void {
        config(['app.demo_mode' => false]);
    });

    it('shows the passkey button on the login page', function (): void {
        /** @var TestCase $this */
        $this->get(route('login'))->assertOk()->assertSee('Sign in with a passkey');
    });

    it('shows Passkeys in the settings navigation', function (): void {
        /** @var TestCase $this */
        $this->blade('<x-settings.layout heading="Heading">body</x-settings.layout>')->assertSee('Passkeys');
    });

    it('serves the passkey routes', function (): void {
        /** @var TestCase $this */
        $this->getJson(route('passkey.login-options'))->assertOk();
        $this->actingAs(User::factory()->create())
            ->withSession(passwordConfirmed())
            ->get(route('settings.passkeys'))
            ->assertOk();
    });
});
