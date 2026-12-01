<?php

namespace App\Http\Requests\v1\ApplicantEducation;

use Illuminate\Foundation\Http\FormRequest;
use App\Enums\EducationLevel;
use App\Enums\EducationStatus;

class UpdateApplicantEducationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can(
            'update',
            $this->route('applicant_education')
        );
    }

   public function rules(): array
{
    return [
        'education_level'  => ['sometimes', 'required', 'in:' . implode(',', EducationLevel::values())],
        'education_status' => ['sometimes', 'nullable', 'in:' . implode(',', EducationStatus::values())],
        'school_name'      => ['sometimes', 'required', 'string', 'max:255'],
        'course'           => ['sometimes', 'nullable', 'string', 'max:255'],
        'year_started'     => ['sometimes', 'nullable', 'integer', 'min:1900'],
        'year_ended'       => ['sometimes', 'nullable', 'integer', 'gte:year_started'],
        'honors'           => ['sometimes', 'nullable', 'string', 'max:255'],
        'remarks'          => ['sometimes', 'nullable', 'string', 'max:255'], // 👈
    ];
    }

    public function messages(): array
    {
        return [
            'year_ended.gte' => 'Year ended must be greater than or equal to year started.',
        ];
    }
}