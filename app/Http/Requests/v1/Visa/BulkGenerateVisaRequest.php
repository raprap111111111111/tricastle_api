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
            'applicant_ids'   => [
                'required_without:internship_ids',
                'array',
                'min:1',
                'max:100',
            ],
            'applicant_ids.*' => [
                'integer',
                'distinct',
                'exists:applicants,id',
            ],

            'internship_ids'   => [
                'required_without:applicant_ids',
                'array',
                'min:1',
                'max:100',
            ],
            'internship_ids.*' => [
                'integer',
                'distinct',
                'exists:applicant_internships,id',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'applicant_ids.required_without'  => 'Please select at least one applicant to generate visa forms.',
            'internship_ids.required_without' => 'Please select at least one internship record.',
            'applicant_ids.max'               => 'You can generate a maximum of 100 visa applications per batch.',
            'internship_ids.max'              => 'You can generate a maximum of 100 visa applications per batch.',
            'applicant_ids.*.exists'          => 'One or more selected applicants do not exist.',
            'internship_ids.*.exists'         => 'One or more selected internships do not exist.',
        ];
    }
}