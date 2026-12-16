<?php

namespace App\Http\Requests\Author;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Validates and sanitizes author book creation requests.
 */
class StoreBookRequest extends BookFormRequest
{
    /**
     * Require newly created books to use an active genre.
     */
    protected function genreExistsRule(): Exists
    {
        return Rule::exists('genres', 'id')->where('active', true);
    }
}
