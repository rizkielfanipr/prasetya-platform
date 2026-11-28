<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Content\Hermes\Models\ContentAgentRun;
use App\Domain\Content\Hermes\Models\HermesServiceToken;
use App\Domain\Content\Hermes\Support\AgentRunGuard;
use App\Support\Api\ApiErrorCode;
use App\Support\Api\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * Hermes closes its own run (ADR-0019 §3) as COMPLETED or FAILED. A repeat on a closed run changes nothing and returns
 * its final state, so a retry is safe. `spent_usd` is stored as reported, never checked against a limit.
 */
final class CompleteAgentRun
{
    public function __construct(private readonly RecordAudit $audit, private readonly AgentRunGuard $guard) {}

    /** @param  array<string, int>|null  $traceSummary  tool name => calls */
    public function __invoke(HermesServiceToken $token, string $runId, bool $failed, ?string $outcome, ?string $spentUsd, ?array $traceSummary): ContentAgentRun
    {
        return DB::transaction(function () use ($token, $runId, $failed, $outcome, $spentUsd, $traceSummary): ContentAgentRun {
            $run = ContentAgentRun::query()->with('brand')->where('public_id', $runId)->where('hermes_service_token_id', $token->id)->lockForUpdate()->first()
                ?? throw new ApiException(ApiErrorCode::RunNotOpen, 'Agent run tidak ditemukan.', 404);

            if ($run->status !== ContentAgentRun::RUNNING || $this->guard->timeOutIfExpired($run)) {
                return $run;
            }

            $run->update([
                'status' => $failed ? ContentAgentRun::FAILED : ContentAgentRun::COMPLETED,
                'outcome' => $outcome,
                'spent_usd' => $spentUsd,
                'trace_summary' => $traceSummary,
                'finished_at' => now(),
            ]);
            ($this->audit)($failed ? 'hermes_run.failed' : 'hermes_run.completed', 'content_agent_run', $run->public_id, null, null, [
                'tool_call_count' => $run->tool_call_count,
                'spent_usd' => $spentUsd,
            ]);

            return $run;
        });
    }
}
