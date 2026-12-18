<?php

namespace App\Http\Requests\v1\Applicant;

use App\Enums\CivilStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreApplicantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('applicant.create');
    }

    public function rules(): array
    {
        return [
            // ── Photo (2x2 Picture for AIS) ──────────────────────────────
            'id_photo'                   => ['required', 'image', 'mimes:jpeg,png,jpg', 'max:3072'],

            // ── AIS Header & Trade Test ──────────────────────────────────
            'applied_position'           => ['required', 'string', 'max:100'],
            'trade_test_try'             => ['required', 'string', 'max:20'], // e.g., '1st', '2nd'
            'trade_test_date'            => ['required', 'date'],

            // ── Personal Information ─────────────────────────────────────
            'first_name'                 => ['required', 'string', 'max:100'],
            'middle_name'                => ['nullable', 'string', 'max:100'],
            'last_name'                  => ['required', 'string', 'max:100'],
            'suffix'                     => ['nullable', 'string', 'max:20'],
            'email'                      => ['required', 'email', 'unique:applicants,email'],
            'mobile'                     => ['required', 'string', 'max:30'],
            'phone'                      => ['nullable', 'string', 'max:30'],
            'facebook_url'               => ['nullable', 'url', 'max:255'],
            'date_of_birth'              => ['required', 'date', 'before:today'],
            'birthplace'                 => ['required', 'string', 'max:150'],
            'gender'                     => ['required', Rule::in(['male', 'female'])],
            'civil_status'               => ['required', Rule::enum(CivilStatus::class)],
            'religion'                   => ['required', 'string', 'max:100'],
            'number_of_children'         => ['required', 'integer', 'min:0', 'max:20'],
            'nationality'                => ['required', 'string', 'max:60'],
            'english_proficiency_pct'    => ['required', 'integer', 'min:0', 'max:100'],

            // ── Physical ─────────────────────────────────────────────────
            'height_cm'                  => ['required', 'numeric', 'min:50',  'max:250'],
            'weight_kg'                  => ['required', 'numeric', 'min:20',  'max:300'],
            'dominant_hand'              => ['required', Rule::in(['left', 'right', 'both'])],
            'blood_type'                 => ['required', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],

            // ── Lifestyle (Crucial for AIS) ──────────────────────────────
            'is_smoking'                 => ['required', 'boolean'],
            'smoking_frequency'          => ['nullable', 'string', 'max:100', 'required_if:is_smoking,true'],
            'is_drinking_alcohol'        => ['required', 'boolean'],
            'drinking_frequency'         => ['nullable', 'string', 'max:100', 'required_if:is_drinking_alcohol,true'],

            // ── Address ──────────────────────────────────────────────────
            'current_address'            => ['required', 'string', 'max:500'],
            'permanent_address'          => ['nullable', 'string', 'max:500'],
            'city'                       => ['required', 'string', 'max:100'],
            'province'                   => ['required', 'string', 'max:100'],
            'postal_code'                => ['required', 'string', 'max:20'],

            // ── Family Background (AIS Section) ──────────────────────────
            'father_name'                => ['required', 'string', 'max:150'],
            'father_occupation'          => ['required', 'string', 'max:100'],
            'father_contact'             => ['nullable', 'string', 'max:30'],
            'mother_name'                => ['required', 'string', 'max:150'],
            'mother_occupation'          => ['required', 'string', 'max:100'],
            'mother_contact'             => ['nullable', 'string', 'max:30'],

            // Spouse fields conditionally required if married
            'spouse_name'                => [
                Rule::requiredIf(fn() => strtolower((string)$this->input('civil_status')) === 'married'),
                'nullable',
                'string',
                'max:150'
            ],
            'spouse_occupation'          => [
                Rule::requiredIf(fn() => strtolower((string)$this->input('civil_status')) === 'married'),
                'nullable',
                'string',
                'max:100'
            ],
            'spouse_contact'             => ['nullable', 'string', 'max:30'],
            'spouse_salary'              => ['nullable', 'numeric', 'min:0'],
            'spouse_salary_unit'         => [
                'nullable',
                'required_with:spouse_salary',
                Rule::in(['per_day', 'per_month', 'per_year']),
            ],
            'living_arrangement'         => ['nullable', 'string', 'max:1000'],
            'siblings_description'       => ['nullable', 'string', 'max:1000'],

            // ── Educational Attainment ───────────────────────────────────
            'educations'                    => ['required', 'array', 'min:1'],
            'educations.*.education_level'  => ['required', 'string'], // Vocational, High School, Senior High School, College
            'educations.*.education_status' => ['required', 'string'], // Graduate, Undergraduate
            'educations.*.school_name'      => ['required', 'string', 'max:200'],
            'educations.*.course'           => ['nullable', 'string', 'max:150'],
            'educations.*.year_started'     => ['nullable', 'integer', 'min:1950', 'max:2099'],
            'educations.*.year_ended'       => ['nullable', 'integer', 'min:1950', 'max:2099'],
            'educations.*.remarks'          => ['nullable', 'string', 'max:255'],

            // ── Work Experience / Present Job ────────────────────────────
            'current_salary'             => ['nullable', 'numeric', 'min:0'],
            'current_salary_currency'    => ['nullable', 'string', 'size:3'],
            'employments'                => ['nullable', 'array'],
            'employments.*.company_name' => ['required_with:employments', 'string', 'max:200'],
            'employments.*.position'     => ['required_with:employments', 'string', 'max:150'],
            'employments.*.date_started' => ['required_with:employments', 'date'],
            'employments.*.date_ended'   => ['nullable', 'date'],
            'employments.*.is_current'   => ['nullable', 'boolean'],
            'employments.*.salary'       => ['nullable', 'numeric', 'min:0'],

            // ── Overseas / Japan Experience ──────────────────────────────
            'previous_japan_experience'  => ['required', 'boolean'],
            'years_japan_experience'     => [
                'nullable',
                'integer',
                'min:0',
                'max:50',
                Rule::requiredIf(fn() => (bool) $this->input('previous_japan_experience')),
            ],

            // ── Japan Contacts ────────────────────────────────────────────
            'japan_contacts'                    => ['nullable', 'array'],
            'japan_contacts.*.affiliation_type' => ['required_with:japan_contacts', Rule::in(['marucon', 'non_marucon'])],
            'japan_contacts.*.name'             => ['required_with:japan_contacts', 'string', 'max:150'],
            'japan_contacts.*.batch_no'         => ['nullable', 'string', 'max:50'],
            'japan_contacts.*.company_name'     => ['nullable', 'string', 'max:150'],
            'japan_contacts.*.relation'         => ['nullable', 'string', 'max:100'],
            'japan_contacts.*.contact_number'   => ['nullable', 'string', 'max:30'],

            // ── Staff ─────────────────────────────────────────────────────
            'assigned_staff_id'          => ['required', 'integer', 'exists:users,id'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->coerceBooleans([
            'is_smoking',
            'is_drinking_alcohol',
            'previous_japan_experience',
            'has_titp_certificate',
            'ssw_eligible',
        ]);
    }

    private function coerceBooleans(array $fields): void
    {
        $patch = [];
        foreach ($fields as $field) {
            if ($this->has($field) && $this->input($field) !== null && $this->input($field) !== '') {
                $patch[$field] = filter_var($this->input($field), FILTER_VALIDATE_BOOLEAN);
            }
        }
        $this->merge($patch);
    }
}
