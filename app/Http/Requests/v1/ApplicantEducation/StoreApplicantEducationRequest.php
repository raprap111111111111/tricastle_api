<?php

namespace App\Http\Requests\v1\ApplicantEducation;

use App\Enums\EducationLevel;
use App\Enums\EducationStatus;
use App\Models\ApplicantEducation;
use Illuminate\Foundation\Http\FormRequest;

class StoreApplicantEducationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', ApplicantEducation::class);
    }

    /**
     * Automatically default remarks from education_status if remarks is empty
     */
    protected function prepareForValidation(): void
    {
        if (!$this->filled('remarks') && $this->filled('education_status')) {
            $this->merge([
                'remarks' => strtoupper((string) $this->input('education_status')),
            ]);
        }
    }

    public function rules(): array
    {
        $maxYear = (int) date('Y') + 10;
        $minYear = 1900;

        return [
            'applicant_id'     => ['required', 'integer', 'exists:applicants,id'],

            // Strict against EducationLevel enum
            'education_level'  => ['required', 'in:' . implode(',', EducationLevel::values())],

            // Strict against EducationStatus enum
            'education_status' => ['nullable', 'in:' . implode(',', EducationStatus::values())],

            'school_name'      => ['required', 'string', 'max:255'],
            'course'           => ['nullable', 'string', 'max:255'],

            'year_started'     => ['nullable', 'integer', "min:{$minYear}", "max:{$maxYear}"],
            'year_ended'       => [
                'nullable', 'integer', "min:{$minYear}", "max:{$maxYear}",
                'gte:year_started',
            ],

            'honors'           => ['nullable', 'string', 'max:255'],

            // 👈 Accepts enum values (GRADUATED, UNDERGRADUATE) OR any custom text!
            'remarks'          => ['nullable', 'string', 'max:255'],
        ];
    }
}