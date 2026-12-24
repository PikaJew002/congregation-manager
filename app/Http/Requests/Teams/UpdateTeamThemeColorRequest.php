<?php

namespace App\Http\Requests\Teams;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateTeamThemeColorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('update', $this->route('team'));
    }

    protected function prepareForValidation(): void
    {
        $color = $this->input('theme_color');

        if (is_string($color)) {
            $color = strtolower(ltrim(trim($color), '#'));
            $this->merge(['theme_color' => $color === '' ? null : '#'.$color]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'theme_color' => ['present', 'nullable', 'string', 'regex:/\A#[0-9a-f]{6}\z/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'theme_color.regex' => 'Enter a color code such as #173b63.',
        ];
    }
}
