<?php

declare(strict_types=1);

use App\Domain\Content\Actions\AcceptPlanEntry;
use App\Domain\Content\Actions\MarkContentReady;
use App\Domain\Content\Actions\SaveContentRevision;
use App\Domain\Content\Enums\ContentStatus;
use App\Domain\Content\Hermes\Actions\IssueHermesToken;
use App\Domain\Content\Hermes\Actions\StartAgentRun;
use App\Domain\Content\Hermes\Actions\SubmitWeeklyPlan;
use App\Domain\Content\Hermes\Models\ContentAgentRun;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Models\ContentRevision;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

/* Hermes phase 3b (ADR-0019 §5): copy as revision N+1 on accepted Hermes items, with a hand-off once a person writes. */

beforeEach(function (): void {
    contentSetUp();
    config(['content.hermes.enabled' => true, 'content.hermes.max_tool_calls_per_run' => 50]);
    $this->writer = admin();
    $issued = app(IssueHermesToken::class)('hermes-test', ['content:read', 'content:plan', 'content:draft'], $this->writer);
    $this->hermes = $issued['plaintext'];
    $run = app(StartAgentRun::class)($issued['token'], 'WEBWORKS', 'Isi draft');
    $this->run = $run->public_id;
    $monday = CarbonImmutable::now('Asia/Jakarta')->startOfWeek()->addWeek();
    $plan = app(SubmitWeeklyPlan::class)($run, webworks(), $this->writer, $monday, 'Edukasi', 'Strategi.', [], [
        ['planned_at' => $monday->setTime(10, 0)->toIso8601String(), 'idea' => "Kenapa website lambat merugikan\nBahas penjualan."],
    ]);
    $this->item = app(AcceptPlanEntry::class)($plan->entries()->sole(), admin());
});

function itemDraft(?ContentItem $item = null): TestResponse
{
    return test()->withToken(test()->hermes)->postJson('/api/internal/content/tools/get_item_draft', [
        'brand_code' => 'WEBWORKS', 'agent_run_id' => test()->run, 'item_id' => ($item ?? test()->item)->public_id,
    ]);
}

/** @param  array<string, string|null>  $fields */
function revisionDraft(array $fields, ?string $version = null, string $key = 'k-1', ?ContentItem $item = null): TestResponse
{
    $item ??= test()->item;
    $version ??= itemDraft($item)->json('data.revision.version');

    return test()->withToken(test()->hermes)->withHeader('Idempotency-Key', $key)->postJson('/api/internal/content/tools/submit_revision_draft', [
        'brand_code' => 'WEBWORKS', 'agent_run_id' => test()->run, 'item_id' => $item->public_id, 'revision_version' => $version, 'fields' => $fields,
    ]);
}

it('reads an accepted item and writes copy as a new revision, leaving the old one and the status alone', function (): void {
    itemDraft()->assertOk()->assertJsonPath('data.writable', true)->assertJsonPath('data.revision.number', 1)
        ->assertJsonPath('data.revision.brief', "Kenapa website lambat merugikan\nBahas penjualan.");

    $response = revisionDraft(['caption' => 'Website lambat bikin pelanggan pergi.', 'hashtags' => '#websiteumkm'])->assertCreated()->assertJsonPath('data.revision', 2);

    $item = $this->item->refresh()->load('activeRevision');
    $first = ContentRevision::query()->where('content_item_id', $item->id)->where('number', 1)->sole();
    expect($item->status)->toBe(ContentStatus::Draft)
        ->and($item->activeRevision?->number)->toBe(2)
        ->and($item->activeRevision?->caption)->toBe('Website lambat bikin pelanggan pergi.')
        ->and($item->activeRevision?->brief)->toBe($first->brief)
        ->and($item->activeRevision?->author_user_id)->toBe($this->writer->id)
        ->and($item->activeRevision?->content_agent_run_id)->toBe(ContentAgentRun::query()->sole()->id)
        ->and($first->caption)->toBeNull()
        ->and($response->json('data.findings'))->toBeArray();

    // The version from the response is the next write's base; the old one is stale.
    revisionDraft(['caption' => 'Versi kedua.'], $response->json('data.revision_version'), 'k-2')->assertCreated()->assertJsonPath('data.revision', 3);
    revisionDraft(['caption' => 'Basi.'], $response->json('data.revision_version'), 'k-3')->assertConflict()->assertJsonPath('error.code', 'REVISION_STALE');
    expect(ContentRevision::query()->where('content_item_id', $item->id)->count())->toBe(3);
});

it('hands the item to a person for good as soon as they save, even within the same second', function (): void {
    revisionDraft(['caption' => 'Dari Hermes.'])->assertCreated();
    test()->actingAs(admin())->put("/content/items/{$this->item->public_id}", ['revision' => revisionId($this->item), 'caption' => 'Ditulis orang.'])->assertSessionHas('success');

    itemDraft()->assertOk()->assertJsonPath('data.writable', false)->assertJsonPath('data.refusal', 'ITEM_TAKEN_OVER');
    revisionDraft(['caption' => 'Timpa?'], key: 'k-2')->assertConflict()->assertJsonPath('error.code', 'ITEM_TAKEN_OVER');

    expect($this->item->refresh()->activeRevision?->caption)->toBe('Ditulis orang.');
});

it('takes the hand-off from a person editing the untouched first revision in place', function (): void {
    test()->actingAs(admin())->put("/content/items/{$this->item->public_id}", ['revision' => revisionId($this->item), 'objective' => 'Tujuan saya.'])->assertSessionHas('success');

    revisionDraft(['caption' => 'Timpa?'])->assertConflict()->assertJsonPath('error.code', 'ITEM_TAKEN_OVER');
});

