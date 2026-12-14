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
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'book_id' => ['required', 'integer', 'exists:books,id'],
            'plan_id' => ['required', 'integer', 'exists:promotion_plans,id'],
            'promotion_date' => ['required', 'date', 'after_or_equal:today'],
        ];
    }
}
