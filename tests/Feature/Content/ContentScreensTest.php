<?php

declare(strict_types=1);

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Content\Actions\CreateContentItem;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Support\ContentPlan;
use App\Domain\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia;

/* ADR-0011: Kalender, Konten, and the item workspace. */

beforeEach(fn () => contentSetUp());

function planned(string $title, string $utc, ?ContentBrand $brand = null): ContentItem
{
    return app(CreateContentItem::class)($brand ?? webworks(), new ContentPlan($title, CarbonImmutable::parse($utc)), admin());
}

it('shows one month as a Monday-first grid, filling the neighbouring days', function (): void {
    planned('Awal bulan', '2026-11-08T17:30:00Z'); // Monday 9 Nov, 00:30 WIB.
    planned('Akhir bulan', '2026-11-30T16:59:00Z'); // Monday 30 Nov, 23:59 WIB.
    planned('Bulan berikutnya', '2026-11-30T17:00:00Z'); // Tuesday 1 Dec, 00:00 WIB.

    $props = contentPage('/content/calendar?view=month&month=2026-11');
    $month = $props['month'];

    expect($month)->toMatchArray(['start' => '2026-11-01', 'end' => '2026-11-30', 'previous' => '2026-10', 'next' => '2026-12'])
        ->and($month['weeks'])->toHaveCount(6)
        ->and($month['weeks'][0])->toHaveCount(7)
        ->and($month['weeks'][0][0]['date'])->toBe('2026-10-26')
        // November 2026 starts on a Sunday, so the first Monday-first week holds 26 Oct to 1 Nov.
        ->and(collect($month['weeks'][0])->where('inMonth', true)->pluck('date')->all())->toBe(['2026-11-01'])
        ->and(collect($month['weeks'])->flatMap(fn (array $week): array => $week)->where('inMonth', true))->toHaveCount(30);

    $items = collect($month['weeks'])->flatMap(fn (array $week): array => $week)->flatMap(fn (array $day): array => $day['items']);
    expect($items->pluck('title')->sort()->values()->all())->toBe(['Akhir bulan', 'Awal bulan', 'Bulan berikutnya']);
});

it('renders the calendar page and filters it by status and brand', function (): void {
    $other = ContentBrand::factory()->create(['code' => 'SATAMU', 'name' => 'Satamu']);
    planned('Webworks', now()->toIso8601String());
    planned('Satamu', now()->toIso8601String(), $other);
    $monthItems = static fn (string $query): Collection => collect(contentPage("/content/calendar?{$query}")['month']['weeks'])
        ->flatMap(fn (array $week): array => $week)
        ->flatMap(fn (array $day): array => $day['items']);

    expect($monthItems('brand=SATAMU'))->toHaveCount(1)
        ->and($monthItems('status=READY'))->toHaveCount(0)
        ->and($monthItems('status=DRAFT'))->toHaveCount(2)
        // A bookmark on a retired status reads as the status it became.
        ->and(contentPage('/content/calendar?status=READY_FOR_REVIEW')['filters']['status'])->toBe('DRAFT')
        ->and(contentPage('/content/calendar?status=APPROVED')['filters']['status'])->toBe('READY')
        ->and(collect(contentPage('/content/calendar')['brands'])->pluck('code')->all())->toBe(['WEBWORKS', 'SATAMU']);
});

it('validates calendar and list filters', function (string $uri, string $field): void {
    $this->actingAs(admin())->get($uri)->assertSessionHasErrors($field);
})->with([
    ['/content/calendar?month=2026-13', 'month'],
    ['/content/calendar?status=LIVE', 'status'],
    ['/content/calendar?view=list&sort=id', 'sort'],
    ['/content/calendar?view=list&direction=sideways', 'direction'],
    ['/content/calendar?view=table', 'view'],
]);

it('lists, searches, sorts, and pages items in the Kalender list view', function (): void {
    foreach (range(1, 21) as $n) {
        planned("Posting {$n}", now()->addDays($n)->toIso8601String());
    }
    planned('Cerita klien toko roti', now()->subDay()->toIso8601String());
    $list = static fn (string $query = ''): array => contentPage("/content/calendar?view=list{$query}")['list'];

    $this->actingAs(admin())->get('/content/calendar?view=list')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('content/ContentCalendarPage')
        ->where('filters.view', 'list')
        ->missing('week')
        ->missing('composition'));

    expect($list()['meta']['total'])->toBe(22)
        ->and($list('&page=2')['data'])->toHaveCount(2)
        ->and($list()['data'][0]['title'])->toBe('Posting 21')
        ->and($list('&sort=planned_at&direction=asc')['data'][0]['title'])->toBe('Cerita klien toko roti')
        ->and($list('&search=roti')['meta']['total'])->toBe(1)
        ->and($list('&search=%25')['meta']['total'])->toBe(0);
});

