<?php

namespace App\Http\Requests\Teams;

use App\Storage\CongregationStorage;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UpdateTeamStorageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('update', $this->route('team'));
    }

    protected function prepareForValidation(): void
    {
        $trim = fn (string $key, bool $lower = false) => is_string($this->input($key))
            ? (($value = trim((string) $this->input($key))) === '' ? null : ($lower ? strtolower($value) : $value))
            : $this->input($key);

        $this->merge([
            'r2_account_id' => $trim('r2_account_id', true),
            'r2_bucket' => $trim('r2_bucket'),
            'r2_access_key_id' => $trim('r2_access_key_id'),
            'public_media_url' => is_string($url = $trim('public_media_url')) ? rtrim($url, '/') : $url,
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'r2_account_id' => ['nullable', 'string', 'regex:/^[0-9a-f]{32}$/'],
            'r2_jurisdiction' => ['required', Rule::in(CongregationStorage::JURISDICTIONS)],
            // R2 bucket names: 3-63 lowercase letters, numbers and hyphens.
            'r2_bucket' => ['nullable', 'string', 'regex:/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/'],
            'r2_access_key_id' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9]+$/'],
            'r2_secret_access_key' => ['nullable', 'string', 'max:255'],
            'clear_r2_secret_access_key' => ['sometimes', 'boolean'],
            'public_media_url' => ['nullable', 'string', 'max:2048', 'url:https'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'r2_account_id.regex' => 'The account ID is 32 letters and numbers, shown on the R2 overview page in Cloudflare.',
            'r2_bucket.regex' => 'Bucket names are 3 to 63 lowercase letters, numbers and hyphens.',
            'r2_access_key_id.regex' => 'The access key ID has only letters and numbers.',
            'public_media_url.url' => 'Enter the bucket\'s public address, starting with https://.',
        ];
    }
}
