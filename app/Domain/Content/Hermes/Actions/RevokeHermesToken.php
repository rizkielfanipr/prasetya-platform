<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Content\Hermes\Models\HermesServiceToken;
use Illuminate\Support\Facades\DB;

/** Stops a Hermes token at once (ADR-0019). False when the id is unknown or already revoked. */
final class RevokeHermesToken
{
    public function __construct(private readonly RecordAudit $audit) {}

    public function __invoke(string $publicId): bool
    {
        return DB::transaction(function () use ($publicId): bool {
            $token = HermesServiceToken::query()->where('public_id', $publicId)->whereNull('revoked_at')->lockForUpdate()->first();

            if ($token === null) {
                return false;
            }

            $token->update(['revoked_at' => now()]);
            ($this->audit)('hermes_token.revoked', 'hermes_service_token', $token->public_id, null, null, ['name' => $token->name]);

            return true;
        });
    }
}
