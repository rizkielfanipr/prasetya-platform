<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal\Content;

use App\Domain\Content\Hermes\Tools\ReadContentRules;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Hermes tool `get_content_rules` (ADR-0019). */
final class ContentRulesController
{
    public function __invoke(Request $request, ReadContentRules $read): JsonResponse
    {
        $validated = $request->validate(['brand_code' => ['required', 'string', 'max:64']]);

        return ApiResponse::success($read($validated['brand_code']));
    }
}
