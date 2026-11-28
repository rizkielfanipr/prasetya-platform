<?php

declare(strict_types=1);

namespace App\Domain\Content\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A recurring theme of a brand. A theme is a label: it names what a post is about, never a target to hit
 * (ADR-0018).
 *
 * @property int $id
 * @property string $public_id
 * @property int $content_brand_id
 * @property string $name
 * @property string|null $description
 * @property bool $is_active
 */
class ContentTheme extends Model
{
    use HasUlids;

    protected $table = 'content_themes';

    protected $guarded = [];

    /** Mirrors the column defaults, so a new model reads the same as a stored one. */
    protected $attributes = ['is_active' => true];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