it('hides archived items unless the archive filter asks for them', function (): void {
    planned('Masih jalan', now()->toIso8601String());
    $archived = draftItem(title: 'Sudah dibatalkan');
    $this->actingAs(admin())->post("/content/items/{$archived->public_id}/archive", ['revision' => revisionId($archived)])->assertSessionHas('success');
    $titles = static fn (string $uri): array => collect(contentPage($uri)['list']['data'])->pluck('title')->all();

    $monthTitles = collect(contentPage('/content/calendar')['month']['weeks'])
        ->flatMap(fn (array $week): array => $week)
        ->flatMap(fn (array $day): array => $day['items'])
        ->pluck('title')
        ->all();

    expect($titles('/content/calendar?view=list'))->toBe(['Masih jalan'])
        ->and($titles('/content/calendar?view=list&status=ARCHIVED'))->toBe(['Sudah dibatalkan'])
        ->and($monthTitles)->not->toContain('Sudah dibatalkan');
});

it('redirects the retired Konten and Siap posting pages to the Kalender with the same filters, without a loop', function (): void {
    $this->actingAs(admin());

    $this->get('/content/items?search=roti&status=DRAFT&sort=updated_at&direction=asc&page=2&evil=1')
        ->assertRedirect('/content/calendar?view=list&status=DRAFT&search=roti&sort=updated_at&direction=asc&page=2');
    $this->get('/content/items')->assertRedirect('/content/calendar?view=list');
    $this->get('/content/to-post')->assertRedirect('/content/calendar?view=list&status=READY&sort=planned_at&direction=asc');
    $this->get('/content/calendar?view=list&status=READY&sort=planned_at&direction=asc')->assertOk();
    // A legacy status in an old bookmark still lands on its new status.
    $this->followingRedirects()->get('/content/items?status=APPROVED')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('content/ContentCalendarPage')->where('filters.status', 'READY'));
});

it('shows an item with its active revision, and its revisions and own audit on demand', function (): void {
    $item = readyItem();
    $other = draftItem();

    $this->actingAs(admin())->get("/content/items/{$item->public_id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->component('content/ContentDetailPage')
        ->where('item.id', $item->public_id)
        ->where('item.status', 'READY')
        ->where('item.readyRevisionId', fn ($id) => $id !== null)
        ->where('revision.number', 1)
        ->missing('revisions')
        ->has('revision.asset.url')
        ->missing('revision.asset.path'));

    expect(contentEvidence($item, 'history')['revisions'])->toHaveCount(1);
    $activity = contentEvidence($item, 'activity')['entries'];
    expect(collect($activity)->pluck('entityId')->unique()->all())->toBe([$item->public_id])
        ->and(collect($activity)->pluck('action')->all())->toBe(['content.marked_ready', 'content.revised', 'content.created'])
        ->and($other->public_id)->not->toBe($item->public_id);
});

it('keeps content audit out of system activity', function (): void {
    draftItem();
    $this->actingAs(admin());

    $system = collect(contentPage('/settings/activity')['logs']['data'])->pluck('action');
    $all = collect(contentPage('/settings/activity?scope=all')['logs']['data'])->pluck('action');

    expect($system)->not->toContain('content.created')->not->toContain('content.revised')
        ->and($all)->toContain('content.created');
});

it('never puts customer, order, or payment data in content screens', function (): void {
    $order = Order::factory()->create(['customer_name' => 'Pelanggan Rahasia', 'customer_email' => 'rahasia@example.test']);
    $item = draftItem();

    foreach (['/content/calendar', '/content/calendar?view=list', "/content/items/{$item->public_id}"] as $uri) {
        expect($this->actingAs(admin())->get($uri)->getContent())
            ->not->toContain('Pelanggan Rahasia')->not->toContain('rahasia@example.test')->not->toContain($order->invoice_number);
    }
});

it('writes content audit only through the content actions', function (): void {
    draftItem();

    expect(AuditLog::query()->where('entity_type', 'content_item')->pluck('action')->all())->toBe(['content.created', 'content.revised']);
});
