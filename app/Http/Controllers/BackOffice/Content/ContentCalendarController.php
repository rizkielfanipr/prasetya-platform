<?php

declare(strict_types=1);

namespace App\Http\Controllers\BackOffice\Content;

use App\Domain\Content\Enums\ContentStatus;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlan;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Support\PostingQueue;
use App\Http\Presenters\ContentBrandPresenter;
use App\Http\Presenters\ContentPresenter;
use App\Http\Presenters\ContentProposalPresenter;
use App\Http\Requests\BackOffice\Content\ContentFilterRequest;
use App\Support\BusinessTime;
use App\Support\Paginated;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kalender, the Content Studio workspace (ADR-0012): one month as a Monday-first grid in business time, or every item
 * as a searchable list. Archived items show only when asked for. Posts due today or earlier are a reminder; a planned
 * time passing changes nothing.
 */
final class ContentCalendarController
{
    public const int REMINDER_LIMIT = 10;

    /** Query keys the retired Konten and Siap posting pages understood, carried over by their redirects. */
    public const array LIST_KEYS = ['brand', 'theme', 'campaign', 'status', 'search', 'sort', 'direction', 'page'];

    public function home(): RedirectResponse
    {
        return redirect()->route('content.calendar');
    }

    public function __invoke(ContentFilterRequest $request, PostingQueue $queue): Response
    {
        /** @var array{brand?: string|null, theme?: string|null, campaign?: string|null, status?: string|null, month?: string|null, view?: string|null, search?: string|null, sort?: string|null, direction?: string|null} $filters */
        $filters = $request->validated();
        $zone = BusinessTime::zone();
        $monthStart = CarbonImmutable::parse($filters['month'] ?? 'today', $zone)->startOfMonth()->startOfDay();
        $view = $filters['view'] ?? 'month';
        $sort = $filters['sort'] ?? 'planned_at';
        $direction = $filters['direction'] ?? 'desc';

        $shared = [
            'filters' => [
                ...self::currentFilters($filters),
                'month' => $monthStart->format('Y-m'),
                'view' => $view,
                'search' => $filters['search'] ?? null,
                'sort' => $sort,
                'direction' => $direction,
            ],
            'reminders' => self::reminders($queue),
            // Hermes proposals still waiting for a person, whatever month is shown (ADR-0019 §5).
            'proposals' => ContentWeeklyPlan::query()->with(['brand', 'entries'])->where('status', ContentWeeklyPlan::PROPOSED)->orderBy('week_start')->limit(10)->get()
                ->map(ContentProposalPresenter::summary(...))->values()->all(),
            'manageCampaigns' => $request->boolean('manage_campaigns'),
            'manageThemes' => $request->boolean('manage_themes'),
            ...self::options(),
        ];

        if ($view === 'list') {
            $list = self::filtered($filters)
                ->when($filters['search'] ?? null, static fn (Builder $q, string $search) => $q->where('title', 'like', '%'.addcslashes($search, '%_\\').'%'))
                ->with(self::ROW_RELATIONS)
                ->orderBy($sort, $direction)
                ->orderBy('id', $direction)
                ->paginate(20)
                ->withQueryString();

            return Inertia::render('content/ContentCalendarPage', [...$shared, 'list' => Paginated::present($list, ContentPresenter::row(...))]);
        }

        return Inertia::render('content/ContentCalendarPage', [
            ...$shared,
            'month' => self::month($monthStart, $zone, $filters),
        ]);
    }

    /**
     * One month as a six-row, Monday-first grid that fills the leading and trailing days of neighbouring months. Each
     * day carries its planned posts; theme composition covers the whole month (ADR-0012).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function month(CarbonImmutable $monthStart, string $zone, array $filters): array
    {
        $monthEnd = $monthStart->endOfMonth()->startOfDay();
        $gridStart = $monthStart->startOfWeek(CarbonImmutable::MONDAY);
        $gridEnd = $monthEnd->endOfWeek(CarbonImmutable::SUNDAY);
        $today = CarbonImmutable::now($zone)->toDateString();

        $items = self::filtered($filters)
            ->whereBetween('planned_at', [$gridStart->utc(), $gridEnd->utc()->endOfDay()])
            ->with(self::ROW_RELATIONS)
            ->orderBy('planned_at')
            ->orderBy('id')
            ->get();

        $weeks = [];
        for ($cursor = $gridStart; $cursor->lte($gridEnd); $cursor = $cursor->addWeek()) {
            $weeks[] = array_map(
                static fn (int $offset): array => self::monthDay($cursor->addDays($offset), $monthStart->month, $today, $items),
                range(0, 6),
            );
        }

        return [
            'start' => $monthStart->toDateString(),
            'end' => $monthEnd->toDateString(),
            'label' => $monthStart->translatedFormat('F Y'),
            'previous' => $monthStart->subMonth()->format('Y-m'),
            'next' => $monthStart->addMonth()->format('Y-m'),
            'today' => $today,
            'weeks' => $weeks,
            'composition' => self::composition($items),
        ];
    }

    /**
     * @param  Collection<int, ContentItem>  $items
     * @return array{date: string, day: int, inMonth: bool, isToday: bool, items: list<array<string, mixed>>}
     */
    private static function monthDay(CarbonImmutable $date, int $month, string $today, Collection $items): array
    {
        $key = $date->toDateString();

        return [
            'date' => $key,
            'day' => $date->day,
            'inMonth' => $date->month === $month,
            'isToday' => $key === $today,
            'items' => $items->filter(static fn (ContentItem $item): bool => $item->planned_at->timezone(BusinessTime::zone())->toDateString() === $key)
                ->map(ContentPresenter::row(...))
                ->values()
                ->all(),
        ];
    }

