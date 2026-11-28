<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Content\Exceptions\ContentActionRefused;
use App\Domain\Content\Hermes\Models\HermesServiceToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Mints a Hermes service token (ADR-0019). Returns the plaintext once; it is never stored, logged, or audited. */
final class IssueHermesToken
{
    public function __construct(private readonly RecordAudit $audit) {}

    /**
     * @param  list<string>  $abilities
     * @return array{token: HermesServiceToken, plaintext: string}
     */
    public function __invoke(string $name, array $abilities): array
    {
        $abilities = array_values(array_unique($abilities));
        $unknown = array_diff($abilities, (array) config('content.hermes.token_abilities'));

        if (trim($name) === '' || $abilities === [] || $unknown !== []) {
            throw ContentActionRefused::because($unknown !== [] ? 'Ability tidak dikenal: '.implode(', ', $unknown).'.' : 'Isi nama dan minimal satu ability.');
        }

        return DB::transaction(function () use ($name, $abilities): array {
            $publicId = (string) Str::ulid();
            $plaintext = $publicId.'.'.Str::random(40);
            $token = HermesServiceToken::query()->create([
                'public_id' => $publicId,
                'name' => trim($name),
                'token_hash' => HermesServiceToken::hash($plaintext),
                'abilities' => $abilities,
            ]);

            ($this->audit)('hermes_token.issued', 'hermes_service_token', $token->public_id, null, null, ['name' => $token->name, 'abilities' => $abilities]);

            return ['token' => $token, 'plaintext' => $plaintext];
        });
    }
}
