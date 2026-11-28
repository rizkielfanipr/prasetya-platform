<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Models;

use App\Domain\Content\Models\ContentCampaign;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Models\ContentTheme;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One proposed post in a Hermes weekly plan. All text is Hermes' and untrusted: shown as plain text only.
 *
 * @property int $id
 * @property string $public_id
 * @property int $content_weekly_plan_id
 * @property int $position
 * @property Carbon $planned_at
 * @property string $idea
 * @property int|null $content_theme_id
 * @property int|null $content_campaign_id
 * @property string|null $topic
 * @property string|null $rationale
 * @property list<int>|null $source_ids brand research sources, at most 8
 * @property list<string>|null $warnings topic-spacing warnings found at submission
 * @property string $decision
 * @property int|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property int|null $content_item_id the Draft item created on acceptance
 * @property-read ContentWeeklyPlan $plan
 * @property-read ContentTheme|null $theme
 * @property-read ContentCampaign|null $campaign
 * @property-read ContentItem|null $item
 */
final class ContentWeeklyPlanEntry extends Model
{
    use HasUlids;

    public const string PENDING = 'PENDING';

    public const string ACCEPTED = 'ACCEPTED';

    public const string REJECTED = 'REJECTED';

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

    /** @return BelongsTo<ContentWeeklyPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(ContentWeeklyPlan::class, 'content_weekly_plan_id');
    }

    /** @return BelongsTo<ContentTheme, $this> */
    public function theme(): BelongsTo
    {
        return $this->belongsTo(ContentTheme::class, 'content_theme_id');
    }

    /** @return BelongsTo<ContentCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(ContentCampaign::class, 'content_campaign_id');
    }

    /** @return BelongsTo<ContentItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ContentItem::class, 'content_item_id');
    }

    protected function casts(): array
    {
        return ['planned_at' => 'datetime', 'position' => 'integer', 'source_ids' => 'array', 'warnings' => 'array', 'decided_at' => 'datetime'];
    }
}
