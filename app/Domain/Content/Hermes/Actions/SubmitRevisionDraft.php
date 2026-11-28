<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Auth\Models\User;
use App\Domain\Content\Hermes\Models\ContentAgentRun;
use App\Domain\Content\Hermes\Support\HermesDraftPolicy;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Models\ContentRevision;
use App\Domain\Content\Support\ContentRuleValidator;
use App\Domain\Content\Support\RevisionCopier;
use App\Domain\Content\Support\RuleFinding;
use App\Support\Api\ApiErrorCode;
use App\Support\Api\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * `submit_revision_draft` (ADR-0019 §5, phase 3b): Hermes' copy as revision N+1 of a Draft a person created from its
 * proposal. Never an edit in place, never a status change, never the image. Refused once a person has written on the
 * item, or when the revision Hermes read has changed since. The rule check runs on the result, as for a person; errors
 * do not block a draft, they block Ready, which only a person can mark.
 */
final class SubmitRevisionDraft
{
    public function __construct(
        private readonly RecordAudit $audit,
        private readonly HermesDraftPolicy $policy,
        private readonly RevisionCopier $copier,
        private readonly ContentRuleValidator $rules,
    ) {}

    /**
     * @param  array<string, string|null>  $fields  a subset of ContentRevision::FIELDS
     * @return array{revision: ContentRevision, findings: list<RuleFinding>}
     */
    public function __invoke(ContentAgentRun $agentRun, ContentBrand $brand, User $actor, ContentItem $item, string $revisionVersion, array $fields, ?string $note): array
    {
        $revision = DB::transaction(function () use ($agentRun, $brand, $actor, $item, $revisionVersion, $fields, $note): ContentRevision {
            $item = ContentItem::query()->with('activeRevision.asset')->whereKey($item->id)->where('content_brand_id', $brand->id)->lockForUpdate()->firstOrFail();
            $refusal = $this->policy->refusal($item);
            if ($refusal !== null) {
                throw new ApiException(ApiErrorCode::from($refusal), HermesDraftPolicy::MESSAGES[$refusal], 409);
            }
            $base = $item->activeRevision ?? throw new ApiException(ApiErrorCode::RevisionStale, 'Konten ini belum punya revisi.', 409);
            if (! hash_equals(HermesDraftPolicy::version($base), $revisionVersion)) {
                throw new ApiException(ApiErrorCode::RevisionStale, 'Revisi aktif sudah berubah sejak dibaca. Baca ulang dengan get_item_draft.', 409);
            }

            $fields = array_map(static fn (?string $value): ?string => $value === null || trim($value) === '' ? null : trim(str_replace("\r\n", "\n", $value)), array_intersect_key($fields, array_flip(ContentRevision::FIELDS)));
            $revision = $this->copier->copy($item, $base, $actor, [...$fields, 'content_agent_run_id' => $agentRun->id]);
            $item->forceFill(['active_revision_id' => $revision->id])->save();

            ($this->audit)('hermes_revision.submitted', 'content_item', $item->public_id, $actor, ['revision' => $base->number], [
                'revision' => $revision->number,
                'agent_run' => $agentRun->public_id,
                'fields' => array_keys($fields),
                'note' => $note === null ? null : mb_substr(trim($note), 0, 500),
            ]);

            return $revision;
        });

        return ['revision' => $revision, 'findings' => $this->rules->check($item->refresh(), $revision->refresh())];
    }
}
