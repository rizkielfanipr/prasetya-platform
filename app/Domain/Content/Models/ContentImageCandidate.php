<?php

declare(strict_types=1);

namespace App\Domain\Content\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One rendered PNG from an image request, stored content-addressed like an upload. It is a proposal until a person
 * chooses it; choosing saves it as the post's image through the normal revision save.
 *
 * @property int $id
 * @property string $public_id
 * @property int $content_image_generation_id
 * @property int $position
 * @property string $disk
 * @property string $path
 * @property string $checksum_sha256
 * @property int $size_bytes
 * @property int $width
 * @property int $height
 * @property Carbon|null $chosen_at
 * @property int|null $chosen_by_user_id
 * @property-read ContentImageGeneration $generation
 */
class ContentImageCandidate extends Model
{
    use HasUlids;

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

    /** @return BelongsTo<ContentImageGeneration, $this> */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(ContentImageGeneration::class, 'content_image_generation_id');
    }

    protected function casts(): array
    {
        return ['chosen_at' => 'datetime'];
    }
}
