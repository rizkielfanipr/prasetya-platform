<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Models;

use App\Domain\Content\Models\ContentBrand;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A weekly plan Hermes proposed (ADR-0019 §5). It is never content: a person accepts or rejects each entry, and only an
 * accepted entry becomes a Draft item, created as that person. At most one PROPOSED plan per brand and week.
 *
 * @property int $id
 * @property string $public_id
 * @property int $content_brand_id
 * @property int $content_agent_run_id
 * @property Carbon $week_start
 * @property string $objective
 * @property string $strategy
 * @property list<int>|null $research_run_ids
 * @property string $status
 * @property int $created_by_user_id
 * @property Carbon|null $reviewed_at
 * @property Carbon $created_at
 * @property-read ContentBrand $brand
 * @property-read Collection<int, ContentWeeklyPlanEntry> $entries
 */
final class ContentWeeklyPlan extends Model
{
    use HasUlids;

    public const string PROPOSED = 'PROPOSED';

    public const string REVIEWED = 'REVIEWED';

    protected $guarded = [];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /** @return BelongsTo<ContentBrand, $this> */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(ContentBrand::class, 'content_brand_id');
    }

    /** @return HasMany<ContentWeeklyPlanEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(ContentWeeklyPlanEntry::class)->orderBy('position');
    }

    protected function casts(): array
    {
        return ['week_start' => 'date', 'research_run_ids' => 'array', 'reviewed_at' => 'datetime'];
    }
}
