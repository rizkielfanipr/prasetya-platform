<?php

declare(strict_types=1);

namespace App\Domain\Content\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Auth\Models\User;
use App\Domain\Content\Exceptions\ContentActionRefused;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlan;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlanEntry;
use Illuminate\Support\Facades\DB;

/**
 * A person rejects one Hermes proposal entry, or every entry still pending when none is given (ADR-0019 §5). No content
 * is created. A plan with nothing left pending becomes REVIEWED, which frees its week for a new proposal.
 */
final class RejectPlanEntry
{
    public function __construct(private readonly RecordAudit $audit) {}

    /** @return int how many entries were rejected */
    public function __invoke(ContentWeeklyPlan $plan, ?ContentWeeklyPlanEntry $entry, User $actor): int
    {
        return DB::transaction(function () use ($plan, $entry, $actor): int {
            $plan = ContentWeeklyPlan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            if ($plan->status !== ContentWeeklyPlan::PROPOSED) {
                throw ContentActionRefused::because('Usulan ini sudah selesai ditinjau.');
            }
            $pending = $plan->entries()->where('decision', ContentWeeklyPlanEntry::PENDING)
                ->when($entry !== null, static fn ($q) => $q->whereKey($entry->id))
                ->lockForUpdate()->get();
            if ($entry !== null && $pending->isEmpty()) {
                throw ContentActionRefused::because('Usulan ini sudah diputuskan.');
            }

            foreach ($pending as $row) {
                $row->update(['decision' => ContentWeeklyPlanEntry::REJECTED, 'decided_by_user_id' => $actor->id, 'decided_at' => now()]);
            }
            ($this->audit)('hermes_plan.entry_rejected', 'content_weekly_plan', $plan->public_id, $actor, null, ['entries' => $pending->pluck('public_id')->all()]);
            $this->closeIfDone($plan);

            return $pending->count();
        });
    }

    public function closeIfDone(ContentWeeklyPlan $plan): void
    {
        if (! $plan->entries()->where('decision', ContentWeeklyPlanEntry::PENDING)->exists()) {
            $plan->update(['status' => ContentWeeklyPlan::REVIEWED, 'reviewed_at' => now()]);
        }
    }
}
