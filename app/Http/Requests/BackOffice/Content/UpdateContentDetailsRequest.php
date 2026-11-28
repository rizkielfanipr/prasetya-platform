<?php

declare(strict_types=1);

namespace App\Http\Requests\BackOffice\Content;

use App\Domain\Content\Support\ContentPlan;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateContentDetailsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        // Themes are labels (ADR-0017): one can be picked, or named to add it.
        return [...ContentDetailsRules::rules(), 'new_theme' => ['nullable', 'string', 'max:80', 'prohibits:theme']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [...ContentDetailsRules::messages(), 'new_theme.prohibits' => 'Pilih tema yang ada atau tulis tema baru, tidak keduanya.'];
    }

    public function plan(): ContentPlan
    {
        return ContentDetailsRules::plan($this);
    }
}
