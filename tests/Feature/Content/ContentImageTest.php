<?php

declare(strict_types=1);

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Content\Actions\RequestImageGeneration;
use App\Domain\Content\Actions\UseImageCandidate;
use App\Domain\Content\Contracts\BackgroundGenerator;
use App\Domain\Content\Contracts\ImageRenderer;
use App\Domain\Content\Enums\GenerationStatus;
use App\Domain\Content\Exceptions\ContentActionRefused;
use App\Domain\Content\Hermes\Support\HermesDraftPolicy;
use App\Domain\Content\Images\BrandKit;
use App\Domain\Content\Images\PostTemplates;
use App\Domain\Content\Images\TemplateText;
use App\Domain\Content\Models\ContentImageCandidate;
use App\Domain\Content\Models\ContentImageGeneration;
use App\Domain\Content\Models\ContentItem;
use App\Integrations\ContentImage\FakeBackgroundGenerator;
use App\Integrations\ContentImage\FakeImageRenderer;
use App\Integrations\ContentImage\KelontongBackgroundGenerator;
use App\Integrations\ContentImage\RsvgImageRenderer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

/* Post images (ADR-0022): an AI background inside a brand template; a person chooses a candidate. */

beforeEach(function (): void {
    contentSetUp();
    config(['content.images.renderer' => 'fake']);
    app()->forgetInstance(BackgroundGenerator::class);
});

function useFakeBackgrounds(): void
{
    config(['content.images.provider' => 'fake']);
    app()->forgetInstance(BackgroundGenerator::class);
}

/** @param  array<string, mixed>  $overrides */
function requestImages(ContentItem $item, string $template = 'sorotan', array $overrides = []): TestResponse
{
    return test()->actingAs(admin())->post("/content/items/{$item->public_id}/images", [
        'revision' => revisionId($item),
        'template' => $template,
        'text' => ['eyebrow' => 'Edukasi website', 'headline' => 'Kenapa UMKM butuh website sendiri?', 'subline' => 'Website tetap milik bisnismu.'],
        'visual_direction' => 'Meja kerja hangat dengan laptop.',
        'with_background' => true,
        ...$overrides,
    ]);
}

it('makes two candidates with an AI background, records the cost, and never touches the post', function (): void {
    useFakeBackgrounds();
    $item = draftItem();
    $before = $item->activeRevision?->asset?->checksum_sha256;

    requestImages($item)->assertSessionHas('success');

    $generation = ContentImageGeneration::query()->with('candidates')->sole();
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->candidates)->toHaveCount(2)
        ->and((float) $generation->billed_coins)->toBe(2.0)
        ->and($generation->cost_rupiah)->toBe(600)
        ->and($generation->prompt)->toContain('Meja kerja hangat')->toContain('no text')
        ->and($generation->candidates->every(fn (ContentImageCandidate $c): bool => $c->width === 1080 && $c->height === 1350))->toBeTrue()
        ->and($generation->candidates->every(fn (ContentImageCandidate $c): bool => Storage::disk($c->disk)->exists($c->path)))->toBeTrue()
        ->and($item->refresh()->activeRevision?->asset?->checksum_sha256)->toBe($before)
        ->and(AuditLog::query()->where('action', 'content.image_requested')->count())->toBe(1);
});

it('renders a template-only image with no provider configured', function (): void {
    $item = draftItem();

    requestImages($item, 'langkah', [
        'text' => ['eyebrow' => 'Cara kerja', 'headline' => 'Dari pilih template sampai tayang', 'points' => ['Pilih template', 'Konsultasi', 'Website tayang']],
        'with_background' => false,
    ])->assertSessionHas('success');

    $generation = ContentImageGeneration::query()->sole();
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->with_background)->toBeFalse()
        ->and($generation->provider)->toBe('template')
        ->and($generation->cost_rupiah)->toBe(0)
        ->and($generation->candidates()->count())->toBe(1);
});

