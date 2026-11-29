<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Domain\Content\Actions\RequestImageGeneration;
use App\Domain\Content\Contracts\BackgroundGenerator;
use App\Domain\Content\Images\BrandKit;
use App\Domain\Content\Images\ImageBudget;
use App\Domain\Content\Images\PostTemplate;
use App\Domain\Content\Images\PostTemplates;
use App\Domain\Content\Models\ContentImageCandidate;
use App\Domain\Content\Models\ContentImageGeneration;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Models\ContentRevision;
use App\Support\BusinessTime;

/** "Buat gambar" on a Draft (ADR-0022): the brand's templates, what an AI background costs, and the latest request. */
final class ContentImagePresenter
{
    /** @return array<string, mixed> */
    public static function forItem(ContentItem $item, ContentRevision $revision, RequestImageGeneration $request, PostTemplates $templates, BackgroundGenerator $generator, ImageBudget $budget): array
    {
        $kit = BrandKit::for($item->brand);
        $candidates = max(1, (int) config('content.images.candidates'));
        $latest = ContentImageGeneration::query()->where('content_item_id', $item->id)->with('candidates')->latest('id')->first();

        return [
            'unavailableReason' => $request->reason($item, 0),
            'backgroundUnavailableReason' => $kit === null ? null : $request->reason($item, $candidates),
            'templates' => $kit === null ? [] : array_map(static fn (PostTemplate $t): array => [
                'code' => $t->code(),
                'label' => $t->label(),
                'description' => $t->description(),
                'background' => $t->background()->value,
                'preview' => '/images/content-templates/'.strtolower($kit->code)."/{$t->code()}.png",
                'slots' => array_map(static fn (string $name, array $slot): array => [
                    'name' => $name,
                    'label' => $slot['label'],
                    'kind' => $slot['kind'],
                    'max' => $slot['max'],
                    'required' => $slot['required'],
                    'items' => $slot['items'] ?? null,
                ], array_keys($t->slots()), $t->slots()),
            ], $templates->all()),
            'ctas' => array_values(array_map('strval', $item->brand->currentProfile->allowed_ctas ?? [])),
            'defaults' => ['headline' => mb_substr($item->title, 0, 60), 'visualDirection' => $revision->visual_direction],
            'candidatesPerRequest' => $candidates,
            'costPerRequestRupiah' => $budget->estimate($candidates),
            'budget' => ['spentRupiah' => $budget->spentThisMonth(), 'limitRupiah' => $budget->limit()],
            'provider' => $generator->provider(),
            'current' => $latest === null ? null : self::generation($latest),
        ];
    }

    /** @return array<string, mixed> */
    public static function generation(ContentImageGeneration $generation): array
    {
        return [
            'id' => $generation->public_id,
            'status' => $generation->status->value,
            'template' => $generation->template,
            'withBackground' => $generation->with_background,
            'costRupiah' => $generation->cost_rupiah,
            'errorMessage' => $generation->error_message,
            'createdAt' => $generation->created_at->toIso8601ZuluString(),
            'finishedAt' => $generation->finished_at?->setTimezone(BusinessTime::zone())->toIso8601String(),
            'candidates' => $generation->candidates->map(static fn (ContentImageCandidate $c): array => [
                'id' => $c->public_id,
                'url' => route('content.image-candidates.show', $c),
                'position' => $c->position,
                'chosen' => $c->chosen_at !== null,
            ])->values()->all(),
        ];
    }
}
