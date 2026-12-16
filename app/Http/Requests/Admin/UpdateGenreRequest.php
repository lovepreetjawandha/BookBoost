<?php

namespace App\Http\Requests\Admin;

use App\Models\Genre;
use Illuminate\Validation\Rule;

/**
 * Validates and sanitizes admin genre update requests while preserving slug immutability.
 */
class UpdateGenreRequest extends GenreFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $routeGenre = $this->route('genre');
        $genreId = $routeGenre instanceof Genre ? $routeGenre->id : $routeGenre;

        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:80', Rule::unique('genres', 'name')->ignore($genreId)],
            'slug' => ['sometimes', 'required_with:name', 'string', 'min:1', 'max:80', Rule::unique('genres', 'slug')->ignore($genreId)],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
