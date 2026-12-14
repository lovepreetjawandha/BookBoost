<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates and sanitizes admin replies to contact inquiries.
 */
class ReplyInquiryRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * Strip HTML tags and normalize whitespace before validation.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reply_message'))) {
            $this->merge([
                'reply_message' => trim(strip_tags($this->input('reply_message'))),
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'reply_message' => ['required', 'string', 'min:5', 'max:3000'],
        ];
    }
}
