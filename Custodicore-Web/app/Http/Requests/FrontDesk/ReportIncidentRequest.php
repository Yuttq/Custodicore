<?php

namespace App\Http\Requests\FrontDesk;

use App\Models\VisitorFlag;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Deny Entry / Report Violation (or Report Incident for a visitor inside),
 * sent from the gate page. Role and visit checks are in VisitorFlagService.
 */
class ReportIncidentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route is Front Desk only
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'description' => is_string($this->description) ? trim($this->description) : $this->description,
            'action_taken' => is_string($this->action_taken) ? trim($this->action_taken) : $this->action_taken,
        ]);
    }

    public function rules(): array
    {
        return [
            'flag_type' => ['required', Rule::in(VisitorFlag::REPORT_TYPES)],
            'description' => ['required', 'string', 'min:10', 'max:1000'],
            // A prohibited item: say what it was and what was done with it. (A hold
            // is never automatic: a Records Officer or the Warden decides on one.)
            'action_taken' => ['nullable', 'string', 'max:255', 'required_if:flag_type,prohibited_item_attempt'],
            'deny_entry' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'flag_type.required' => 'Choose a violation category.',
            'flag_type.in' => 'Choose a violation category from the list.',
            'description.required' => 'Describe what happened.',
            'description.min' => 'Describe what happened in at least 10 characters.',
            'action_taken.required_if' => 'For a prohibited item, say what the item was and what was done with it.',
        ];
    }
}
