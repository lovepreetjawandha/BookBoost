<?php

namespace App\Http\Requests\Author;

use App\Models\Book;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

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

    /**
     * Allow any active genre or the book's current genre if an admin later deactivated it.
     */
    protected function genreExistsRule(): Exists
    {
        $book = $this->route('book');
        $currentGenreId = $book instanceof Book ? $book->genre_id : null;

        return Rule::exists('genres', 'id')->where(function ($query) use ($currentGenreId): void {
            $query->where(function ($subQuery) use ($currentGenreId): void {
                $subQuery->where('active', true);

                if ($currentGenreId !== null) {
                    $subQuery->orWhere('id', $currentGenreId);
                }
            });
        });
    }
}
