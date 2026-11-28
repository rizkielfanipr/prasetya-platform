<?php

declare(strict_types=1);

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Auth\Models\User;
use App\Domain\Content\Enums\ContentStatus;
use App\Domain\Content\Hermes\Actions\IssueHermesToken;
use App\Domain\Content\Hermes\Actions\StartAgentRun;
use App\Domain\Content\Hermes\Actions\SubmitResearch;
use App\Domain\Content\Hermes\Actions\SubmitWeeklyPlan;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlan;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlanEntry;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Models\ContentTheme;
use Carbon\CarbonImmutable;

/* Usulan Hermes (ADR-0019 §5): a person turns proposal entries into Draft items, or rejects them, in the Kalender. */

beforeEach(function (): void {
    contentSetUp();
    $this->hermesActor = User::factory()->create(['name' => 'Penulis Hermes']);
    $token = app(IssueHermesToken::class)('hermes-test', ['content:read', 'content:plan', 'content:research'], $this->hermesActor)['token'];
    $run = app(StartAgentRun::class)($token, 'WEBWORKS', 'Minggu depan');
    $research = app(SubmitResearch::class)($run, webworks(), $this->hermesActor, 'tren', 'Ringkasan riset.', [['url' => 'https://example.com/a', 'title' => 'Artikel A']]);
    $this->theme = ContentTheme::query()->create(['content_brand_id' => webworks()->id, 'name' => 'Edukasi']);
    $monday = CarbonImmutable::now('Asia/Jakarta')->startOfWeek()->addWeek();
    $this->plan = app(SubmitWeeklyPlan::class)($run, webworks(), $this->hermesActor, $monday, 'Edukasi', 'Strategi minggu ini.', [$research['run']->public_id], [
        ['planned_at' => $monday->setTime(10, 0)->toIso8601String(), 'idea' => "Kenapa website lambat merugikan\nDetail brief.", 'theme' => 'Edukasi', 'topic' => 'Kecepatan', 'source_urls' => ['https://example.com/a']],
        ['planned_at' => $monday->addDays(2)->setTime(10, 0)->toIso8601String(), 'idea' => 'Ide kedua'],
        ['planned_at' => $monday->addDays(4)->setTime(10, 0)->toIso8601String(), 'idea' => 'Ide ketiga'],
    ]);
    $this->entries = $this->plan->entries()->get();
});

it('lists open proposals on the Kalender and loads one as plain data', function (): void {
    $props = contentPage('/content/calendar');

    expect($props['proposals'])->toHaveCount(1)
        ->and($props['proposals'][0])->toMatchArray(['id' => $this->plan->public_id, 'pending' => 3, 'total' => 3]);

    $detail = test()->actingAs(admin())->getJson("/content/proposals/{$this->plan->public_id}")->assertOk()->json();
    expect($detail['entries'][0])->toMatchArray(['title' => 'Kenapa website lambat merugikan', 'theme' => 'Edukasi', 'decision' => 'PENDING'])
        ->and($detail['entries'][0]['sources'][0]['url'])->toBe('https://example.com/a')
        ->and($detail['research'][0]['summary'])->toBe('Ringkasan riset.');
});