    public const array ROW_RELATIONS = ['brand', 'theme', 'campaign', 'activeRevision.asset'];

    /**
     * @param  array{brand?: string|null, theme?: string|null, campaign?: string|null, status?: string|null}  $filters
     * @return Builder<ContentItem>
     */
    public static function filtered(array $filters): Builder
    {
        return ContentItem::query()
            ->when($filters['brand'] ?? null, static fn (Builder $q, string $code) => $q->whereHas('brand', static fn (Builder $b) => $b->where('code', $code)))
            ->when($filters['theme'] ?? null, static fn (Builder $q, string $id) => $q->whereHas('theme', static fn (Builder $p) => $p->where('public_id', $id)))
            ->when($filters['campaign'] ?? null, static fn (Builder $q, string $id) => $q->whereHas('campaign', static fn (Builder $c) => $c->where('public_id', $id)))
            ->when(
                $filters['status'] ?? null,
                static fn (Builder $q, string $status) => $q->where('status', $status),
                // Archived items are kept but out of the way: they show only when the archive filter asks for them.
                static fn (Builder $q) => $q->where('status', '!=', ContentStatus::Archived),
            );
    }

    /**
     * Ready posts planned today or earlier and not yet marked posted, oldest first. A reminder only.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private static function reminders(PostingQueue $queue): array
    {
        $due = $queue->waiting()->where('planned_at', '<=', $queue->endOfToday());
        $items = (clone $due)->with(self::ROW_RELATIONS)->orderBy('planned_at')->orderBy('id')->limit(self::REMINDER_LIMIT)->get();
        $total = $items->count() < self::REMINDER_LIMIT ? $items->count() : $due->count();

        return [
            'items' => $items->map(static fn (ContentItem $item): array => [...ContentPresenter::row($item), 'daysLate' => $queue->daysLate($item)])->values()->all(),
            'total' => $total,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{brand: string|null, theme: string|null, campaign: string|null, status: string|null}
     */
    public static function currentFilters(array $filters): array
    {
        $value = static fn (string $key): ?string => is_string($filters[$key] ?? null) ? $filters[$key] : null;

        return ['brand' => $value('brand'), 'theme' => $value('theme'), 'campaign' => $value('campaign'), 'status' => $value('status')];
    }

    /**
     * Active brands, each with the themes and campaigns an item can be planned with.
     *
     * @return array{brands: list<array<string, mixed>>}
     */
    public static function options(): array
    {
        $brands = ContentBrand::query()->where('is_active', true)->with(['themes', 'campaigns'])->orderBy('name')->get();

        return ['brands' => $brands->map(static fn (ContentBrand $brand): array => ['id' => $brand->public_id] + ContentPresenter::brand($brand) + ContentBrandPresenter::planOptions($brand))->values()->all()];
    }

    /**
     * How the week's planned posts spread over each brand's themes. Archived items do not count; an item without a
     * theme counts as unassigned. Themes are labels, so there is no target to compare against (ADR-0018).
     *
     * @param  Collection<int, ContentItem>  $items
     * @return list<array<string, mixed>>
     */
    private static function composition(Collection $items): array
    {
        $counted = $items->reject(static fn (ContentItem $item): bool => $item->status === ContentStatus::Archived);
        $brands = ContentBrand::query()->whereIn('id', $counted->pluck('content_brand_id')->unique())
            ->orWhereHas('themes', static fn (Builder $q) => $q->where('is_active', true))
            ->with('themes')->orderBy('name')->get();

        return $brands->map(static function (ContentBrand $brand) use ($counted): array {
            $mine = $counted->where('content_brand_id', $brand->id);
            $themes = $brand->themes->filter(static fn ($theme): bool => $theme->is_active || $mine->contains('content_theme_id', $theme->id));

            return [
                'brand' => ContentPresenter::brand($brand),
                'total' => $mine->count(),
                'unassigned' => $mine->whereNull('content_theme_id')->count(),
                'themes' => $themes->map(static fn ($theme): array => [
                    'id' => $theme->public_id,
                    'name' => $theme->name,
                    'count' => $mine->where('content_theme_id', $theme->id)->count(),
                ])->values()->all(),
            ];
        })->values()->all();
    }
}
