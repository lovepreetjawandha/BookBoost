<?php

namespace App\Http\Requests\Admin;

use Illuminate\Validation\Rule;

/**
 * Validates and sanitizes admin genre creation requests.
 */
class StoreGenreRequest extends GenreFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:80', Rule::unique('genres', 'name')],
            'slug' => ['required_with:name', 'string', 'min:1', 'max:80', Rule::unique('genres', 'slug')],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
