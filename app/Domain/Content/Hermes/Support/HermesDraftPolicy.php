<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Support;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Content\Enums\ContentStatus;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlanEntry;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Models\ContentRevision;

/**
 * When Hermes may write a draft on an item (ADR-0019 §5, phase 3b): only on a Draft a person created from an accepted
 * Hermes entry, and only until a person writes on it. A person's write is read from the audit, which every save,
 * image upload, and AI request records, so it is exact even within one second; timestamps are not.
 */
final class HermesDraftPolicy
{
    public const string NOT_FROM_HERMES = 'ITEM_NOT_FROM_HERMES';

    public const string NOT_DRAFT = 'ITEM_NOT_DRAFT';

    public const string TAKEN_OVER = 'ITEM_TAKEN_OVER';

    /** @var array<string, string> Shown to Hermes with the code. */
    public const array MESSAGES = [
        self::NOT_FROM_HERMES => 'Konten ini tidak berasal dari usulan Hermes yang diterima.',
        self::NOT_DRAFT => 'Hermes hanya menulis pada konten berstatus Draft.',
        self::TAKEN_OVER => 'Seseorang sudah menulis pada konten ini, jadi Hermes tidak mengubahnya lagi.',
    ];

    /** Audit actions that mean a person wrote the item's content. Hermes' own writes use `hermes_revision.*`. */
    public const array PERSON_WRITES = ['content.revised', 'content.generation_requested'];

    public function fromHermes(ContentItem $item): bool
    {
        return ContentWeeklyPlanEntry::query()->where('content_item_id', $item->id)->where('decision', ContentWeeklyPlanEntry::ACCEPTED)->exists();
    }

    /** Null when Hermes may write now, else why not (one of the constants). */
    public function refusal(ContentItem $item): ?string
    {
        return match (true) {
            ! $this->fromHermes($item) => self::NOT_FROM_HERMES,
            $item->status !== ContentStatus::Draft => self::NOT_DRAFT,
            $this->takenOver($item) => self::TAKEN_OVER,
            default => null,
        };
    }

    public function takenOver(ContentItem $item): bool
    {
        return AuditLog::query()->where('entity_type', 'content_item')->where('entity_id', $item->public_id)->whereIn('action', self::PERSON_WRITES)->exists();
    }

    /** Opaque; changes whenever the revision's content changes, even in place. */
    public static function version(ContentRevision $revision): string
    {
        $revision->loadMissing('asset');

        return substr(hash('sha256', (string) json_encode([$revision->public_id, $revision->only(ContentRevision::FIELDS), $revision->asset?->checksum_sha256])), 0, 32);
    }
}
