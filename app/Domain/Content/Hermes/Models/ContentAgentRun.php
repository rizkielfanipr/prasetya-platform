<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Models;

use App\Domain\Content\Models\ContentBrand;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One Hermes session for one brand (ADR-0019 §3). Limits are copied from config at start, so a config change never
 * alters a running run. `spent_usd` is what Hermes reports; the application never enforces it.
 *
 * @property int $id
 * @property string $public_id
 * @property int $hermes_service_token_id
 * @property int $content_brand_id
 * @property string $objective
 * @property string $status
 * @property int $tool_call_count
 * @property int $max_tool_calls
 * @property Carbon $expires_at
 * @property string|null $spent_usd
 * @property string|null $outcome
 * @property array<string, int>|null $trace_summary
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 * @property-read ContentBrand $brand
 */
final class ContentAgentRun extends Model
{
    use HasUlids;

    public const string RUNNING = 'RUNNING';

    public const string COMPLETED = 'COMPLETED';

    public const string FAILED = 'FAILED';

    public const string CANCELLED = 'CANCELLED';

    public const string TIMED_OUT = 'TIMED_OUT';

    protected $guarded = [];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /** @return BelongsTo<ContentBrand, $this> */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(ContentBrand::class, 'content_brand_id');
    }

    public function isOpen(): bool
    {
        return $this->status === self::RUNNING && $this->expires_at->isFuture();
    }

    /** @return array<string, mixed> The run as Hermes sees it. */
    public function toContract(): array
    {
        return [
            'agent_run_id' => $this->public_id,
            'brand_code' => $this->brand->code,
            'status' => $this->status,
            'tool_call_count' => $this->tool_call_count,
            'max_tool_calls' => $this->max_tool_calls,
            'expires_at' => $this->expires_at->toIso8601ZuluString(),
            'finished_at' => $this->finished_at?->toIso8601ZuluString(),
        ];
    }

    protected function casts(): array
    {
        return [
            'tool_call_count' => 'integer',
            'max_tool_calls' => 'integer',
            'expires_at' => 'datetime',
            'spent_usd' => 'decimal:6',
            'trace_summary' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