it('refuses an AI background without a provider, but still offers template-only images', function (): void {
    $item = draftItem();

    requestImages($item)->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'CONTENT_IMAGE_PROVIDER'));

    $images = contentPage("/content/items/{$item->public_id}")['images'];
    expect($images['unavailableReason'])->toBeNull()
        ->and($images['backgroundUnavailableReason'])->toContain('CONTENT_IMAGE_PROVIDER')
        ->and(array_column($images['templates'], 'code'))->toBe(['sorotan', 'gelap', 'langkah', 'ajakan'])
        ->and(ContentImageGeneration::query()->count())->toBe(0);
});

it('refuses words that do not fit, a CTA outside the brand list, and a non-Draft item', function (): void {
    useFakeBackgrounds();
    brandRules(['allowed_ctas' => ['Lihat Paket & Harga']]);
    $item = draftItem();

    requestImages($item, 'sorotan', ['text' => ['eyebrow' => 'Edukasi', 'headline' => trim(str_repeat('MMMMMMMMMM ', 5))]])
        ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'Judul'));
    requestImages($item, 'ajakan', ['text' => ['eyebrow' => 'Promo', 'headline' => 'Pilih paket', 'cta' => 'Beli sekarang juga'], 'with_background' => false])
        ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'CTA'));
    expect(ContentImageGeneration::query()->count())->toBe(0);

    $ready = readyItem();
    requestImages($ready)->assertSessionHas('error', 'Gambar hanya dibuat untuk konten berstatus Draft.');
});

it('refuses a request the monthly budget cannot cover', function (): void {
    useFakeBackgrounds();
    config(['content.images.monthly_budget_rupiah' => 500]);

    requestImages(draftItem())->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'Anggaran gambar AI'));
    expect(ContentImageGeneration::query()->count())->toBe(0);
});

it('escapes every word into the SVG, so text can never become markup', function (): void {
    $template = app(PostTemplates::class)->find('sorotan');
    $text = TemplateText::from($template, ['eyebrow' => 'A&B', 'headline' => '<script>x</script> "Q"'], []);

    $svg = $template->compose(BrandKit::for(webworks()), $text, null);

    expect($svg)->not->toContain('<script>')->toContain('&lt;script&gt;')->toContain('A&amp;B')
        ->and(simplexml_load_string($svg))->not->toBeFalse();
});

it('saves a chosen candidate as the post image like an upload, and Hermes is out afterwards', function (): void {
    useFakeBackgrounds();
    $item = draftItem();
    requestImages($item);
    $candidate = ContentImageCandidate::query()->where('position', 2)->sole();

    test()->actingAs(admin())->post("/content/image-candidates/{$candidate->public_id}/use", ['revision' => revisionId($item)])->assertSessionHas('success');

    expect($item->refresh()->activeRevision?->asset?->checksum_sha256)->toBe($candidate->checksum_sha256)
        ->and($candidate->refresh()->chosen_at)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'content.image_chosen')->count())->toBe(1)
        ->and(app(HermesDraftPolicy::class)->takenOver($item))->toBeTrue();
});

it('refuses a stale revision when choosing', function (): void {
    useFakeBackgrounds();
    $item = draftItem();
    $old = revisionId($item);
    requestImages($item);

    expect(fn () => app(UseImageCandidate::class)(ContentImageCandidate::query()->firstOrFail(), '01ARZ3NDEKTSV4RRFFQ69G5FAV', admin()))
        ->toThrow(ContentActionRefused::class)
        ->and($old)->toBe(revisionId($item));
});

it('closes a request the worker never finished, so the item is not blocked', function (): void {
    useFakeBackgrounds();
    $item = draftItem();
    requestImages($item);
    ContentImageGeneration::query()->update(['status' => GenerationStatus::Running, 'created_at' => now()->subMinutes(RequestImageGeneration::STALE_MINUTES + 1)]);

    requestImages($item)->assertSessionHas('success');

    expect(ContentImageGeneration::query()->oldest('id')->first()?->error_code)->toBe('stalled')
        ->and(ContentImageGeneration::query()->count())->toBe(2);
});