it('never writes on a Ready item and leaves its status and Ready revision unchanged', function (): void {
    $image = postImage();
    app(SaveContentRevision::class)($this->item, revisionId($this->item), completeContent(), ['path' => (string) $image->getRealPath(), 'name' => 'post.png'], admin());
    app(MarkContentReady::class)($this->item, revisionId($this->item), admin());
    $ready = $this->item->refresh()->ready_revision_id;

    revisionDraft(['caption' => 'Timpa?'])->assertConflict()->assertJsonPath('error.code', 'ITEM_NOT_DRAFT');

    expect($this->item->refresh()->status)->toBe(ContentStatus::Ready)
        ->and($this->item->ready_revision_id)->toBe($ready);
});

it('refuses an item a person made by hand, and an item of another brand', function (): void {
    $own = draftItem(title: 'Buatan orang');
    itemDraft($own)->assertConflict()->assertJsonPath('error.code', 'ITEM_NOT_FROM_HERMES');
    revisionDraft(['caption' => 'x'], 'v', item: $own)->assertConflict()->assertJsonPath('error.code', 'ITEM_NOT_FROM_HERMES');

    $other = ContentItem::query()->whereKey(draftItem()->id)->first();
    $other?->update(['content_brand_id' => ContentBrand::factory()->create()->id]);
    itemDraft($other)->assertNotFound();
});

it('holds Hermes to the limits a person has', function (array $fields): void {
    revisionDraft($fields)->assertUnprocessable();

    expect(ContentRevision::query()->where('content_item_id', $this->item->id)->count())->toBe(1);
})->with([
    'caption too long' => [['caption' => str_repeat('a', 2201)]],
    'too many hashtags' => [['hashtags' => implode(' ', array_map(static fn (int $i): string => "#t{$i}", range(1, 31)))]],
    'unknown field' => [['title' => 'Judul baru']],
    'nothing' => [[]],
]);

it('replays the same revision for the same Idempotency-Key', function (): void {
    $version = itemDraft()->json('data.revision.version');
    $first = revisionDraft(['caption' => 'Sekali.'], $version)->assertCreated();
    revisionDraft(['caption' => 'Sekali.'], $version)->assertCreated()->assertJsonPath('meta.idempotentReplay', true)->assertJsonPath('data.revision', $first->json('data.revision'));

    expect(ContentRevision::query()->where('content_item_id', $this->item->id)->count())->toBe(2);
});

it('marks recent content Hermes may still write on', function (): void {
    $own = draftItem(title: 'Buatan orang');
    $items = collect(test()->withToken($this->hermes)->postJson('/api/internal/content/tools/get_recent_content', ['brand_code' => 'WEBWORKS'])->json('data.items'))->keyBy('id');

    expect($items[$this->item->public_id])->toMatchArray(['from_hermes' => true, 'writable_by_hermes' => true])
        ->and($items[$own->public_id])->toMatchArray(['from_hermes' => false, 'writable_by_hermes' => false]);

    test()->actingAs(admin())->put("/content/items/{$this->item->public_id}", ['revision' => revisionId($this->item), 'caption' => 'Saya ambil alih.']);
    $after = collect(test()->withToken($this->hermes)->postJson('/api/internal/content/tools/get_recent_content', ['brand_code' => 'WEBWORKS'])->json('data.items'))->keyBy('id');
    expect($after[$this->item->public_id])->toMatchArray(['from_hermes' => true, 'writable_by_hermes' => false]);
});

it('reports the proposal, the decision, and the draft as facts with links, for its own brand and window only', function (): void {
    revisionDraft(['caption' => 'Website lambat bikin pelanggan pergi.'])->assertCreated();
    $activity = fn (string $brand = 'WEBWORKS', int $hours = 24): TestResponse => test()->withToken(test()->hermes)
        ->postJson('/api/internal/content/tools/get_hermes_activity', ['brand_code' => $brand, 'hours' => $hours]);

    // Hermes arrives on the private host; its links must still open the back office.
    config(['app.url' => 'https://platform.example.test']);
    $data = test()->withToken(test()->hermes)->postJson('http://hermes-api.example.test/api/internal/content/tools/get_hermes_activity', ['brand_code' => 'WEBWORKS', 'hours' => 24])
        ->assertOk()->json('data');

    expect($data['empty'])->toBeFalse()
        ->and($data['proposals'])->toHaveCount(1)
        ->and($data['proposals'][0])->toMatchArray(['entries' => 1, 'status' => 'REVIEWED'])
        ->and($data['proposals'][0]['url'])->toStartWith('https://platform.example.test/content/proposals/')
        ->and($data['decisions'])->toHaveCount(1)
        ->and($data['decisions'][0])->toMatchArray(['decision' => 'ACCEPTED', 'item_id' => $this->item->public_id, 'title' => 'Kenapa website lambat merugikan'])
        ->and($data['decisions'][0]['url'])->toBe('https://platform.example.test/content/items/'.$this->item->public_id)
        ->and($data['drafts'])->toHaveCount(1)
        ->and($data['drafts'][0])->toMatchArray(['item_id' => $this->item->public_id, 'revision' => 2, 'is_active_revision' => true, 'taken_over_by_person' => false, 'item_status' => 'DRAFT'])
        ->and($data['drafts'][0]['rule_errors'])->toBeInt()
        ->and(json_encode($data))->not->toContain($this->writer->name);

    ContentBrand::factory()->create(['code' => 'OTHER', 'name' => 'Brand Lain']);
    expect($activity('OTHER')->assertOk()->json('data.empty'))->toBeTrue();

    $this->travel(25)->hours();
    expect($activity()->json('data.empty'))->toBeTrue()
        ->and($activity(hours: 48)->json('data.drafts'))->toHaveCount(1);
    $activity(hours: 169)->assertUnprocessable();
});
