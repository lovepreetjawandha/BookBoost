<?php

namespace App\Http\Requests\Public;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates downstream campaign proceed tracking beacons from the public SPA.
 */
class TrackCampaignProceedRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normalize incoming delivery token whitespace before validation.
     */
    protected function prepareForValidation(): void
    {
        $token = $this->input('delivery_token');

        if (is_string($token)) {
            $this->merge([
                'delivery_token' => trim($token),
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
            'delivery_token' => ['required', 'string', 'regex:/^[A-Za-z0-9]{24}\z/'],
        ];
    }
}
