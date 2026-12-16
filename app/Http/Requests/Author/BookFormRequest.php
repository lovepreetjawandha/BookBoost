<?php

namespace App\Http\Requests\Author;

use App\Models\Book;
use App\Rules\ValidCoverImage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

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
            'genre_id' => ['required', 'integer', $this->genreExistsRule()],
            'price' => ['required', 'numeric', 'min:0', 'max:999.99'],
            'status' => ['sometimes', Rule::in([Book::STATUS_DRAFT, Book::STATUS_PUBLISHED])],
            'cover_image' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp,gif,bmp,avif', 'max:2048', new ValidCoverImage],
        ];
    }

    /**
     * Build the existence constraint for genre_id selection.
     */
    protected function genreExistsRule(): Exists
    {
        return Rule::exists('genres', 'id')->where('active', true);
    }

    /**
     * Return explicit, user-friendly validation messages for cover image formats and size limits.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $formatMessage = 'Please upload an allowed image format only ('.ValidCoverImage::ALLOWED_FORMATS_LABEL.').';

        return [
            'genre_id.required' => 'Please select a book genre.',
            'genre_id.exists' => 'Please select a valid active genre.',
            'cover_image.image' => $formatMessage,
            'cover_image.mimes' => $formatMessage,
            'cover_image.max' => 'Cover image must be 2 MB or smaller.',
        ];
    }
}
