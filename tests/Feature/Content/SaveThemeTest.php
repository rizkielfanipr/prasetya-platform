<?php

declare(strict_types=1);

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Content\Actions\SaveTheme;
use App\Domain\Content\Exceptions\ContentActionRefused;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentTheme;

/**
 * ADR-0018: a theme is a label. These tests pin what a label may and may not do, and the one thing a target could do
 * that a label cannot: nothing. A brand may now hold any number of active themes, because there is no share to spend.
 */
beforeEach(fn () => contentSetUp());

it('creates, renames, and switches a theme off without ever spending a share', function (): void {
    $brand = webworks();
    $actor = admin();
    $save = app(SaveTheme::class);

    $first = $save($brand, null, 'Edukasi', 'Hal-hal yang mengajari', true, $actor);
    expect($first->refresh()->only(['name', 'description', 'is_active']))->toBe(['name' => 'Edukasi', 'description' => 'Hal-hal yang mengajari', 'is_active' => true]);

    $renamed = $save($brand, $first, 'Edukasi Dasar', null, true, $actor);
    expect($renamed->id)->toBe($first->id)
        ->and($renamed->refresh()->only(['name', 'description']))->toBe(['name' => 'Edukasi Dasar', 'description' => null]);

    $off = $save($brand, $first, 'Edukasi Dasar', null, false, $actor);
    expect($off->refresh()->is_active)->toBeFalse();

    // The whole point of dropping the target: active themes may total far past 100 with no refusal at all.
    foreach (range(1, 5) as $n) {
        $save($brand, null, "Tema {$n}", null, true, $actor);
    }
    expect(ContentTheme::query()->where('content_brand_id', $brand->id)->where('is_active', true)->count())->toBe(5);
});

it('refuses a duplicate name, and lets a theme keep its own name while it is renamed', function (): void {
    $brand = webworks();
    $actor = admin();
    $save = app(SaveTheme::class);
    $save($brand, null, 'Edukasi', null, true, $actor);
    $promo = $save($brand, null, 'Promo', null, true, $actor);

    expect(fn () => $save($brand, null, 'Edukasi', null, true, $actor))
        ->toThrow(ContentActionRefused::class, 'Tema "Edukasi" sudah ada.');

    // Keeping its own name is not a duplicate of itself.
    expect($save($brand, $promo, 'Promo', 'Diskon', true, $actor)->refresh()->description)->toBe('Diskon');
});

it('refuses a theme of another brand, and allows the same name across brands', function (): void {
    $actor = admin();
    $save = app(SaveTheme::class);
    $webworks = $save(webworks(), null, 'Edukasi', null, true, $actor);

    $satamu = ContentBrand::query()->create(['code' => 'SATAMU', 'name' => 'Satamu Invitation', 'is_active' => true]);

    // The same name under a different brand is a different theme.
    $other = $save($satamu, null, 'Edukasi', null, true, $actor);
    expect($other->id)->not->toBe($webworks->id);

    expect(fn () => $save($satamu, $webworks, 'Edukasi', null, true, $actor))
        ->toThrow(ContentActionRefused::class, 'Tema ini milik brand lain.');
});

it('writes one audit entry per real change and none for a save that changes nothing', function (): void {
    $brand = webworks();
    $actor = admin();
    $save = app(SaveTheme::class);

    $theme = $save($brand, null, 'Edukasi', null, true, $actor);
    $save($brand, $theme, 'Edukasi', null, true, $actor);

    expect(AuditLog::query()->where('action', 'content.theme_created')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'content.theme_updated')->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'content.theme_created')->sole()->new_state)->toMatchArray(['theme' => 'Edukasi', 'is_active' => true]);
});
