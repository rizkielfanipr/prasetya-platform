<?php

declare(strict_types=1);

namespace App\Domain\Content\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Auth\Models\User;
use App\Domain\Content\Exceptions\ContentActionRefused;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlan;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlanEntry;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Models\ContentResearchSource;
use App\Domain\Content\Support\ContentPlan;
use App\Domain\Content\Support\IdeaPlan;
use Illuminate\Support\Facades\DB;

/**
 * A person turns one Hermes proposal entry into a Draft item (ADR-0019 §5), exactly as *Tambah konten* would: the idea
 * becomes the working title and first brief, and the item is created as that person. The entry's sources are cited.
 * The usual rules still apply, so an entry whose theme was switched off or whose campaign no longer runs is refused.
 */
final class AcceptPlanEntry
{
    public function __construct(
        private readonly RecordAudit $audit,
        private readonly CreateContentItem $create,
        private readonly CiteSource $cite,
        private readonly RejectPlanEntry $close,
    ) {}

    public function __invoke(ContentWeeklyPlanEntry $entry, User $actor): ContentItem
    {
        return DB::transaction(function () use ($entry, $actor): ContentItem {
            $entry = ContentWeeklyPlanEntry::query()->with(['plan.brand', 'theme', 'campaign'])->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if ($entry->decision !== ContentWeeklyPlanEntry::PENDING || $entry->plan->status !== ContentWeeklyPlan::PROPOSED) {
                throw ContentActionRefused::because('Usulan ini sudah diputuskan.');
            }

            $item = ($this->create)(
                $entry->plan->brand,
                new ContentPlan(IdeaPlan::title($entry->idea), $entry->planned_at, $entry->theme, $entry->campaign, $entry->topic),
                $actor,
                $entry->idea,
            );
            foreach (ContentResearchSource::query()->where('content_brand_id', $entry->plan->content_brand_id)->whereIn('id', $entry->source_ids ?? [])->get() as $source) {
                ($this->cite)($item, $source, null, $actor);
            }

            $entry->update(['decision' => ContentWeeklyPlanEntry::ACCEPTED, 'decided_by_user_id' => $actor->id, 'decided_at' => now(), 'content_item_id' => $item->id]);
            ($this->audit)('hermes_plan.entry_accepted', 'content_weekly_plan', $entry->plan->public_id, $actor, null, ['entry' => $entry->public_id, 'item' => $item->public_id]);
            $this->close->closeIfDone($entry->plan);

            return $item;
        });
    }
}
