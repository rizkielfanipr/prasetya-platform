<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Content\Hermes\Models\HermesServiceToken;
use App\Support\Api\ApiErrorCode;
use App\Support\Api\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Gate for the Hermes internal tools (ADR-0019). Off by default: the whole surface is a 404 until
 * CONTENT_HERMES_ENABLED is set. Usage: AuthenticateHermes::class.':content:read'.
 */
final class AuthenticateHermes
{
    public function handle(Request $request, Closure $next, string $ability): Response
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

        $token->forceFill(['last_used_at' => now()])->saveQuietly();

        return $next($request);
    }
}
