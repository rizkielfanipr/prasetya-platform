<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal\Content;

use App\Domain\Content\Enums\ContentFactCategory;
use App\Domain\Content\Hermes\Support\AgentRunGuard;
use App\Domain\Content\Hermes\Tools\FindSimilarTopics;
use App\Domain\Content\Hermes\Tools\ReadActiveCampaigns;
use App\Domain\Content\Hermes\Tools\ReadBrandProfile;
use App\Domain\Content\Hermes\Tools\ReadContentPerformance;
use App\Domain\Content\Hermes\Tools\ReadContentRules;
use App\Domain\Content\Hermes\Tools\ReadHermesActivity;
use App\Domain\Content\Hermes\Tools\ReadItemDraft;
use App\Domain\Content\Hermes\Tools\ReadProductFacts;
use App\Domain\Content\Hermes\Tools\ReadRecentContent;
use App\Domain\Content\Hermes\Tools\ReadWeeklyPlanningConstraints;
use App\Domain\Content\Models\ContentBrand;
use App\Http\Middleware\AuthenticateHermes;
use App\Support\Api\ApiResponse;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Hermes read tools (ADR-0019 §4): validate, let AgentRunGuard resolve the brand and count the call, then one read.
 * Every tool takes `brand_code` and an optional `agent_run_id`.
 */
final class HermesToolController
{
    private const array BASE = [
        'brand_code' => ['required', 'string', 'max:64'],
        'agent_run_id' => ['nullable', 'string', 'max:26'],
    ];

    public function __construct(private readonly AgentRunGuard $guard) {}

    public function brandProfile(Request $request, ReadBrandProfile $read): JsonResponse
    {
        return ApiResponse::success($read($this->brand($request, $request->validate(self::BASE))));
    }

    public function contentRules(Request $request, ReadContentRules $read): JsonResponse
    {
        return ApiResponse::success($read($this->brand($request, $request->validate(self::BASE))));
    }

    public function activeCampaigns(Request $request, ReadActiveCampaigns $read): JsonResponse
    {
        $validated = $request->validate([...self::BASE, 'ahead_days' => ['nullable', 'integer', 'between:0,90']]);

        return ApiResponse::success($read($this->brand($request, $validated), (int) ($validated['ahead_days'] ?? 30)));
    }

    public function productFacts(Request $request, ReadProductFacts $read): JsonResponse
    {
        $validated = $request->validate([
            ...self::BASE,
            'category' => ['nullable', Rule::enum(ContentFactCategory::class)],
            'on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $category = isset($validated['category']) ? ContentFactCategory::from($validated['category']) : null;

        return ApiResponse::success($read($this->brand($request, $validated), $validated['on'] ?? BusinessTime::today(), $category));
    }

    public function recentContent(Request $request, ReadRecentContent $read): JsonResponse
    {
        $validated = $request->validate([...self::BASE, 'days' => ['nullable', 'integer', 'between:1,90'], 'include_archived' => ['nullable', 'boolean']]);

        return ApiResponse::success($read($this->brand($request, $validated), (int) ($validated['days'] ?? 30), (bool) ($validated['include_archived'] ?? false)));
    }

    public function contentPerformance(Request $request, ReadContentPerformance $read): JsonResponse
    {
        $validated = $request->validate([...self::BASE, 'days' => ['nullable', 'integer', Rule::in([30, 90])]]);

        return ApiResponse::success($read($this->brand($request, $validated), (int) ($validated['days'] ?? 30)));
    }

    public function similarTopics(Request $request, FindSimilarTopics $find): JsonResponse
    {
        $validated = $request->validate([...self::BASE, 'topic' => ['required', 'string', 'min:2', 'max:200'], 'days' => ['nullable', 'integer', 'between:1,365']]);

        return ApiResponse::success($find($this->brand($request, $validated), $validated['topic'], isset($validated['days']) ? (int) $validated['days'] : null));
    }

    public function weeklyPlanningConstraints(Request $request, ReadWeeklyPlanningConstraints $read): JsonResponse
    {
        $validated = $request->validate([
            ...self::BASE,
            'week_start' => ['required', 'date_format:Y-m-d', static function (string $attribute, mixed $value, Closure $fail): void {
                if (CarbonImmutable::parse((string) $value)->dayOfWeekIso !== 1) {
                    $fail('week_start harus hari Senin.');
                }
            }],
        ]);

        return ApiResponse::success($read($this->brand($request, $validated), CarbonImmutable::parse($validated['week_start'], BusinessTime::zone())));
    }

    public function itemDraft(Request $request, ReadItemDraft $read): JsonResponse
    {
        $validated = $request->validate([...self::BASE, 'item_id' => ['required', 'string', 'max:26']]);

        return ApiResponse::success($read($this->brand($request, $validated), $validated['item_id']));
    }

    public function hermesActivity(Request $request, ReadHermesActivity $read): JsonResponse
    {
        $validated = $request->validate([...self::BASE, 'hours' => ['nullable', 'integer', 'between:1,168']]);

        return ApiResponse::success($read($this->brand($request, $validated), (int) ($validated['hours'] ?? 24)));
    }

    /** @param  array<string, mixed>  $validated */
    private function brand(Request $request, array $validated): ContentBrand
    {
        return $this->guard->enter(AuthenticateHermes::token($request), (string) $validated['brand_code'], $validated['agent_run_id'] ?? null);
    }
}
