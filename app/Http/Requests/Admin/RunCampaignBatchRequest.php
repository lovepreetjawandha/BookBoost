<?php

namespace App\Http\Requests\Admin;

use App\Models\DailyCampaign;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates admin requests to trigger an isolated promotional email test batch.
 */
class RunCampaignBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'run_type' => ['sometimes', 'string', Rule::in([DailyCampaign::RUN_TYPE_TEST])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:25'],
            'test_emails' => ['nullable', 'array', 'max:25'],
            'test_emails.*' => ['required', 'string', 'email:rfc', 'max:255'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
