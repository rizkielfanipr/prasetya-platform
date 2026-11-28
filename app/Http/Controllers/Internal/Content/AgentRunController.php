<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal\Content;

use App\Domain\Content\Hermes\Actions\CompleteAgentRun;
use App\Domain\Content\Hermes\Actions\StartAgentRun;
use App\Domain\Content\Hermes\Models\ContentAgentRun;
use App\Http\Middleware\AuthenticateHermes;
use App\Support\Api\ApiResponse;
use App\Support\Idempotency\IdempotencyGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Opens and closes Hermes agent runs (ADR-0019 §3). Starting needs an Idempotency-Key; completing is safe to repeat. */
final class AgentRunController
{
    public function start(Request $request, StartAgentRun $start, IdempotencyGate $gate): JsonResponse
    {
        $validated = $request->validate(['brand_code' => ['required', 'string', 'max:64'], 'objective' => ['required', 'string', 'max:500']]);
        ksort($validated);
        $token = AuthenticateHermes::token($request);

        // Scoped per token, so two Hermes environments can never replay each other's run.
        $result = $gate->run("hermes.agent_run:{$token->public_id}", $request->header('Idempotency-Key'), hash('sha256', (string) json_encode($validated)), static fn (): array => [
            'id' => $start($token, $validated['brand_code'], $validated['objective'])->public_id,
            'status' => 201,
        ]);
        $run = ContentAgentRun::query()->with('brand')->where('public_id', $result['id'])->firstOrFail();

        return ApiResponse::success($run->toContract(), $result['status'], ['idempotentReplay' => $result['replayed']]);
    }

    public function complete(Request $request, CompleteAgentRun $complete): JsonResponse
    {
        $validated = $request->validate([
            'agent_run_id' => ['required', 'string', 'max:26'],
            'result' => ['required', Rule::in([ContentAgentRun::COMPLETED, ContentAgentRun::FAILED])],
            'outcome' => ['nullable', 'string', 'max:1000'],
            'spent_usd' => ['nullable', 'numeric', 'between:0,9999'],
            // Tool name => calls only: no free text can reach the trace, and it stays far under 4 KB.
            'trace_summary' => ['nullable', 'array', 'max:40'],
            'trace_summary.*' => ['integer', 'between:0,100000'],
        ]);
        $trace = $validated['trace_summary'] ?? null;
        if ($trace !== null && array_filter(array_keys($trace), static fn (int|string $key): bool => preg_match('/^[a-z_]{1,64}$/', (string) $key) !== 1) !== []) {
            throw ValidationException::withMessages(['trace_summary' => 'Kunci trace_summary harus nama tool (a-z dan _).']);
        }

        $run = $complete(
            AuthenticateHermes::token($request),
            $validated['agent_run_id'],
            $validated['result'] === ContentAgentRun::FAILED,
            $validated['outcome'] ?? null,
            isset($validated['spent_usd']) ? (string) $validated['spent_usd'] : null,
            $trace,
        );

        return ApiResponse::success($run->toContract());
    }
}
