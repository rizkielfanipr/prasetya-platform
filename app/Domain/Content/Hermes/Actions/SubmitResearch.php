<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Auth\Models\User;
use App\Domain\Content\Enums\ResearchStatus;
use App\Domain\Content\Enums\SourceOrigin;
use App\Domain\Content\Hermes\Models\ContentAgentRun;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentResearchRun;
use App\Domain\Content\Models\ContentResearchSource;
use App\Domain\Content\Research\UrlPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * `submit_research` (ADR-0019 §5): one Hermes research step, written at once as a research run with its summary and its
 * sources. Every URL passes the same UrlPolicy as a person's, nothing is fetched, and all text is cleaned and bounded.
 * A URL the brand already has reuses that source and keeps its first title. Hermes never cites a source on an item.
 */
final class SubmitResearch
{
    public const int MAX_SOURCES = 10;

    public function __construct(private readonly RecordAudit $audit, private readonly UrlPolicy $policy) {}

    /**
     * @param  list<array{url: string, title: string, summary?: string|null, published_on?: string|null}>  $sources
     * @return array{run: ContentResearchRun, dropped: list<array{url: string, reason: string}>}
     */
    public function __invoke(ContentAgentRun $agentRun, ContentBrand $brand, User $actor, string $query, string $summary, array $sources): array
    {
        $accepted = [];
        $dropped = [];
        foreach (array_slice($sources, 0, self::MAX_SOURCES) as $source) {
            $url = trim($source['url']);
            $title = $this->policy->clean($source['title'], 300);
            $reason = $this->policy->refusal($url) ?? ($title === '' ? 'Judul kosong.' : null);
            if ($reason !== null) {
                $dropped[] = ['url' => mb_substr($url, 0, 300), 'reason' => $reason];

                continue;
            }
            $canonical = $this->policy->canonical($url);
            $accepted[$this->policy->identity($canonical)] ??= [
                'url' => $canonical,
                'title' => $title,
                'summary' => $this->policy->clean((string) ($source['summary'] ?? ''), (int) config('content.research.summary_max_chars')),
                'published_on' => $source['published_on'] ?? null,
            ];
        }
        if ($accepted === []) {
            throw ValidationException::withMessages(['sources' => 'Tidak ada sumber yang lolos kebijakan URL: '.implode(' ', array_column($dropped, 'reason'))]);
        }

        $run = DB::transaction(function () use ($agentRun, $brand, $actor, $query, $summary, $accepted, $dropped): ContentResearchRun {
            $run = ContentResearchRun::query()->create([
                'content_brand_id' => $brand->id,
                'content_agent_run_id' => $agentRun->id,
                'query' => $this->policy->clean($query, 300),
                'summary' => $this->policy->clean($summary, 2000),
                'status' => ResearchStatus::Succeeded,
                'provider' => 'hermes',
                'max_results' => self::MAX_SOURCES,
                'dropped_count' => count($dropped),
                'requested_by_user_id' => $actor->id,
                'started_at' => now(),
                'finished_at' => now(),
            ]);

            $ids = [];
            foreach ($accepted as $hash => $source) {
                $ids[] = (ContentResearchSource::query()->where('content_brand_id', $brand->id)->where('url_hash', $hash)->first()
                    ?? ContentResearchSource::query()->create([
                        'content_brand_id' => $brand->id,
                        'content_research_run_id' => $run->id,
                        'origin' => SourceOrigin::Hermes,
                        'url' => $source['url'],
                        'url_hash' => $hash,
                        'domain' => $this->policy->domain($source['url']),
                        'title' => $source['title'],
                        'summary' => $source['summary'] === '' ? null : $source['summary'],
                        'trust' => $this->policy->trust($source['url']),
                        'published_on' => $source['published_on'],
                        'fetched_at' => now(),
                        'added_by_user_id' => $actor->id,
                    ]))->id;
            }
            $run->update(['result_source_ids' => $ids, 'results_count' => count($ids)]);

            ($this->audit)('content.research_submitted', 'content_research_run', $run->public_id, $actor, null, [
                'brand' => $brand->code,
                'agent_run' => $agentRun->public_id,
                'sources' => count($ids),
                'dropped' => count($dropped),
            ]);

            return $run;
        });

        return ['run' => $run, 'dropped' => $dropped];
    }
}
