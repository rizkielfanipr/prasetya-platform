<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Content\Hermes\Models\ContentAgentRun;
use App\Domain\Content\Hermes\Models\HermesServiceToken;
use App\Domain\Content\Hermes\Support\AgentRunGuard;
use App\Domain\Content\Models\ContentBrand;
use App\Support\Api\ApiErrorCode;
use App\Support\Api\ApiException;
use Illuminate\Support\Facades\DB;

/** Opens a run for one active brand (ADR-0019 §3). One open run per token; the limits are copied from config. */
final class StartAgentRun
{
    public function __construct(private readonly RecordAudit $audit, private readonly AgentRunGuard $guard) {}

    public function __invoke(HermesServiceToken $token, string $brandCode, string $objective): ContentAgentRun
    {
        $brand = ContentBrand::query()->where('code', $brandCode)->where('is_active', true)->firstOrFail();

        return DB::transaction(function () use ($token, $brand, $objective): ContentAgentRun {
            HermesServiceToken::query()->whereKey($token->id)->lockForUpdate()->first(); // Serialises starts per token.

            $running = ContentAgentRun::query()->where('hermes_service_token_id', $token->id)->where('status', ContentAgentRun::RUNNING)->get();
            if ($running->reject(fn (ContentAgentRun $run): bool => $this->guard->timeOutIfExpired($run))->isNotEmpty()) {
                throw new ApiException(ApiErrorCode::RunAlreadyOpen, 'Token ini masih punya agent run yang berjalan.', 409);
            }

            $run = ContentAgentRun::query()->create([
                'hermes_service_token_id' => $token->id,
                'content_brand_id' => $brand->id,
                'objective' => $objective,
                'status' => ContentAgentRun::RUNNING,
                'max_tool_calls' => (int) config('content.hermes.max_tool_calls_per_run'),
                'expires_at' => now()->addMinutes((int) config('content.hermes.max_run_minutes')),
                'started_at' => now(),
            ]);
            $run->setRelation('brand', $brand);

            ($this->audit)('hermes_run.started', 'content_agent_run', $run->public_id, null, null, [
                'brand' => $brand->code,
                'token' => $token->public_id,
                'max_tool_calls' => $run->max_tool_calls,
            ]);

            return $run;
        });
    }
}
