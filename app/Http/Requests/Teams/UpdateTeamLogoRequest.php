<?php

namespace App\Http\Requests\Teams;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * The settings page turns SVGs and other formats into PNGs, and shrinks big
 * images, before they get here. SVG files are never accepted: they can carry
 * scripts.
 */
class UpdateTeamLogoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('update', $this->route('team'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // The dimensions keep the decoded image within PHP's memory limit.
            'logo' => ['bail', 'required', 'file', 'max:5120', 'mimetypes:image/png,image/jpeg,image/webp', 'dimensions:max_width=4000,max_height=4000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'logo.required' => 'Choose an image.',
            'logo.uploaded' => 'The image did not upload. It may be too large.',
            'logo.max' => 'Use an image smaller than 5 MB.',
            'logo.mimetypes' => 'Use a PNG, JPEG or WebP image.',
            'logo.dimensions' => 'Use an image no more than 4000 pixels wide or tall.',
        ];
    }
}
