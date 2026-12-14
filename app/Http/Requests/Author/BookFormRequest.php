<?php

namespace App\Http\Requests\Author;

use App\Models\Book;
use App\Rules\ValidCoverImage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shared validation and HTML sanitization rules for author book create and update requests.
 */
abstract class BookFormRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isAuthor() ?? false;
    }

    /**
     * Strip HTML tags and normalize whitespace on title and description before validation.
     */
    protected function prepareForValidation(): void
    {
        $updates = [];

        if (is_string($this->input('title'))) {
            $updates['title'] = trim(strip_tags($this->input('title')));
        }

        if (is_string($this->input('description'))) {
            $updates['description'] = trim(strip_tags($this->input('description')));
        }

        if ($updates !== []) {
            $this->merge($updates);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:2', 'max:180'],
            'description' => ['required', 'string', 'min:10', 'max:5000'],
            'price' => ['required', 'numeric', 'min:0', 'max:999.99'],
            'status' => ['sometimes', Rule::in([Book::STATUS_DRAFT, Book::STATUS_PUBLISHED])],
            'cover_image' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:2048', new ValidCoverImage],
        ];
    }
}
