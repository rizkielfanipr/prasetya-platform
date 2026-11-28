<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Models;

use App\Domain\Auth\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A Hermes service token (ADR-0019). The plaintext is `<public_id>.<secret>`, shown once; only its SHA-256 is kept.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string $token_hash
 * @property list<string> $abilities
 * @property int|null $acting_user_id the person every Hermes write is recorded as (ADR-0019 §5)
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 * @property-read User|null $actingUser
 */
final class HermesServiceToken extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public static function hash(string $plaintext): string
    {
        return hash('sha256', $plaintext);
    }

    /** The active token this plaintext belongs to, or null. Compares hashes in constant time. */
    public static function findActive(string $plaintext): ?self
    {
        [$publicId] = explode('.', $plaintext, 2);
        $token = self::query()->where('public_id', $publicId)->whereNull('revoked_at')->first();

        return $token !== null && hash_equals($token->token_hash, self::hash($plaintext)) ? $token : null;
    }

    /** @return BelongsTo<User, $this> */
    public function actingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acting_user_id');
    }

    /** The person writes are recorded as, or null when the token has none or that person was deactivated. */
    public function activeActor(): ?User
    {
        $actor = $this->actingUser;

        return $actor !== null && $actor->is_active ? $actor : null;
    }

    public function hasAbility(string $ability): bool
    {
        return in_array($ability, $this->abilities, true);
    }

    protected function casts(): array
    {
        return ['abilities' => 'array', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
