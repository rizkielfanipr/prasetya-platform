<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Support;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Content\Hermes\Models\ContentAgentRun;
use App\Domain\Content\Hermes\Models\HermesServiceToken;
use App\Domain\Content\Models\ContentBrand;
use App\Support\Api\ApiErrorCode;
use App\Support\Api\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * The door every Hermes read goes through (ADR-0019 §3): resolves one active brand and, inside a run, counts the call.
 * A run must belong to the calling token and the same brand, be open, and be under its call limit. A run past its
 * time is marked TIMED_OUT here, on its next call, so no scheduler is needed.
 */
final class AgentRunGuard
{
    public function __construct(private readonly RecordAudit $audit) {}

    public function enter(HermesServiceToken $token, string $brandCode, ?string $runId): ContentBrand
    {
        $brand = ContentBrand::query()->where('code', $brandCode)->where('is_active', true)->firstOrFail();

        if ($runId === null) {
            return $brand;
        }

        // Decided inside the lock, thrown after it commits: a refusal must not roll back a time-out.
        $refusal = DB::transaction(function () use ($token, $brand, $runId): ?ApiException {
            $run = ContentAgentRun::query()->where('public_id', $runId)->where('hermes_service_token_id', $token->id)->lockForUpdate()->first();

            if ($run === null || ! $run->isOpen()) {
                if ($run !== null) {
                    $this->timeOutIfExpired($run);
                }

                return new ApiException(ApiErrorCode::RunNotOpen, 'Agent run tidak ditemukan atau sudah ditutup.', 409);
            }

            if ($run->content_brand_id !== $brand->id) {
                return new ApiException(ApiErrorCode::RunBrandMismatch, 'Agent run ini milik brand lain.', 403);
            }

            if ($run->tool_call_count >= $run->max_tool_calls) {
                return new ApiException(ApiErrorCode::RunLimitReached, 'Batas panggilan tool untuk run ini sudah tercapai.', 429);
            }

            $run->increment('tool_call_count');

            return null;
        });

        if ($refusal !== null) {
            throw $refusal;
        }

        return $brand;
    }

    /**
     * A write (ADR-0019 §5) always runs inside an open run: counted like a read, then returned so the write can name it.
     *
     * @return array{brand: ContentBrand, run: ContentAgentRun}
     */
    public function enterForWrite(HermesServiceToken $token, string $brandCode, string $runId): array
    {
        $brand = $this->enter($token, $brandCode, $runId);

        return ['brand' => $brand, 'run' => ContentAgentRun::query()->where('public_id', $runId)->where('hermes_service_token_id', $token->id)->firstOrFail()];
    }

    /** RUNNING past `expires_at` becomes TIMED_OUT, audited. Call it with the run locked. */
    public function timeOutIfExpired(ContentAgentRun $run): bool
    {
        if ($run->status !== ContentAgentRun::RUNNING || $run->expires_at->isFuture()) {
            return false;
        }

        $run->update(['status' => ContentAgentRun::TIMED_OUT, 'finished_at' => now()]);
        ($this->audit)('hermes_run.timed_out', 'content_agent_run', $run->public_id, null, null, ['tool_call_count' => $run->tool_call_count]);

        return true;
    }
}
