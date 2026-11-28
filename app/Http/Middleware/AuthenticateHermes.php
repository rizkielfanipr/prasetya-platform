<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Auth\Models\User;
use App\Domain\Content\Hermes\Models\HermesServiceToken;
use App\Support\Api\ApiErrorCode;
use App\Support\Api\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Gate for the Hermes internal tools (ADR-0019). Off by default: the whole surface is a 404 until
 * CONTENT_HERMES_ENABLED is set. Usage: AuthenticateHermes::class.':content:read' for reads, and
 * AuthenticateHermes::class.':content:plan,write' for a write, which also needs the token's person to be active (§5).
 */
final class AuthenticateHermes
{
    /** Request attribute that carries the authenticated HermesServiceToken to the controllers. */
    public const string TOKEN = 'hermes_token';

    public static function token(Request $request): HermesServiceToken
    {
        $token = $request->attributes->get(self::TOKEN);
        assert($token instanceof HermesServiceToken);

        return $token;
    }

    /** The active person a write is recorded as; only on write routes, after the middleware checked them. */
    public static function actor(Request $request): User
    {
        $actor = self::token($request)->activeActor();
        assert($actor instanceof User);

        return $actor;
    }

    public function handle(Request $request, Closure $next, string $ability, ?string $mode = null): Response
    {
        if (! config('content.hermes.enabled')) {
            throw new NotFoundHttpException;
        }

        $plaintext = (string) $request->bearerToken();
        $token = $plaintext === '' ? null : HermesServiceToken::findActive($plaintext);

        if ($token === null) {
            throw new ApiException(ApiErrorCode::Unauthenticated, 'Token tidak valid.', 401);
        }

        if (! $token->hasAbility($ability)) {
            throw new ApiException(ApiErrorCode::Forbidden, 'Token tidak memiliki izin untuk tool ini.', 403);
        }

        if ($mode === 'write' && $token->activeActor() === null) {
            throw new ApiException(ApiErrorCode::Forbidden, 'Token ini tidak menulis atas nama pengguna aktif.', 403);
        }

        $token->forceFill(['last_used_at' => now()])->saveQuietly();
        $request->attributes->set(self::TOKEN, $token);

        return $next($request);
    }
}
