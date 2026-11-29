<?php

declare(strict_types=1);

namespace App\Integrations\ContentImage;

use App\Domain\Content\Contracts\BackgroundGenerator;
use App\Domain\Content\Images\BackgroundFailed;
use App\Domain\Content\Images\GeneratedBackground;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Backgrounds through KelontongAI's Image API (its developer guide, 2026-11-29): `POST /images/generations` with one
 * image per call as `data[0].b64_json`, `billed_coins` in the answer, and an `Idempotency-Key` that makes a retry with
 * the same body free. HTTP 202 means the job is still running; it is fetched by `request_id` after `Retry-After`.
 *
 * Never logs or returns the key, the Authorization header, or a raw response body.
 */
final class KelontongBackgroundGenerator implements BackgroundGenerator
{
    public function provider(): string
    {
        return 'kelontong';
    }

    public function model(): ?string
    {
        $model = (string) config('content.images.model');

        return $model === '' ? null : $model;
    }

    public function unavailableReason(): ?string
    {
        $missing = array_keys(array_filter([
            'CONTENT_IMAGE_BASE_URL' => ! str_starts_with((string) config('content.images.base_url'), 'https://'),
            'CONTENT_IMAGE_API_KEY' => blank(config('content.images.api_key')),
            'CONTENT_IMAGE_MODEL' => $this->model() === null,
        ]));

        return $missing === [] ? null : 'Provider gambar belum lengkap dikonfigurasi: '.implode(', ', $missing).'.';
    }

    public function generate(string $prompt, string $idempotencyKey): GeneratedBackground
    {
        $response = $this->send(fn (PendingRequest $http): Response => $http->withHeaders(['Idempotency-Key' => $idempotencyKey])->post('/images/generations', [
            'model' => $this->model(),
            'prompt' => $prompt,
            'n' => 1,
            'response_format' => 'b64_json',
            'stream' => false,
            'ratio' => (string) config('content.images.ratio'),
        ]));

        $deadline = now()->addSeconds((int) config('content.images.poll_seconds'));
        while ($response->status() === 202) {
            $requestId = $response->json('request_id');
            if (! is_string($requestId) || $requestId === '' || now()->greaterThan($deadline)) {
                throw BackgroundFailed::because('timeout', 'Provider gambar belum selesai dalam batas waktu.');
            }
            Sleep::for(min(10, max(1, (int) $response->header('Retry-After'))))->seconds();
            $response = $this->send(fn (PendingRequest $http): Response => $http->get('/images/generations/'.rawurlencode($requestId)));
        }

        $this->refuseFailure($response);
        $b64 = $response->json('data.0.b64_json');
        $bytes = is_string($b64) ? base64_decode($b64, true) : false;
        if ($bytes === false || $bytes === '') {
            throw BackgroundFailed::because('invalid_response', 'Provider gambar tidak mengirim gambar.');
        }
        $requestId = $response->json('request_id');

        return new GeneratedBackground($bytes, is_string($requestId) ? $requestId : null, (float) $response->json('billed_coins', 0));
    }

    /** @param  callable(PendingRequest): Response  $call */
    private function send(callable $call): Response
    {
        try {
            return $call(Http::baseUrl(rtrim((string) config('content.images.base_url'), '/'))
                ->withToken((string) config('content.images.api_key'))
                ->withUserAgent('prasetya-platform/content-images')
                ->acceptJson()
                ->timeout((int) config('content.images.timeout_seconds')));
        } catch (ConnectionException $e) {
            $timedOut = str_contains(strtolower($e->getMessage()), 'timed out');

            throw BackgroundFailed::because($timedOut ? 'timeout' : 'unreachable', $timedOut ? 'Provider gambar tidak menjawab tepat waktu.' : 'Provider gambar tidak dapat dihubungi.');
        }
    }

    private function refuseFailure(Response $response): void
    {
        $status = $response->status();
        $reason = match (true) {
            $status === 401, $status === 403 => ['auth', 'API key provider gambar ditolak. Periksa CONTENT_IMAGE_API_KEY.'],
            $status === 402 => ['auth', 'Saldo Coin provider gambar tidak cukup.'],
            $status === 409 => ['bad_request', 'Provider gambar menolak permintaan ulang dengan isi berbeda (409).'],
            $status === 429 => ['rate_limited', 'Provider gambar membatasi permintaan (429).'],
            $status >= 500 => ['server_error', "Provider gambar sedang bermasalah ({$status})."],
            ! $response->successful() => ['bad_request', "Provider gambar menolak permintaan ({$status}). Periksa CONTENT_IMAGE_MODEL dan CONTENT_IMAGE_RATIO."],
            default => null,
        };
        if ($reason !== null) {
            throw BackgroundFailed::because($reason[0], $reason[1]);
        }
    }
}