it('accepts an entry as the signed-in person: a Draft with the idea as brief and its sources cited', function (): void {
    $reviewer = admin();
    test()->actingAs($reviewer)->post("/content/proposals/{$this->plan->public_id}/entries/{$this->entries[0]->public_id}/accept")
        ->assertRedirect()->assertSessionHas('success');

    $item = ContentItem::query()->with(['activeRevision', 'sources'])->sole();
    expect($item->status)->toBe(ContentStatus::Draft)
        ->and($item->title)->toBe('Kenapa website lambat merugikan')
        ->and($item->created_by_user_id)->toBe($reviewer->id)
        ->and($item->content_theme_id)->toBe($this->theme->id)
        ->and($item->topic)->toBe('Kecepatan')
        ->and($item->activeRevision?->brief)->toBe("Kenapa website lambat merugikan\nDetail brief.")
        ->and($item->sources->pluck('url')->all())->toBe(['https://example.com/a'])
        ->and($this->entries[0]->refresh()->decision)->toBe(ContentWeeklyPlanEntry::ACCEPTED)
        ->and($this->entries[0]->content_item_id)->toBe($item->id)
        ->and(AuditLog::query()->where('action', 'hermes_plan.entry_accepted')->sole()->actor_user_id)->toBe($reviewer->id);

    // A second click on the same entry creates nothing.
    test()->actingAs($reviewer)->post("/content/proposals/{$this->plan->public_id}/entries/{$this->entries[0]->public_id}/accept")->assertSessionHas('error');
    expect(ContentItem::query()->count())->toBe(1);
});

it('rejects one entry, then the rest, and closes the plan without creating content', function (): void {
    test()->actingAs(admin())->post("/content/proposals/{$this->plan->public_id}/entries/{$this->entries[1]->public_id}/reject")->assertSessionHas('success');
    expect($this->plan->refresh()->status)->toBe(ContentWeeklyPlan::PROPOSED);

    test()->actingAs(admin())->post("/content/proposals/{$this->plan->public_id}/reject")->assertSessionHas('success', '2 usulan tersisa ditolak.');

    expect($this->plan->refresh()->status)->toBe(ContentWeeklyPlan::REVIEWED)
        ->and($this->plan->entries()->pluck('decision')->unique()->all())->toBe([ContentWeeklyPlanEntry::REJECTED])
        ->and(ContentItem::query()->count())->toBe(0)
        ->and(contentPage('/content/calendar')['proposals'])->toBe([]);
});

it('refuses an entry whose theme was switched off since, and leaves it pending', function (): void {
    $this->theme->update(['is_active' => false]);

    test()->actingAs(admin())->post("/content/proposals/{$this->plan->public_id}/entries/{$this->entries[0]->public_id}/accept")->assertSessionHas('error');

    expect(ContentItem::query()->count())->toBe(0)
        ->and($this->entries[0]->refresh()->decision)->toBe(ContentWeeklyPlanEntry::PENDING);
});

it('scopes an entry to its plan and needs a signed-in person', function (): void {
    $otherPlan = ContentWeeklyPlan::query()->create([...$this->plan->only(['content_brand_id', 'content_agent_run_id', 'objective', 'strategy', 'created_by_user_id']), 'week_start' => '2030-01-07', 'status' => ContentWeeklyPlan::PROPOSED]);

    // Guests first: actingAs() sticks to the test case.
    test()->post("/content/proposals/{$this->plan->public_id}/entries/{$this->entries[0]->public_id}/accept")->assertRedirect();
    test()->getJson("/content/proposals/{$this->plan->public_id}")->assertUnauthorized();
    expect(ContentItem::query()->count())->toBe(0);

    test()->actingAs(admin())->post("/content/proposals/{$otherPlan->public_id}/entries/{$this->entries[0]->public_id}/accept")->assertNotFound();
});

it('refuses an entry whose topic is longer than an item can hold, with a message instead of a server error', function (): void {
    // Proposals stored before the 80-character limit reached Hermes could carry a longer topic.
    $this->entries[1]->update(['topic' => 'Paket website untuk UMKM: Landing Starter, Landing Professional, Company Profile, Business Website']);

    test()->actingAs(admin())->post("/content/proposals/{$this->plan->public_id}/entries/{$this->entries[1]->public_id}/accept")
        ->assertRedirect()->assertSessionHas('error', 'Topik maksimal 80 karakter. Perpendek topiknya terlebih dahulu.');

    expect(ContentItem::query()->count())->toBe(0)
        ->and($this->entries[1]->refresh()->decision)->toBe(ContentWeeklyPlanEntry::PENDING);
});
