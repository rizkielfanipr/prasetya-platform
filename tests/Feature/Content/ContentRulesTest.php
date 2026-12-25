<?php

declare(strict_types=1);

use App\Domain\Content\Actions\AddContentFact;
use App\Domain\Content\Actions\CreateContentItem;
use App\Domain\Content\Actions\SaveBrandKnowledge;
use App\Domain\Content\Actions\SaveCampaign;
use App\Domain\Content\Actions\SaveContentRevision;
use App\Domain\Content\Actions\UpdateContentDetails;
use App\Domain\Content\Enums\CampaignPriority;
use App\Domain\Content\Enums\ContentStatus;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Models\ContentTheme;
use App\Domain\Content\Support\ContentPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/* ADR-0011, phase 2: the same content always gets the same findings from the stored brand rules, with no AI. */

beforeEach(fn () => contentSetUp());

function withCaption(ContentItem $item, array $fields): ContentItem
{
    app(SaveContentRevision::class)($item, revisionId($item), $fields, null, admin());

    return $item->refresh();
}

it('says the rules are missing until a brand has them', function (): void {
    expect(findingCodes(draftItem()))->toBe(['no_profile']);
});

it('finds forbidden words and claims in public text only, as whole words', function (): void {
    brandRules(['forbidden_terms' => ['murah'], 'forbidden_claims' => ['dijamin ranking 1']]);
    $item = draftItem();

    expect(findingCodes(withCaption($item, ['caption' => 'Website Murah!', 'brief' => 'murah sekali'])))->toBe(['forbidden_term'])
        ->and(findingCodes(withCaption($item, ['caption' => 'Dimurahkan? Tidak.'])))->toBe([])
        ->and(findingCodes(withCaption($item, ['caption' => 'Website dijamin  ranking 1 di Google'])))->toBe(['forbidden_claim'])
        ->and(findingCodes(withCaption($item, ['caption' => 'Rapi.', 'alt_text' => 'Kartu murah'])))->toBe(['forbidden_term']);
});

it('checks caption length and hashtags against the brand limits', function (): void {
    brandRules(['caption_min_length' => 20, 'caption_max_length' => 40, 'hashtag_min' => 2, 'hashtag_max' => 3, 'required_hashtags' => ['#PrasetyaWebworks'], 'forbidden_hashtags' => ['spam']]);
    $item = draftItem();

    expect(findingCodes(withCaption($item, ['caption' => 'Pendek', 'hashtags' => '#prasetyawebworks #umkm'])))->toBe(['caption_too_short'])
        ->and(findingCodes(withCaption($item, ['caption' => str_repeat('a', 41), 'hashtags' => '#prasetyawebworks #umkm'])))->toBe(['caption_too_long'])
        ->and(findingCodes(withCaption($item, ['caption' => 'Website rapi untuk bisnis Anda.', 'hashtags' => '#a #b #c #spam'])))->toBe(['too_many_hashtags', 'forbidden_hashtag', 'missing_hashtags']);
});

it('asks for an approved call to action when the brand has some', function (): void {
    brandRules(['allowed_ctas' => ['Hubungi kami lewat DM']]);
    $item = draftItem();

    expect(findingCodes(withCaption($item, ['caption' => 'Website rapi.'])))->toBe(['no_cta'])
        ->and(findingCodes(withCaption($item, ['caption' => 'Website rapi. Hubungi kami lewat DM.'])))->toBe([]);
});

it('accepts prices and percentages only when the current Brand Knowledge states them', function (): void {
    brandRules(['voice' => 'Ramah']);
    $item = draftItem();
    app(SaveBrandKnowledge::class)(webworks(), "## Harga\nLanding page mulai Rp 1.500.000.", admin());

    expect(findingCodes(withCaption($item, ['caption' => 'Landing page mulai Rp1.500.000.'])))->toBe([])
        ->and(findingCodes(withCaption($item, ['caption' => 'Landing page mulai Rp 999.000'])))->toBe(['unapproved_price'])
        ->and(findingCodes(withCaption($item, ['caption' => 'Diskon 20% untuk Anda'])))->toBe(['unapproved_number']);

    // A price changed in the document no longer backs the old one.
    app(SaveBrandKnowledge::class)(webworks(), "## Harga\nLanding page mulai Rp 1.750.000.", admin());
    expect(findingCodes(withCaption($item, ['caption' => 'Landing page mulai Rp 1.500.000'])))->toBe(['unapproved_price']);
});

