<?php

declare(strict_types=1);

namespace App\Domain\Content\Jobs;

use App\Domain\Content\Actions\RunImageGeneration;
use App\Domain\Content\Enums\GenerationStatus;
use App\Domain\Content\Models\ContentImageGeneration;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Runs one image request on the content-ai queue (ADR-0022). Never retried: a provider retry happens per candidate. */
final class GenerateContentImage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout;

    public function __construct(public readonly int $generationId)
    {
        $perCandidate = (int) config('content.images.timeout_seconds') + (int) config('content.images.poll_seconds');
        $this->timeout = $perCandidate * max(1, (int) config('content.images.candidates')) + 60;
    }

    public function handle(RunImageGeneration $run): void
    {
        $run($this->generationId);
    }

    /** An unexpected crash still closes the request, so the item is not blocked until it goes stale. */
    public function failed(?Throwable $exception): void
    {
        ContentImageGeneration::query()->whereKey($this->generationId)->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Running])->update([
            'status' => GenerationStatus::Failed,
            'error_code' => 'crashed',
            'error_message' => 'Proses gambar berhenti tanpa hasil. Coba lagi.',
            'finished_at' => now(),
        ]);
    }
}
