<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passkeys\Support\WebAuthn;
use Symfony\Component\Uid\Uuid;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;

/*
 * Shared fixtures for the passkey suites (tests/Feature/Passkeys). Loaded with require_once from
 * each file so a single file can run on its own.
 *
 * Passkeys are written straight into the `passkeys` table, whose shape the Contract defines
 * (id, user_id, name, credential_id unique, credential json, last_used_at, timestamps), so no
 * fixture depends on the laravel/passkeys model or factory.
 */

/**
 * The JSON a real stored passkey holds in `credential`: a webauthn-lib CredentialRecord (id, type,
 * COSE public key, user handle, counter, ...) serialized the way the package stores it. The key is a
 * freshly generated ES256 key whose private half is thrown away, so nothing can sign for it.
 */
function credentialRecordJson(string $credentialId, int $userId): string
{
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $ec = openssl_pkey_get_details($key)['ec'];

    // COSE_Key as CBOR: {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x, -3: y}
    $cose = hex2bin('a5010203262001215820').str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)
        .hex2bin('225820').str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);

    $rawId = base64_decode(strtr($credentialId, '-_', '+/').str_repeat('=', (4 - strlen($credentialId) % 4) % 4), true);

    return WebAuthn::toJson(new CredentialRecord(
        publicKeyCredentialId: $rawId === false ? $credentialId : $rawId,
        type: 'public-key',
        transports: [],
        attestationType: 'none',
        trustPath: new EmptyTrustPath,
        aaguid: Uuid::fromString('00000000-0000-0000-0000-000000000000'),
        credentialPublicKey: $cose,
        userHandle: (string) $userId,
        counter: 0,
    ));
}

/**
 * @param  array<string, mixed>  $overrides
 * @return int the new passkey id
 */
function insertPasskey(User $user, array $overrides = []): int
{
    $credentialId = (string) ($overrides['credential_id'] ?? Str::random(43));

    $row = array_merge([
        'user_id' => $user->id,
        'name' => 'Passkey '.Str::random(8),
        'credential_id' => $credentialId,
        'credential' => credentialRecordJson($credentialId, $user->id),
        'last_used_at' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);

    return (int) DB::table('passkeys')->insertGetId($row);
}

function base64UrlEncode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

/**
 * A structurally valid but cryptographically forged WebAuthn assertion body.
 *
 * @return array<string, mixed>
 */
function forgedPasskeyAssertion(?string $credentialId = null): array
{
    $credentialId ??= base64UrlEncode(random_bytes(32));

    return [
        'credential' => [
            'id' => $credentialId,
            'rawId' => $credentialId,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => base64UrlEncode('{"type":"webauthn.get","challenge":"AAAA","origin":"https://evil.example.test"}'),
                'authenticatorData' => base64UrlEncode(str_repeat("\0", 37)),
                'signature' => base64UrlEncode('not-a-real-signature'),
                'userHandle' => null,
            ],
        ],
    ];
}

/** @return array<string, int> session state of a user who just confirmed their password */
function passwordConfirmed(): array
{
    return ['auth.password_confirmed_at' => time()];
}

/** The APP_URL host the Contract binds the relying party id to. */
function appUrlHost(): string
{
    return (string) parse_url((string) config('app.url'), PHP_URL_HOST);
}

/**
 * Reads one field of the WebAuthn options JSON. The Contract does not say whether the options sit
 * under an "options" key or at the top level, so both shapes are accepted.
 *
 * @param  TestResponse<Response>  $response
 */
function passkeyOptionsField(TestResponse $response, string $path): mixed
{
    return $response->json("options.{$path}") ?? $response->json($path);
}

/**
 * Whether the rendered HTML mentions a URL, either verbatim or JSON-escaped (inside an
 * x-data / data attribute) or HTML-escaped.
 */
function htmlMentionsUrl(string $html, string $url): bool
{
    $candidates = [
        $url,
        str_replace('/', '\/', $url),
        e($url),
        e(str_replace('/', '\/', $url)),
        parse_url($url, PHP_URL_PATH) ?: $url,
    ];

    return array_any($candidates, fn (string $candidate): bool => str_contains($html, $candidate));
}
