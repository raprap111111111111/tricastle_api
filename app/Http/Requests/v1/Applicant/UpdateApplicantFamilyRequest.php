<?php

namespace App\Http\Requests\v1\Applicant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateApplicantFamilyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('applicant.update');
    }

    public function rules(): array
    {
        return [
            'father_name'          => ['nullable', 'string', 'max:150'],
            'father_occupation'    => ['nullable', 'string', 'max:100'],
            'father_contact'       => ['nullable', 'string', 'max:30'],
            'mother_name'          => ['nullable', 'string', 'max:150'],
            'mother_occupation'    => ['nullable', 'string', 'max:100'],
            'mother_contact'       => ['nullable', 'string', 'max:30'],
            'spouse_name'          => ['nullable', 'string', 'max:150'],
            'spouse_occupation'    => ['nullable', 'string', 'max:100'],
            'spouse_contact'       => ['nullable', 'string', 'max:30'],
            'spouse_salary'        => ['nullable', 'numeric', 'min:0'],
            'spouse_salary_unit'   => ['nullable', 'required_with:spouse_salary', Rule::in(['per_day', 'per_month', 'per_year'])],
            'living_arrangement'   => ['nullable', 'string', 'max:1000'],
            'siblings_description' => ['nullable', 'string', 'max:1000'],
        ];
    }
}