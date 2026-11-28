<?php

declare(strict_types=1);

namespace App\Domain\Content\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Auth\Models\User;
use App\Domain\Content\Exceptions\ContentActionRefused;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentTheme;
use Illuminate\Support\Facades\DB;

/**
 * Adds or changes a content theme. A theme carries no target: it labels what a post is about, so there is no share
 * to keep under 100% (ADR-0018).
 */
final class SaveTheme
{
    public function __construct(private readonly RecordAudit $audit) {}

    public function __invoke(ContentBrand $brand, ?ContentTheme $theme, string $name, ?string $description, bool $isActive, User $actor): ContentTheme
    {
        return DB::transaction(function () use ($brand, $theme, $name, $description, $isActive, $actor): ContentTheme {
            ContentBrand::query()->lockForUpdate()->findOrFail($brand->id);
            if ($theme !== null && $theme->content_brand_id !== $brand->id) {
                throw ContentActionRefused::because('Tema ini milik brand lain.');
            }
            $duplicate = ContentTheme::query()->where('content_brand_id', $brand->id)->where('name', $name)
                ->when($theme !== null, fn ($q) => $q->whereKeyNot($theme?->id))->exists();
            if ($duplicate) {
                throw ContentActionRefused::because("Tema \"{$name}\" sudah ada.");
            }

            $theme ??= new ContentTheme(['content_brand_id' => $brand->id]);
            $previous = $theme->exists ? $theme->only(['name', 'description', 'is_active']) : null;
            $theme->fill(['name' => $name, 'description' => $description, 'is_active' => $isActive]);
            if ($theme->exists && ! $theme->isDirty()) {
                return $theme;
            }
            $theme->save();

            ($this->audit)($previous === null ? 'content.theme_created' : 'content.theme_updated', 'content_brand', $brand->public_id, $actor,
                $previous === null ? null : array_diff_assoc($previous, $theme->only(array_keys($previous))),
                ['theme' => $theme->name] + ($previous === null ? $theme->only(['is_active']) : array_diff_assoc($theme->only(array_keys($previous)), $previous)),
            );

            return $theme;
        });
    }
}
