<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/**
 * Shared authorization, HTML sanitization, and slug derivation for admin genre requests.
 */
abstract class GenreFormRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * Strip HTML tags, trim whitespace, and derive a canonical slug from name when present.
     */
    protected function prepareForValidation(): void
    {
        $rawName = $this->input('name');

        if (is_string($rawName)) {
            $name = trim(strip_tags($rawName));

            $this->merge([
                'name' => $name,
                'slug' => Str::slug($name),
            ]);

            return;
        }

        // Prevent client-supplied slug values from bypassing server-side derivation.
        $this->getInputSource()->remove('slug');
    }

    /**
     * Return clear validation messages for derived slug failures.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'slug.required_with' => 'The genre name must contain at least one letter or number.',
            'slug.min' => 'The genre name must contain at least one letter or number.',
            'slug.unique' => 'A genre with a matching slug already exists.',
        ];
    }
}
