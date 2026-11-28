<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Content\Hermes\Models\ContentAgentRun;
use Illuminate\Support\Facades\DB;

/** An operator stops a run from the CLI (ADR-0019 §3); its next call is refused. False when it is not running. */
final class CancelAgentRun
{
    public function __construct(private readonly RecordAudit $audit) {}

    public function __invoke(string $runId): bool
    {
        return DB::transaction(function () use ($runId): bool {
            $run = ContentAgentRun::query()->where('public_id', $runId)->where('status', ContentAgentRun::RUNNING)->lockForUpdate()->first();

            if ($run === null) {
                return false;
            }

            $run->update(['status' => ContentAgentRun::CANCELLED, 'finished_at' => now()]);
            ($this->audit)('hermes_run.cancelled', 'content_agent_run', $run->public_id, null, null, ['tool_call_count' => $run->tool_call_count]);

            return true;
        });
    }
}
