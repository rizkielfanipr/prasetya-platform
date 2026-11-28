<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal\Content;

use App\Domain\Content\Hermes\Tools\ReadBrandProfile;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Hermes tool `get_brand_profile` (ADR-0019). */
final class BrandProfileController
{
    public function __invoke(Request $request, ReadBrandProfile $read): JsonResponse
    {
        $validated = $request->validate(['brand_code' => ['required', 'string', 'max:64']]);

        return ApiResponse::success($read($validated['brand_code']));
    }
}
