<?php

declare(strict_types=1);

namespace App\Domain\Content\Support;

use App\Domain\Content\Exceptions\ContentActionRefused;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentCampaign;
use App\Domain\Content\Models\ContentTheme;
use Carbon\CarbonInterface;

/** An item's plan: title, planned time, and optionally its theme, campaign, and topic. */
final readonly class ContentPlan
{
    /** The width of `content_items.topic`; every way in (a person's form, Hermes, a proposal) is held to it. */
    public const int TOPIC_MAX = 80;

    public function __construct(
        public string $title,
        public CarbonInterface $plannedAt,
        public ?ContentTheme $theme = null,
        public ?ContentCampaign $campaign = null,
        public ?string $topic = null,
    ) {}

    /**
     * A theme or campaign must belong to the item's brand. Choosing an inactive one is refused, but an item that
     * already has it may keep it.
     *
     * @return array{title: string, planned_at: CarbonInterface, content_theme_id: int|null, content_campaign_id: int|null, topic: string|null}
     */
    public function attributesFor(ContentBrand $brand, ?int $currentThemeId = null, ?int $currentCampaignId = null): array
    {
        // A refusal the person can read, never a database error, whatever path the topic came from.
        if ($this->topic !== null && mb_strlen(trim($this->topic)) > self::TOPIC_MAX) {
            throw ContentActionRefused::because('Topik maksimal '.self::TOPIC_MAX.' karakter. Perpendek topiknya terlebih dahulu.');
        }
        foreach ([[$this->theme, $currentThemeId, 'Tema'], [$this->campaign, $currentCampaignId, 'Campaign']] as [$choice, $current, $label]) {
            if ($choice === null) {
                continue;
            }
            if ($choice->content_brand_id !== $brand->id) {
                throw ContentActionRefused::because("{$label} ini milik brand lain.");
            }
            if (! $choice->is_active && $choice->id !== $current) {
                throw ContentActionRefused::because("{$label} \"{$choice->name}\" sudah tidak aktif.");
            }
        }
        $topic = $this->topic === null ? null : trim($this->topic);

        return [
            'title' => $this->title,
            'planned_at' => $this->plannedAt,
            'content_theme_id' => $this->theme?->id,
            'content_campaign_id' => $this->campaign?->id,
            'topic' => $topic === '' ? null : $topic,
        ];
    }
}
