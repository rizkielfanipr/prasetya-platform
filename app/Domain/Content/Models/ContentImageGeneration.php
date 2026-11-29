<?php

declare(strict_types=1);

namespace App\Domain\Content\Models;

use App\Domain\Auth\Models\User;
use App\Domain\Content\Enums\GenerationStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One request for post images (ADR-0022): the template, the words, the background prompt, what it cost, and how it ended.
 *
 * @property int $id
 * @property string $public_id
 * @property int $content_item_id
 * @property int $base_revision_id
 * @property int $requested_by_user_id
 * @property string $template
 * @property array<string, string|list<string>> $text
 * @property bool $with_background
 * @property string|null $prompt
 * @property string|null $prompt_version
 * @property int $candidates_requested
 * @property GenerationStatus $status
 * @property string $provider
 * @property string|null $model
 * @property list<string>|null $provider_request_ids
 * @property string $billed_coins
 * @property int $cost_rupiah
 * @property string|null $error_code
 * @property string|null $error_message
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 * @property-read ContentItem $item
 * @property-read User $requester
 * @property-read Collection<int, ContentImageCandidate> $candidates
 */
class ContentImageGeneration extends Model
{
    use HasUlids;

    protected $guarded = [];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /** @return BelongsTo<ContentItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ContentItem::class, 'content_item_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    /** @return HasMany<ContentImageCandidate, $this> */
    public function candidates(): HasMany
    {
        return $this->hasMany(ContentImageCandidate::class)->orderBy('position');
    }

    protected function casts(): array
    {
        return [
            'text' => 'array',
            'with_background' => 'boolean',
            'provider_request_ids' => 'array',
            'status' => GenerationStatus::class,
            'billed_coins' => 'decimal:2',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
