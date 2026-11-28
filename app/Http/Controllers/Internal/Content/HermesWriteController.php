<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal\Content;

use App\Domain\Content\Hermes\Actions\SubmitResearch;
use App\Domain\Content\Hermes\Actions\SubmitRevisionDraft;
use App\Domain\Content\Hermes\Actions\SubmitWeeklyPlan;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlan;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlanEntry;
use App\Domain\Content\Hermes\Support\AgentRunGuard;
use App\Domain\Content\Hermes\Support\HermesDraftPolicy;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Models\ContentResearchRun;
use App\Domain\Content\Models\ContentResearchSource;
use App\Domain\Content\Models\ContentRevision;
use App\Domain\Content\Support\ContentPlan;
use App\Domain\Content\Support\RuleFinding;
use App\Http\Middleware\AuthenticateHermes;
use App\Http\Requests\BackOffice\Content\ContentRevisionRules;
use App\Support\Api\ApiResponse;
use App\Support\BusinessTime;
use App\Support\Idempotency\IdempotencyGate;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Hermes write tools, phase 3a (ADR-0019 §5). Each runs inside an open agent run, needs an Idempotency-Key (scoped
 * per token), and is recorded as the token's person. Nothing here creates an item or changes its status; 3b writes only
 * a new draft revision on an item a person accepted from a Hermes proposal.
 */
final class HermesWriteController
{
    private const array BASE = [
        'brand_code' => ['required', 'string', 'max:64'],
        'agent_run_id' => ['required', 'string', 'max:26'],
    ];

    public function __construct(private readonly AgentRunGuard $guard, private readonly IdempotencyGate $gate) {}