it('no longer lets a structured fact back a claim (ADR-0017)', function (): void {
    brandRules(['voice' => 'Ramah']);
    app(AddContentFact::class)(webworks(), null, 'Diskon 20% dan gratis domain senilai Rp 150.000', 'Daftar harga', null, admin());

    $item = withCaption(draftItem(), ['caption' => 'Diskon 20% dan gratis domain Rp 150.000']);
    expect(findingCodes($item))->toBe(['unapproved_number', 'unapproved_price']); // In the order they appear.
});

it('warns about campaign periods, inactive plans, and repeated topics', function (): void {
    brandRules(['topic_repeat_days' => 14]);
    $campaign = app(SaveCampaign::class)(webworks(), null, 'Desember', null, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'), CampaignPriority::Normal, true, admin());
    $theme = ContentTheme::query()->create(['content_brand_id' => webworks()->id, 'name' => 'Edukasi']);

    $first = app(CreateContentItem::class)(webworks(), new ContentPlan('SEO dasar', CarbonImmutable::parse('2026-11-10T03:00:00Z'), topic: 'SEO'), admin());
    // Created inside the campaign, then moved outside it: an existing item keeps a warning, never a refusal.
    $second = app(CreateContentItem::class)(webworks(), new ContentPlan('SEO lanjutan', CarbonImmutable::parse('2026-12-05T03:00:00Z'), $theme, $campaign, ' seo '), admin());
    app(UpdateContentDetails::class)($second, new ContentPlan('SEO lanjutan', CarbonImmutable::parse('2026-11-20T03:00:00Z'), $theme, $campaign, ' seo '), admin());
    $theme->update(['is_active' => false]);

    expect(findingCodes($second))->toBe(['topic_repeated', 'inactive_theme', 'outside_campaign'])
        ->and(findingCodes($first))->toBe(['topic_repeated']);
});

it('blocks Ready on errors, allows it with warnings, and records the rules version', function (): void {
    brandRules(['forbidden_terms' => ['murah'], 'allowed_ctas' => ['DM kami']]);
    $writer = admin();
    $item = withCaption(draftItem($writer), ['caption' => 'Website murah']);

    $this->actingAs($writer)->post("/content/items/{$item->public_id}/ready", ['revision' => revisionId($item)])
        ->assertSessionHas('error', 'Perbaiki 1 pelanggaran aturan brand sebelum menandai siap posting.');
    expect(contentPage("/content/items/{$item->public_id}", $writer))
        ->toMatchArray(['brandRulesVersion' => 1])
        ->and(collect(contentPage("/content/items/{$item->public_id}", $writer)['findings'])->pluck('severity')->all())->toBe(['ERROR', 'WARNING']);

    withCaption($item, ['caption' => 'Website rapi untuk usaha Anda']); // Still no CTA: a warning only.
    $this->post("/content/items/{$item->public_id}/ready", ['revision' => revisionId($item)])->assertSessionHas('success');

    expect($item->refresh()->status)->toBe(ContentStatus::Ready)
        ->and($item->activeRevision?->brand_profile_id)->toBe(webworks()->refresh()->current_profile_id);

    // Rules changing later never rewrite which version the Ready revision met.
    brandRules(['forbidden_terms' => ['usaha']], 'Lebih ketat');
    expect($item->activeRevision?->refresh()->brandProfile?->version)->toBe(1);
});

it('saves an edit of Ready content that breaks a brand rule as a Draft, which cannot be Ready until fixed', function (): void {
    brandRules(['forbidden_terms' => ['murah']]);
    $item = readyItem();

    $this->actingAs(admin())->put("/content/items/{$item->public_id}", ['revision' => revisionId($item), 'caption' => 'Sekarang murah'])->assertSessionHas('success');
    expect($item->refresh()->status)->toBe(ContentStatus::Draft);

    $this->post("/content/items/{$item->public_id}/ready", ['revision' => revisionId($item)])
        ->assertSessionHas('error', 'Perbaiki 1 pelanggaran aturan brand sebelum menandai siap posting.');
    expect($item->refresh()->status)->toBe(ContentStatus::Draft);
});

it('plans an item with a theme, campaign, and topic of its own brand only', function (): void {
    $theme = ContentTheme::query()->create(['content_brand_id' => webworks()->id, 'name' => 'Edukasi']);
    $foreign = ContentTheme::query()->create(['content_brand_id' => ContentBrand::factory()->create()->id, 'name' => 'Lain']);
    $item = draftItem();
    $uri = "/content/items/{$item->public_id}/details";

    $this->actingAs(admin())->put($uri, ['title' => 'Judul', 'planned_at' => '2026-11-12T10:00', 'theme' => $foreign->public_id])->assertSessionHas('error', 'Tema ini milik brand lain.');
    $this->put($uri, ['title' => 'Judul', 'planned_at' => '2026-11-12T10:00', 'theme' => $theme->public_id, 'topic' => 'SEO'])->assertSessionHas('success');

    expect($item->refresh()->content_theme_id)->toBe($theme->id)->and($item->topic)->toBe('SEO');

    $theme->update(['is_active' => false]);
    $this->put($uri, ['title' => 'Judul baru', 'planned_at' => '2026-11-12T10:00', 'theme' => $theme->public_id, 'topic' => 'SEO'])->assertSessionHas('success');
    expect($item->refresh()->title)->toBe('Judul baru');
});

it('shows the week\'s theme composition and filters by theme', function (): void {
    $edukasi = ContentTheme::query()->create(['content_brand_id' => webworks()->id, 'name' => 'Edukasi']);
    ContentTheme::query()->create(['content_brand_id' => webworks()->id, 'name' => 'Promo']);
    foreach (['2026-11-10', '2026-11-11'] as $day) {
        app(CreateContentItem::class)(webworks(), new ContentPlan("Edukasi {$day}", CarbonImmutable::parse("{$day}T03:00:00Z"), $edukasi), admin());
    }
    app(CreateContentItem::class)(webworks(), new ContentPlan('Tanpa tema', CarbonImmutable::parse('2026-11-12T03:00:00Z')), admin());

    $props = contentPage('/content/calendar?month=2026-11');
    $composition = $props['month']['composition'][0];
    $monthItems = static fn (string $query): Collection => collect(contentPage("/content/calendar?{$query}")['month']['weeks'])
        ->flatMap(fn (array $week): array => $week)
        ->flatMap(fn (array $day): array => $day['items']);

    expect($composition['total'])->toBe(3)
        ->and($composition['unassigned'])->toBe(1)
        ->and(collect($composition['themes'])->pluck('count', 'name')->all())->toBe(['Edukasi' => 2, 'Promo' => 0])
        ->and($composition['themes'][0])->not->toHaveKey('targetShare')
        ->and($monthItems("month=2026-11&theme={$edukasi->public_id}"))->toHaveCount(2)
        ->and(contentPage("/content/calendar?view=list&theme={$edukasi->public_id}")['list']['meta']['total'])->toBe(2);
});

it('adds a theme by name from the plan, reusing one that already has the name (ADR-0017, ADR-0018)', function (): void {
    $item = draftItem();
    $uri = "/content/items/{$item->public_id}/details";

    $this->actingAs(admin())->put($uri, ['title' => 'Judul', 'planned_at' => '2026-11-12T10:00', 'new_theme' => 'Di balik layar'])->assertSessionHas('success');
    $theme = ContentTheme::query()->sole();
    expect($item->refresh()->content_theme_id)->toBe($theme->id)->and($theme->is_active)->toBeTrue();

    $this->put($uri, ['title' => 'Judul', 'planned_at' => '2026-11-12T10:00', 'new_theme' => 'di balik LAYAR'])->assertSessionHas('success');
    expect(ContentTheme::query()->count())->toBe(1);

    $this->put($uri, ['title' => 'Judul', 'planned_at' => '2026-11-12T10:00', 'new_theme' => 'X', 'theme' => $theme->public_id])->assertSessionHasErrors('new_theme');
});