it('calls KelontongAI with one image per call, the idempotency key, and follows a 202', function (): void {
    config(['content.images.provider' => 'kelontong', 'content.images.api_key' => 'test-key', 'content.images.ratio' => '2:3']);
    app()->forgetInstance(BackgroundGenerator::class);
    Sleep::fake();
    $jpeg = base64_encode((new FakeBackgroundGenerator)->generate('x', 'k')->bytes);
    Http::fake([
        'api.kelontongai.id/v1/images/generations' => Http::response(['request_id' => 'req-1'], 202, ['Retry-After' => '3']),
        'api.kelontongai.id/v1/images/generations/req-1' => Http::response(['request_id' => 'req-1', 'billed_coins' => 1, 'data' => [['b64_json' => $jpeg]]]),
    ]);

    $result = app(KelontongBackgroundGenerator::class)->generate('A calm desk, no text', 'img-01-1');

    expect($result->requestId)->toBe('req-1')->and($result->billedCoins)->toBe(1.0)->and($result->bytes)->not->toBe('');
    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && $r->hasHeader('Idempotency-Key', 'img-01-1') && $r->hasHeader('Authorization', 'Bearer test-key')
        && $r['n'] === 1 && $r['response_format'] === 'b64_json' && $r['stream'] === false && $r['ratio'] === '2:3' && $r['model'] === 'gpt-image-2.5');
    Sleep::assertSlept(fn ($duration): bool => (int) $duration->totalSeconds === 3);
});

it('fails a request when the provider refuses the key, without a candidate or a charge', function (): void {
    config(['content.images.provider' => 'kelontong', 'content.images.api_key' => 'bad']);
    app()->forgetInstance(BackgroundGenerator::class);
    Http::fake(['*' => Http::response(['error' => ['message' => 'invalid key']], 401)]);

    requestImages(draftItem());

    $generation = ContentImageGeneration::query()->sole();
    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->error_code)->toBe('auth')
        ->and($generation->cost_rupiah)->toBe(0)
        ->and($generation->candidates()->count())->toBe(0);
});

it('renders every template to a valid 1080x1350 PNG with librsvg', function (): void {
    $kit = BrandKit::for(webworks());
    $renderer = app(RsvgImageRenderer::class);
    $inputs = [
        'sorotan' => ['eyebrow' => 'Edukasi', 'headline' => 'Kenapa UMKM butuh website sendiri?', 'subline' => 'Website tetap milik bisnismu.'],
        'gelap' => ['eyebrow' => 'Tahukah kamu?', 'headline' => 'Domain & hosting', 'emphasis' => 'sudah termasuk.'],
        'langkah' => ['eyebrow' => 'Cara kerja', 'headline' => 'Tiga langkah', 'points' => ['Pilih', 'Konsultasi', 'Tayang']],
        'ajakan' => ['eyebrow' => 'Paket', 'headline' => 'Pilih paket website', 'cta' => 'Lihat Paket & Harga'],
    ];
    foreach (app(PostTemplates::class)->all() as $template) {
        $png = $renderer->render($template->compose($kit, TemplateText::from($template, $inputs[$template->code()], []), null), $kit->fontDirectory());
        $size = getimagesizefromstring($png);
        expect($size[0] ?? null)->toBe(1080)->and($size[1] ?? null)->toBe(1350);
    }
})->skip(fn (): bool => trim((string) shell_exec('command -v rsvg-convert')) === '', 'librsvg (rsvg-convert) is not installed here; CI installs it');

it('keeps the fake renderer for tests and the real one by default', function (): void {
    config(['content.images.renderer' => 'fake']);
    expect(app(ImageRenderer::class))->toBeInstanceOf(FakeImageRenderer::class);
    config(['content.images.renderer' => 'rsvg']);
    expect(app(ImageRenderer::class))->toBeInstanceOf(RsvgImageRenderer::class);
});
