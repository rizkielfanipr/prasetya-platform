<?php

declare(strict_types=1);

namespace App\Domain\Content\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Auth\Models\User;
use App\Domain\Content\Contracts\BackgroundGenerator;
use App\Domain\Content\Enums\ContentStatus;
use App\Domain\Content\Enums\GenerationStatus;
use App\Domain\Content\Exceptions\ContentActionRefused;
use App\Domain\Content\Images\BackgroundPromptBuilder;
use App\Domain\Content\Images\BackgroundUse;
use App\Domain\Content\Images\BrandKit;
use App\Domain\Content\Images\ImageBudget;
use App\Domain\Content\Images\PostTemplates;
use App\Domain\Content\Images\TemplateText;
use App\Domain\Content\Jobs\GenerateContentImage;
use App\Domain\Content\Models\ContentImageGeneration;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Support\ContentItemLock;
use Illuminate\Support\Facades\DB;

/**
 * Queues post images for a Draft (ADR-0022): a template, the words a person checked, and optionally an AI background.
 * The words are fitted now, so a layout that cannot hold them is refused before anything is queued or billed. The
 * result is candidates only; a person chooses one.
 */
final class RequestImageGeneration
{
    public const int STALE_MINUTES = 15;

    public function __construct(
        private readonly RecordAudit $audit,
        private readonly ContentItemLock $lock,
        private readonly PostTemplates $templates,
        private readonly BackgroundGenerator $generator,
        private readonly BackgroundPromptBuilder $prompts,
        private readonly ImageBudget $budget,
    ) {}

    /** @param  array<string, mixed>  $input  slot name => text, `points` => list */
    public function __invoke(ContentItem $item, string $expectedRevision, string $templateCode, array $input, ?string $visualDirection, bool $withBackground, User $actor): ContentImageGeneration
    {
        $kit = BrandKit::for($item->brand) ?? throw ContentActionRefused::because('Template gambar untuk brand ini belum tersedia.');
        $template = $this->templates->find($templateCode) ?? throw ContentActionRefused::because('Template gambar tidak dikenal.');
        $withBackground = match ($template->background()) {
            BackgroundUse::Required => true,
            BackgroundUse::None => false,
            BackgroundUse::Optional => $withBackground,
        };
        $text = TemplateText::from($template, $input, array_values(array_map('strval', $item->brand->currentProfile->allowed_ctas ?? [])));
        // Refuses words that do not fit, in the same terms as the render later.
        $template->compose($kit, $text, null);

        $prompt = null;
        if ($withBackground) {
            $direction = trim((string) $visualDirection);
            if ($direction === '') {
                throw ContentActionRefused::because('Isi arahan visual untuk gambar AI.');
            }
            $prompt = $this->prompts->build($kit, $template, mb_substr($direction, 0, 1000));
        }
        $candidates = $withBackground ? max(1, (int) config('content.images.candidates')) : 1;

        return DB::transaction(function () use ($item, $expectedRevision, $template, $text, $withBackground, $prompt, $candidates, $actor): ContentImageGeneration {
            $item = $this->lock->lock($item, $expectedRevision);
            $this->closeStale($item);
            $reason = $this->reason($item, $withBackground ? $candidates : 0);
            if ($reason !== null) {
                throw ContentActionRefused::because($reason);
            }

            $generation = ContentImageGeneration::query()->create([
                'content_item_id' => $item->id,
                'base_revision_id' => $item->active_revision_id,
                'requested_by_user_id' => $actor->id,
                'template' => $template->code(),
                'text' => $text->toArray(),
                'with_background' => $withBackground,
                'prompt' => $prompt,
                'prompt_version' => $prompt === null ? null : BackgroundPromptBuilder::VERSION,
                'candidates_requested' => $candidates,
                'status' => GenerationStatus::Queued,
                'provider' => $withBackground ? $this->generator->provider() : 'template',
                'model' => $withBackground ? $this->generator->model() : null,
            ]);
            ($this->audit)('content.image_requested', 'content_item', $item->public_id, $actor, null, [
                'generation' => $generation->public_id,
                'template' => $generation->template,
                'with_background' => $withBackground,
                'candidates' => $candidates,
            ]);

            GenerateContentImage::dispatch($generation->id)->onQueue((string) config('content.ai.queue'))->afterCommit();

            return $generation;
        });
    }

    /** Why images cannot be requested now (with this many backgrounds), or null. The screen shows the same answer. */
    public function reason(ContentItem $item, int $backgrounds): ?string
    {
        if (BrandKit::for($item->brand) === null) {
            return 'Template gambar untuk brand ini belum tersedia.';
        }
        if ($item->status !== ContentStatus::Draft) {
            return 'Gambar hanya dibuat untuk konten berstatus Draft.';
        }
        if ($this->active($item)) {
            return 'Gambar sedang dibuat untuk konten ini.';
        }
        if ($backgrounds > 0) {
            return $this->generator->unavailableReason() ?? $this->budget->refusal($backgrounds);
        }

        return null;
    }

    private function active(ContentItem $item): bool
    {
        return ContentImageGeneration::query()->where('content_item_id', $item->id)
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Running])
            ->where('created_at', '>=', now()->subMinutes(self::STALE_MINUTES))->exists();
    }

    private function closeStale(ContentItem $item): void
    {
        ContentImageGeneration::query()->where('content_item_id', $item->id)
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Running])
            ->where('created_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update([
                'status' => GenerationStatus::Failed,
                'error_code' => 'stalled',
                'error_message' => 'Tidak selesai dalam '.self::STALE_MINUTES.' menit. Pastikan queue worker AI berjalan.',
                'finished_at' => now(),
            ]);
    }
}
