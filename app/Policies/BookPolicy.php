<?php

namespace App\Policies;

use App\Models\Book;
use App\Models\User;

/**
 * Authorizes author-scoped CRUD operations on Book models.
 */
class BookPolicy
{
    /**
     * Determine whether the user can list their own books.
     */
    public function viewAny(User $user): bool
    {
        return $user->isAuthor();
    }

    /**
     * Determine whether the user can view the given book.
     */
    public function view(User $user, Book $book): bool
    {
        return $user->isAuthor() && $book->user_id === $user->id;
    }

    /**
     * Determine whether the user can create books.
     */
    public function create(User $user): bool
    {
        return $user->isAuthor();
    }

    /**
     * Determine whether the user can update the given book.
     */
    public function update(User $user, Book $book): bool
    {
        return $user->isAuthor() && $book->user_id === $user->id;
    }

    /**
     * Determine whether the user can delete the given book.
     */
    public function delete(User $user, Book $book): bool
    {
        return $user->isAuthor() && $book->user_id === $user->id;
    }
}
