<?php

declare(strict_types=1);

namespace App\Domain\Content\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Auth\Models\User;
use App\Domain\Content\Enums\GenerationStatus;
use App\Domain\Content\Exceptions\ContentActionRefused;
use App\Domain\Content\Models\ContentImageCandidate;
use App\Domain\Content\Models\ContentRevision;
use Illuminate\Support\Facades\Storage;

/**
 * A person chooses a candidate as the post's image (ADR-0022 §5). It is saved exactly as an upload would be, through
 * SaveContentRevision: same lock, same permissions, same revision rule, and the same `content.revised` hand-off that
 * keeps Hermes off the item afterwards. Hermes has no path here (ADR-0011, architecture test).
 */
final class UseImageCandidate
{
    public function __construct(private readonly SaveContentRevision $save, private readonly RecordAudit $audit) {}

    public function __invoke(ContentImageCandidate $candidate, string $expectedRevision, User $actor): ContentRevision
    {
        $generation = $candidate->generation()->with('item')->firstOrFail();
        if ($generation->status !== GenerationStatus::Succeeded) {
            throw ContentActionRefused::because('Gambar ini belum selesai dibuat.');
        }
        $disk = Storage::disk($candidate->disk);
        if (! $disk->exists($candidate->path)) {
            throw ContentActionRefused::because('File gambar ini tidak ditemukan lagi.');
        }

        // shortcut: needs a local disk path (CONTENT_DISK=local); a remote disk would copy to a temporary file first.
        $revision = ($this->save)($generation->item, $expectedRevision, [], [
            'path' => $disk->path($candidate->path),
            'name' => "gambar-{$generation->template}-{$candidate->position}.png",
        ], $actor);

        $candidate->forceFill(['chosen_at' => now(), 'chosen_by_user_id' => $actor->id])->save();
        ($this->audit)('content.image_chosen', 'content_item', $generation->item->public_id, $actor, null, [
            'generation' => $generation->public_id,
            'candidate' => $candidate->public_id,
            'revision' => $revision->number,
        ]);

        return $revision;
    }
}
