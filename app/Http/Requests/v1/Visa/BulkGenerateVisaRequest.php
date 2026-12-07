<?php

namespace App\Http\Requests\v1\Visa;

use Illuminate\Foundation\Http\FormRequest;

class BulkGenerateVisaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'applicant_ids'   => ['required_without:internship_ids', 'array', 'min:1'],
            'applicant_ids.*' => ['integer', 'distinct', 'exists:applicants,id'],

            'internship_ids'   => ['required_without:applicant_ids', 'array', 'min:1'],
            'internship_ids.*' => ['integer', 'distinct', 'exists:applicant_internships,id'],
        ];
    }
}
