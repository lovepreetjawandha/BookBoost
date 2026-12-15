<?php

namespace App\Http\Requests\Author;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates checkout initiation payloads for promoting an author's book.
 */
class CreateCheckoutRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isAuthor() ?? false;
    }

    /**
     * Normalize string book_token inputs without mutating non-string payloads.
     */
    protected function prepareForValidation(): void
    {
        $bookToken = $this->input('book_token');

        if (is_string($bookToken)) {
            $this->merge([
                'book_token' => trim($bookToken, " \t\n\r"),
            ]);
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
            'book_token' => ['bail', 'required', 'string', 'regex:/^[A-Za-z0-9]{24}$/', 'exists:books,public_token'],
            'plan_id' => ['required', 'integer', 'exists:promotion_plans,id'],
            'promotion_date' => ['required', 'date', 'after_or_equal:today'],
        ];
    }
}
