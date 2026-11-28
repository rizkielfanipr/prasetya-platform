<?php

declare(strict_types=1);

namespace App\Http\Requests\BackOffice\Content;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The post's content and, optionally, a new image. The fields' limits are ContentRevisionRules, shared with Hermes. The
 * image's type, ratio, and size are decided from its bytes by ContentImageInspector, not here.
 */
final class SaveContentRevisionRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'revision' => ['required', 'string', 'size:26'],
            ...ContentRevisionRules::fields(),
            'image' => ['nullable', 'file', 'max:8192'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['image.max' => 'Ukuran gambar maksimal 8 MB.', 'image.uploaded' => 'Gambar gagal diunggah. Ukuran maksimal 8 MB.'];
    }
}
