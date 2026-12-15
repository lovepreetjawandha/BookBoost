<?php

namespace App\Http\Requests\Author;

use App\Models\Book;

/**
 * Validates and sanitizes author book update requests.
 */
class UpdateBookRequest extends BookFormRequest
{
    /**
     * Determine if the user is authorized to update the target book.
     */
    public function authorize(): bool
    {
        $user = $this->user();
        $book = $this->route('book');

        return $user !== null && $book instanceof Book && $user->can('update', $book);
    }
}
