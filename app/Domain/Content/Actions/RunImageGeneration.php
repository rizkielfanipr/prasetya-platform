<?php

declare(strict_types=1);

namespace App\Domain\Content\Actions;

use App\Domain\Content\Contracts\BackgroundGenerator;
use App\Domain\Content\Contracts\ImageRenderer;
use App\Domain\Content\Enums\GenerationStatus;
use App\Domain\Content\Exceptions\ContentActionRefused;
use App\Domain\Content\Exceptions\InvalidContentImage;
use App\Domain\Content\Images\BackgroundFailed;
use App\Domain\Content\Images\BrandKit;
use App\Domain\Content\Images\ImageBudget;
use App\Domain\Content\Images\PostTemplates;
use App\Domain\Content\Images\TemplateText;
use App\Domain\Content\Models\ContentImageCandidate;
use App\Domain\Content\Models\ContentImageGeneration;
use App\Domain\Content\Support\ContentAssetStore;
use App\Domain\Content\Support\ContentImageInspector;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Runs one image request on the queue (ADR-0022): for each candidate, a background (outside any transaction, with an
 * idempotency key per candidate so a retried job is never billed twice), the template, the render, the same checks as
 * an upload, and content-addressed storage. Some candidates are enough; none is a failure with a reason.
 */
final class RunImageGeneration
{
    public function __construct(
        private readonly PostTemplates $templates,
        private readonly BackgroundGenerator $generator,
        private readonly ImageRenderer $renderer,
        private readonly ContentImageInspector $inspector,
        private readonly ContentAssetStore $store,
        private readonly ImageBudget $budget,
    ) {}

    public function __invoke(int $generationId): void
    {
        $generation = ContentImageGeneration::query()->with('item.brand.currentProfile')->find($generationId);
        if ($generation === null || $generation->status !== GenerationStatus::Queued) {
            return;
        }
        $generation->forceFill(['status' => GenerationStatus::Running, 'started_at' => now()])->save();

        $kit = BrandKit::for($generation->item->brand);
        $template = $this->templates->find($generation->template);
        if ($kit === null || $template === null) {
            $this->fail($generation, 'template_missing', 'Template atau aset brand tidak ditemukan.');

            return;
        }

        $billed = 0.0;
        $requestIds = [];
        $failure = null;
        try {
            $text = TemplateText::from($template, $generation->text, []);
            for ($position = 1; $position <= $generation->candidates_requested; $position++) {
                $background = null;
                if ($generation->with_background) {
                    try {
                        $result = $this->generator->generate((string) $generation->prompt, "img-{$generation->public_id}-{$position}");
                    } catch (BackgroundFailed $failed) {
                        $failure = [$failed->reason, $failed->getMessage()];

                        continue;
                    }
                    $billed += $result->billedCoins;
                    if ($result->requestId !== null) {
                        $requestIds[] = $result->requestId;
                    }
                    $background = $this->dataUri($result->bytes);
                    if ($background === null) {
                        $failure = ['invalid_response', 'Gambar dari provider tidak dapat dibaca.'];

                        continue;
                    }
                }
                $this->storeCandidate($generation, $position, $this->renderer->render($template->compose($kit, $text, $background), $kit->fontDirectory()));
            }
        } catch (ContentActionRefused|InvalidContentImage|RuntimeException $e) {
            // A render or check failure is ours, not the provider's; its detail goes to the log, not to the screen.
            Log::channel('operations')->warning('content image render failed', ['generation' => $generation->public_id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            $failure = ['render_failed', 'Gambar gagal dirender. Coba lagi, atau hubungi admin bila berulang.'];
        } catch (Throwable $e) {
            $this->fail($generation, 'unexpected', 'Terjadi kesalahan saat membuat gambar.', $billed, $requestIds);

            throw $e;
        }

        $made = $generation->candidates()->count();
        $generation->forceFill([
            'status' => $made > 0 ? GenerationStatus::Succeeded : GenerationStatus::Failed,
            'error_code' => $made > 0 ? null : $failure[0] ?? 'no_candidate',
            'error_message' => $made > 0 ? null : $failure[1] ?? 'Tidak ada gambar yang berhasil dibuat.',
            'billed_coins' => $billed,
            'cost_rupiah' => $this->budget->cost($billed),
            'provider_request_ids' => $requestIds === [] ? null : $requestIds,
            'finished_at' => now(),
        ])->save();
    }

    /** The provider's bytes, decoded and re-encoded as a JPEG at most 1600 px long, as a data URI; null if unreadable. */
    private function dataUri(string $bytes): ?string
    {
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, 1600 / max($width, $height));
        if ($scale < 1) {
            $scaled = imagescale($image, (int) round($width * $scale), (int) round($height * $scale));
            $image = $scaled === false ? $image : $scaled;
        }
        ob_start();
        imagejpeg($image, null, 88);

        return 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean());
    }

    private function storeCandidate(ContentImageGeneration $generation, int $position, string $png): void
    {
        $path = tempnam(sys_get_temp_dir(), 'content-image-');
        if ($path === false) {
            throw new RuntimeException('No temporary file for a rendered image.');
        }
        try {
            file_put_contents($path, $png);
            $inspected = $this->inspector->inspect($path);
            ContentImageCandidate::query()->create([
                'content_image_generation_id' => $generation->id,
                'position' => $position,
                'disk' => $this->store->disk(),
                'path' => $this->store->put($path, $inspected),
                'checksum_sha256' => $inspected->checksum,
                'size_bytes' => $inspected->sizeBytes,
                'width' => $inspected->width,
                'height' => $inspected->height,
            ]);
        } finally {
            @unlink($path);
        }
    }

    /** @param  list<string>  $requestIds */
    private function fail(ContentImageGeneration $generation, string $code, string $message, float $billed = 0.0, array $requestIds = []): void
    {
        $generation->forceFill([
            'status' => GenerationStatus::Failed,
            'error_code' => $code,
            'error_message' => $message,
            'billed_coins' => $billed,
            'cost_rupiah' => $this->budget->cost($billed),
            'provider_request_ids' => $requestIds === [] ? null : $requestIds,
            'finished_at' => now(),
        ])->save();
    }
}
