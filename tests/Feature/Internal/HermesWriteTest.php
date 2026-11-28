<?php

declare(strict_types=1);

use App\Domain\Auth\Models\User;
use App\Domain\Content\Actions\CreateContentItem;
use App\Domain\Content\Enums\SourceOrigin;
use App\Domain\Content\Hermes\Actions\IssueHermesToken;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlan;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlanEntry;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentCampaign;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Models\ContentResearchRun;
use App\Domain\Content\Models\ContentResearchSource;
use App\Domain\Content\Models\ContentTheme;
use App\Domain\Content\Support\ContentPlan;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

/* Hermes phase 3a (ADR-0019 §5): research and weekly plan proposals, written as one person, never as content. */

beforeEach(function (): void {
    contentSetUp();
    config(['content.hermes.enabled' => true, 'content.hermes.max_tool_calls_per_run' => 50]);
    $this->writer = admin();
    $this->hermes = app(IssueHermesToken::class)('hermes-test', ['content:read', 'content:research', 'content:plan'], $this->writer)['plaintext'];
    $this->run = test()->withToken($this->hermes)->withHeader('Idempotency-Key', 'start')
        ->postJson('/api/internal/content/agent-runs', ['brand_code' => 'WEBWORKS', 'objective' => 'Minggu depan'])->json('data.agent_run_id');
});

/** @param  array<string, mixed>  $body */
function hermesWrite(string $tool, array $body, string $key = 'k-1', ?string $token = null): TestResponse
{
    return test()->withToken($token ?? test()->hermes)->withHeader('Idempotency-Key', $key)
        ->postJson("/api/internal/content/tools/{$tool}", ['brand_code' => 'WEBWORKS', 'agent_run_id' => test()->run, ...$body]);
}

/** @return array<string, mixed> */
function researchBody(array $sources = []): array
{
    return [
        'query' => 'tren website UMKM 2026',
        'summary' => 'Pemilik UMKM makin sering bertanya soal kecepatan website.',
        'sources' => $sources ?: [['url' => 'https://example.com/artikel?utm_source=x', 'title' => 'Website cepat untuk UMKM', 'summary' => 'Ringkasan.']],
    ];
}

function nextMonday(): CarbonImmutable
{
    return CarbonImmutable::now('Asia/Jakarta')->startOfWeek()->addWeek();
}

/** @param  array<int, array<string, mixed>>  $entries */
function planBody(array $entries = []): array
{
    $monday = nextMonday();

    return [
        'week_start' => $monday->toDateString(),
        'objective' => 'Edukasi kecepatan website',
        'strategy' => 'Tiga posting edukasi, satu promo.',
        'entries' => $entries ?: [
            ['planned_at' => $monday->setTime(10, 0)->toIso8601String(), 'idea' => "Kenapa website lambat merugikan\nBahas dampak ke penjualan.", 'topic' => 'Kecepatan', 'rationale' => 'Banyak ditanyakan.'],
            ['planned_at' => $monday->addDays(2)->setTime(10, 0)->toIso8601String(), 'idea' => '3 cara cek kecepatan website'],
        ],
    ];
}

it('refuses every write for a token without an active person, or without the ability', function (): void {
    $readOnly = app(IssueHermesToken::class)('read-only', ['content:read'])['plaintext'];
    $planner = app(IssueHermesToken::class)('planner', ['content:read', 'content:plan'], $actor = User::factory()->create())['plaintext'];
    $actor->update(['is_active' => false]);

    hermesWrite('submit_research', researchBody(), token: $readOnly)->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
    hermesWrite('submit_weekly_plan_draft', planBody(), token: $planner)->assertForbidden();
    hermesWrite('submit_research', researchBody(), token: $planner)->assertForbidden();

    expect(ContentResearchRun::query()->count())->toBe(0);
});

it('stores research once per key, as the person, without fetching anything', function (): void {
    $response = hermesWrite('submit_research', researchBody())->assertCreated()
        ->assertJsonPath('data.sources.0.url', 'https://example.com/artikel')
        ->assertJsonPath('data.sources.0.new', true);
    hermesWrite('submit_research', researchBody())->assertCreated()->assertJsonPath('meta.idempotentReplay', true)
        ->assertJsonPath('data.research_run_id', $response->json('data.research_run_id'));
    hermesWrite('submit_research', researchBody([['url' => 'https://lain.example/x', 'title' => 'Lain']]))->assertUnprocessable()->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');

    $run = ContentResearchRun::query()->sole();
    $source = ContentResearchSource::query()->sole();
    expect($run->provider)->toBe('hermes')
        ->and($run->requested_by_user_id)->toBe($this->writer->id)
        ->and($run->content_agent_run_id)->not->toBeNull()
        ->and($source->origin)->toBe(SourceOrigin::Hermes)
        ->and($source->added_by_user_id)->toBe($this->writer->id);
});

