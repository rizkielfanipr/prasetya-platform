<?php

declare(strict_types=1);

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Auth\Models\User;
use App\Domain\Content\Exceptions\ContentActionRefused;
use App\Domain\Content\Hermes\Actions\IssueHermesToken;
use App\Domain\Content\Hermes\Models\HermesServiceToken;
use App\Domain\Content\Models\ContentBrand;

/* Hermes internal tool API, phase 1 (ADR-0019): read-only, default-off, one brand per call. */

const HERMES_PROFILE = '/api/internal/content/tools/get_brand_profile';
const HERMES_RULES = '/api/internal/content/tools/get_content_rules';

beforeEach(function (): void {
    contentSetUp();
    config(['content.hermes.enabled' => true]);
});

/** @param list<string> $abilities */
function hermesToken(array $abilities = ['content:read']): string
{
    // A write ability needs a person to write as (ADR-0019 §5).
    $actor = array_diff($abilities, ['content:read']) === [] ? null : admin();

    return app(IssueHermesToken::class)('hermes-test', $abilities, $actor)['plaintext'];
}

it('is a 404 on every tool while the flag is off', function (string $uri): void {
    config(['content.hermes.enabled' => false]);

    test()->withToken(hermesToken())->postJson($uri, ['brand_code' => 'WEBWORKS'])
        ->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
})->with([HERMES_PROFILE, HERMES_RULES]);

it('refuses a missing, malformed, tampered, or revoked token with 401', function (Closure $token): void {
    test()->withHeaders(array_filter(['Authorization' => $token()]))->postJson(HERMES_PROFILE, ['brand_code' => 'WEBWORKS'])
        ->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
})->with([
    'missing' => fn () => null,
    'malformed' => fn () => 'Bearer not-a-token',
    'tampered' => fn () => 'Bearer '.hermesToken().'x',
    'revoked' => function (): string {
        $plaintext = hermesToken();
        test()->artisan('hermes:token', ['--revoke' => explode('.', $plaintext)[0]])->assertSuccessful();

        return 'Bearer '.$plaintext;
    },
]);

it('refuses a token without content:read with 403', function (): void {
    test()->withToken(hermesToken(['content:draft']))->postJson(HERMES_RULES, ['brand_code' => 'WEBWORKS'])
        ->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
});

it('returns one brand profile without secrets and records the token use', function (): void {
    ContentBrand::factory()->create(['code' => 'OTHER', 'name' => 'Brand Lain']);
    $plaintext = hermesToken();

    $response = test()->withToken($plaintext)->postJson(HERMES_PROFILE, ['brand_code' => 'WEBWORKS'])->assertOk();

    expect($response->json('data.brand'))->toBe(['code' => 'WEBWORKS', 'name' => 'Prasetya Webworks'])
        ->and(array_keys($response->json('data')))->toBe(['brand', 'profile_version', 'audience', 'voice', 'visual_guidance', 'knowledge', 'themes'])
        ->and($response->getContent())->not->toContain('Brand Lain')->not->toContain('api_key')->not->toContain($plaintext)
        ->and(HermesServiceToken::query()->sole()->last_used_at)->not->toBeNull();
});

it('returns the current content rules of one brand', function (): void {
    $profile = brandRules(['forbidden_terms' => ['termurah'], 'caption_max_length' => 300]);

    test()->withToken(hermesToken())->postJson(HERMES_RULES, ['brand_code' => 'WEBWORKS'])
        ->assertOk()
        ->assertJsonPath('data.brand_code', 'WEBWORKS')
        ->assertJsonPath('data.version', $profile->version)
        ->assertJsonPath('data.forbidden_terms', ['termurah'])
        ->assertJsonPath('data.caption_max_length', 300);
});

it('is a 404 for an unknown or inactive brand and a 422 without a brand code', function (): void {
    ContentBrand::factory()->create(['code' => 'SLEEPING', 'is_active' => false]);
    $token = hermesToken();

    test()->withToken($token)->postJson(HERMES_RULES, ['brand_code' => 'NOPE'])->assertNotFound();
    test()->withToken($token)->postJson(HERMES_PROFILE, ['brand_code' => 'SLEEPING'])->assertNotFound();
    test()->withToken($token)->postJson(HERMES_PROFILE, [])->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('mints a token once from the command line and stores only its hash', function (): void {
    test()->artisan('hermes:token', ['name' => 'hermes-local-macos', '--abilities' => 'content:read,content:draft', '--actor' => admin()->username])
        ->expectsOutputToContain('tidak akan ditampilkan lagi')
        ->assertSuccessful();

    $token = HermesServiceToken::query()->sole();
    $audit = json_encode(AuditLog::query()->where('action', 'hermes_token.issued')->sole()->getAttributes());

    expect($token->abilities)->toBe(['content:read', 'content:draft'])
        ->and(strlen($token->token_hash))->toBe(64)
        ->and($audit)->not->toContain($token->token_hash);
});

it('refuses an ability outside the allowed set', function (): void {
    expect(fn () => app(IssueHermesToken::class)('hermes-test', ['content:read', 'content:publish']))
        ->toThrow(ContentActionRefused::class, 'content:publish');

    test()->artisan('hermes:token x --abilities=content:publish')->assertFailed();
    expect(HermesServiceToken::query()->count())->toBe(0);
});

it('refuses a write ability without an active person to write as', function (): void {
    test()->artisan('hermes:token x --abilities=content:read,content:plan')->expectsOutputToContain('butuh --actor')->assertFailed();
    test()->artisan('hermes:token', ['name' => 'x', '--abilities' => 'content:plan', '--actor' => 'tidak-ada'])->assertFailed();
    test()->artisan('hermes:token', ['name' => 'x', '--abilities' => 'content:plan', '--actor' => User::factory()->create(['is_active' => false])->username])->assertFailed();

    expect(HermesServiceToken::query()->count())->toBe(0);
});