    public function research(Request $request, SubmitResearch $submit): JsonResponse
    {
        $validated = $request->validate([
            ...self::BASE,
            'query' => ['required', 'string', 'max:300'],
            'summary' => ['required', 'string', 'max:2000'],
            'sources' => ['required', 'array', 'min:1', 'max:'.SubmitResearch::MAX_SOURCES],
            'sources.*.url' => ['required', 'string', 'max:2048'],
            'sources.*.title' => ['required', 'string', 'max:300'],
            'sources.*.summary' => ['nullable', 'string', 'max:600'],
            'sources.*.published_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $dropped = [];
        $result = $this->once($request, 'submit_research', $validated, function () use ($request, $validated, $submit, &$dropped): string {
            ['brand' => $brand, 'run' => $run] = $this->guard->enterForWrite(AuthenticateHermes::token($request), $validated['brand_code'], $validated['agent_run_id']);
            $submitted = $submit($run, $brand, AuthenticateHermes::actor($request), $validated['query'], $validated['summary'], $validated['sources']);
            $dropped = $submitted['dropped'];

            return $submitted['run']->public_id;
        });
        $run = ContentResearchRun::query()->where('public_id', $result['id'])->firstOrFail();
        $sources = ContentResearchSource::query()->whereIn('id', $run->result_source_ids ?? [])->get();

        return ApiResponse::success([
            'research_run_id' => $run->public_id,
            'query' => $run->query,
            'summary' => $run->summary,
            'sources' => $sources->map(static fn (ContentResearchSource $source): array => [
                'url' => $source->url,
                'title' => $source->title,
                'trust' => $source->trust->value,
                'new' => $source->content_research_run_id === $run->id,
            ])->values()->all(),
            // Reasons are reported on the first response only; a replay shows what was stored.
            'dropped' => $dropped,
        ], $result['status'], ['idempotentReplay' => $result['replayed']]);
    }

    public function weeklyPlan(Request $request, SubmitWeeklyPlan $submit): JsonResponse
    {
        $validated = $request->validate([
            ...self::BASE,
            'week_start' => ['required', 'date_format:Y-m-d', static function (string $attribute, mixed $value, Closure $fail): void {
                if (CarbonImmutable::parse((string) $value)->dayOfWeekIso !== 1) {
                    $fail('week_start harus hari Senin.');
                }
            }],
            'objective' => ['required', 'string', 'max:300'],
            'strategy' => ['required', 'string', 'max:2000'],
            'research_run_ids' => ['nullable', 'array', 'max:20'],
            'research_run_ids.*' => ['string', 'max:26'],
            'entries' => ['required', 'array', 'min:1', 'max:14'],
            'entries.*.planned_at' => ['required', 'date'],
            'entries.*.idea' => ['required', 'string', 'max:1000'],
            'entries.*.theme' => ['nullable', 'string', 'max:120'],
            'entries.*.campaign' => ['nullable', 'string', 'max:160'],
            'entries.*.topic' => ['nullable', 'string', 'max:'.ContentPlan::TOPIC_MAX],
            'entries.*.rationale' => ['nullable', 'string', 'max:500'],
            'entries.*.source_urls' => ['nullable', 'array', 'max:8'],
            'entries.*.source_urls.*' => ['string', 'max:2048'],
        ]);

        $result = $this->once($request, 'submit_weekly_plan_draft', $validated, function () use ($request, $validated, $submit): string {
            ['brand' => $brand, 'run' => $run] = $this->guard->enterForWrite(AuthenticateHermes::token($request), $validated['brand_code'], $validated['agent_run_id']);

            return $submit(
                $run,
                $brand,
                AuthenticateHermes::actor($request),
                CarbonImmutable::parse($validated['week_start'], BusinessTime::zone()),
                $validated['objective'],
                $validated['strategy'],
                array_values($validated['research_run_ids'] ?? []),
                array_values($validated['entries']),
            )->public_id;
        });
        $plan = ContentWeeklyPlan::query()->with('entries')->where('public_id', $result['id'])->firstOrFail();

        return ApiResponse::success([
            'plan_id' => $plan->public_id,
            'week_start' => $plan->week_start->toDateString(),
            'status' => $plan->status,
            'entries' => $plan->entries->map(static fn (ContentWeeklyPlanEntry $entry): array => [
                'id' => $entry->public_id,
                'position' => $entry->position,
                'planned_at' => $entry->planned_at->toIso8601ZuluString(),
                'decision' => $entry->decision,
                'warnings' => $entry->warnings ?? [],
            ])->values()->all(),
        ], $result['status'], ['idempotentReplay' => $result['replayed']]);
    }

    public function revisionDraft(Request $request, SubmitRevisionDraft $submit): JsonResponse
    {
        $validated = $request->validate([
            ...self::BASE,
            'item_id' => ['required', 'string', 'max:26'],
            'revision_version' => ['required', 'string', 'max:64'],
            'fields' => ['required', 'array', 'min:1'],
            ...ContentRevisionRules::fields('fields.'),
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        // validated() silently drops nested keys without a rule, so unknown fields are read from the raw input.
        $unknown = array_diff(array_keys((array) $request->input('fields')), ContentRevision::FIELDS);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['fields' => 'Field tidak dikenal: '.implode(', ', $unknown).'.']);
        }

        $findings = [];
        $result = $this->once($request, 'submit_revision_draft', $validated, function () use ($request, $validated, $submit, &$findings): string {
            ['brand' => $brand, 'run' => $run] = $this->guard->enterForWrite(AuthenticateHermes::token($request), $validated['brand_code'], $validated['agent_run_id']);
            $item = ContentItem::query()->where('content_brand_id', $brand->id)->where('public_id', $validated['item_id'])->firstOrFail();
            $submitted = $submit($run, $brand, AuthenticateHermes::actor($request), $item, $validated['revision_version'], $validated['fields'], $validated['note'] ?? null);
            $findings = array_map(static fn (RuleFinding $finding): array => $finding->toArray(), $submitted['findings']);

            return $submitted['revision']->public_id;
        });
        $revision = ContentRevision::query()->with('asset')->where('public_id', $result['id'])->firstOrFail();

        return ApiResponse::success([
            'item_id' => $validated['item_id'],
            'revision' => $revision->number,
            'revision_version' => HermesDraftPolicy::version($revision),
            // Findings are reported on the first response only; a replay reads them again with get_item_draft.
            'findings' => $findings,
        ], $result['status'], ['idempotentReplay' => $result['replayed']]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  Closure(): string  $write  returns the created resource's public id
     * @return array{id: string, status: int, replayed: bool}
     */
    private function once(Request $request, string $tool, array $validated, Closure $write): array
    {
        ksort($validated);
        $scope = "hermes.{$tool}:".AuthenticateHermes::token($request)->public_id;

        return $this->gate->run($scope, $request->header('Idempotency-Key'), hash('sha256', (string) json_encode($validated)), static fn (): array => ['id' => $write(), 'status' => 201]);
    }
}