it('drops refused URLs with the reason and reuses a source the brand already has', function (): void {
    hermesWrite('submit_research', researchBody([['url' => 'https://example.com/artikel', 'title' => 'Judul pertama']]), 'k-a')->assertCreated();

    $response = hermesWrite('submit_research', researchBody([
        ['url' => 'https://www.example.com/artikel?utm_campaign=y', 'title' => 'Judul kedua'],
        ['url' => 'http://192.168.1.10/admin', 'title' => 'Internal'],
        ['url' => 'ftp://example.com/file', 'title' => 'FTP'],
    ]), 'k-b')->assertCreated();

    expect($response->json('data.sources'))->toHaveCount(1)
        ->and($response->json('data.sources.0.title'))->toBe('Judul pertama')
        ->and($response->json('data.sources.0.new'))->toBeFalse()
        ->and(array_column($response->json('data.dropped'), 'url'))->toBe(['http://192.168.1.10/admin', 'ftp://example.com/file'])
        ->and(ContentResearchSource::query()->count())->toBe(1);

    hermesWrite('submit_research', researchBody([['url' => 'http://localhost/x', 'title' => 'x']]), 'k-c')->assertUnprocessable();
});

it('writes a weekly plan as a proposal and never as content', function (): void {
    $before = ContentItem::query()->count();

    $response = hermesWrite('submit_weekly_plan_draft', planBody())->assertCreated()
        ->assertJsonPath('data.status', 'PROPOSED')
        ->assertJsonCount(2, 'data.entries');

    $plan = ContentWeeklyPlan::query()->with('entries')->sole();
    expect($plan->created_by_user_id)->toBe($this->writer->id)
        ->and($plan->entries->pluck('decision')->unique()->all())->toBe([ContentWeeklyPlanEntry::PENDING])
        ->and($response->json('data.plan_id'))->toBe($plan->public_id)
        ->and(ContentItem::query()->count())->toBe($before);
});

it('checks entries the way a person is checked', function (): void {
    $monday = nextMonday();
    ContentTheme::query()->create(['content_brand_id' => webworks()->id, 'name' => 'Lama', 'is_active' => false]);
    ContentCampaign::query()->create(['content_brand_id' => webworks()->id, 'name' => 'Promo', 'priority' => 'NORMAL', 'starts_on' => $monday->addDays(3), 'ends_on' => $monday->addDays(6)]);

    $response = hermesWrite('submit_weekly_plan_draft', planBody([
        ['planned_at' => $monday->subDay()->setTime(10, 0)->toIso8601String(), 'idea' => 'Di luar minggu'],
        ['planned_at' => $monday->setTime(10, 0)->toIso8601String(), 'idea' => 'Tema nonaktif', 'theme' => 'Lama'],
        ['planned_at' => $monday->setTime(10, 0)->toIso8601String(), 'idea' => 'Campaign belum jalan', 'campaign' => 'Promo'],
        ['planned_at' => $monday->setTime(10, 0)->toIso8601String(), 'idea' => 'Sumber asing', 'source_urls' => ['https://belum-dikirim.example/a']],
    ]))->assertUnprocessable();

    expect(array_keys($response->json('error.fields')))->toBe(['entries.0.planned_at', 'entries.1.theme', 'entries.2.campaign', 'entries.3.source_urls'])
        ->and(ContentWeeklyPlan::query()->count())->toBe(0);
    hermesWrite('submit_weekly_plan_draft', [...planBody(), 'week_start' => $monday->addDay()->toDateString()], 'k-2')->assertUnprocessable();
    // A topic must fit an item's topic (80), or accepting the entry could never succeed.
    hermesWrite('submit_weekly_plan_draft', planBody([['planned_at' => $monday->setTime(10, 0)->toIso8601String(), 'idea' => 'Topik kepanjangan', 'topic' => str_repeat('a', 81)]]), 'k-3')
        ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['entries.0.topic']]]);
});

it('warns about a repeated topic without blocking, and keeps one open proposal per week', function (): void {
    brandRules(['topic_repeat_days' => 14]);
    app(CreateContentItem::class)(webworks(), new ContentPlan('Posting lama', nextMonday()->subDays(2), topic: 'kecepatan'), admin());

    $response = hermesWrite('submit_weekly_plan_draft', planBody())->assertCreated();
    expect($response->json('data.entries.0.warnings.0'))->toContain('Posting lama');

    hermesWrite('submit_weekly_plan_draft', planBody(), 'k-2')->assertConflict()->assertJsonPath('error.code', 'PLAN_ALREADY_PROPOSED');
    expect(ContentWeeklyPlan::query()->count())->toBe(1);
});

it('links research sources to entries by URL', function (): void {
    hermesWrite('submit_research', researchBody(), 'k-r')->assertCreated();
    $monday = nextMonday();

    hermesWrite('submit_weekly_plan_draft', planBody([
        ['planned_at' => $monday->setTime(10, 0)->toIso8601String(), 'idea' => 'Dengan sumber', 'source_urls' => ['https://example.com/artikel?utm_medium=z']],
    ]))->assertCreated();

    expect(ContentWeeklyPlanEntry::query()->sole()->source_ids)->toBe([ContentResearchSource::query()->sole()->id]);
});

it('counts writes inside the run and refuses another brand', function (): void {
    ContentBrand::factory()->create(['code' => 'OTHER']);

    hermesWrite('submit_research', [...researchBody(), 'brand_code' => 'OTHER'])->assertForbidden()->assertJsonPath('error.code', 'RUN_BRAND_MISMATCH');
    hermesWrite('submit_research', researchBody(), 'k-ok')->assertCreated();
});
