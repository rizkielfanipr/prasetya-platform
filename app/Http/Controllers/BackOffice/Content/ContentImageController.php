<?php

declare(strict_types=1);

namespace App\Http\Controllers\BackOffice\Content;

use App\Domain\Auth\Models\User;
use App\Domain\Content\Actions\RequestImageGeneration;
use App\Domain\Content\Actions\UseImageCandidate;
use App\Domain\Content\Exceptions\ContentActionRefused;
use App\Domain\Content\Exceptions\InvalidContentImage;
use App\Domain\Content\Models\ContentImageCandidate;
use App\Domain\Content\Models\ContentItem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Post images (ADR-0022): request candidates for a Draft, view one, and choose one as the post's image. */
final class ContentImageController
{
    public function store(Request $request, ContentItem $item, RequestImageGeneration $requestImages): RedirectResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'string', 'size:26'],
            'template' => ['required', 'string', 'max:32'],
            'text' => ['required', 'array'],
            'text.eyebrow' => ['nullable', 'string', 'max:200'],
            'text.headline' => ['nullable', 'string', 'max:200'],
            'text.emphasis' => ['nullable', 'string', 'max:200'],
            'text.subline' => ['nullable', 'string', 'max:300'],
            'text.cta' => ['nullable', 'string', 'max:200'],
            'text.points' => ['nullable', 'array', 'max:5'],
            'text.points.*' => ['nullable', 'string', 'max:200'],
            'visual_direction' => ['nullable', 'string', 'max:1000'],
            'with_background' => ['required', 'boolean'],
        ]);

        try {
            /** @var array<string, mixed> $text */
            $text = $data['text'];
            $visual = $data['visual_direction'] ?? null;
            $generation = $requestImages($item, (string) $data['revision'], (string) $data['template'], $text, is_string($visual) ? $visual : null, (bool) $data['with_background'], $this->actor($request));
        } catch (ContentActionRefused $refused) {
            return back()->with('error', $refused->getMessage());
        }

        return back()->with('success', $generation->with_background
            ? 'Gambar sedang dibuat. Pilih salah satu kandidat setelah selesai.'
            : 'Gambar template sedang dirender.');
    }

    public function show(ContentImageCandidate $candidate): StreamedResponse
    {
        $disk = Storage::disk($candidate->disk);
        abort_unless($disk->exists($candidate->path), 404);

        return $disk->response($candidate->path, "kandidat-{$candidate->public_id}.png", [
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function use(Request $request, ContentImageCandidate $candidate, UseImageCandidate $use): RedirectResponse
    {
        $data = $request->validate(['revision' => ['required', 'string', 'size:26']]);
        try {
            $revision = $use($candidate, (string) $data['revision'], $this->actor($request));
        } catch (ContentActionRefused|InvalidContentImage $refused) {
            return back()->with('error', $refused->getMessage());
        }

        return back()->with('success', "Gambar dipakai di revisi {$revision->number}.");
    }

    private function actor(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
