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
            // ── Personal ──────────────────────────────────────────────────
            'first_name'              => ['required', 'string', 'max:100'],
            'middle_name'             => ['nullable', 'string', 'max:100'],
            'last_name'               => ['required', 'string', 'max:100'],
            'suffix'                  => ['nullable', 'string', 'max:20'],
            'email'                   => ['required', 'email', 'unique:applicants,email'],
            'phone'                   => ['nullable', 'string', 'max:30'],
            'mobile'                  => ['nullable', 'string', 'max:30'],
            'facebook_url'            => ['nullable', 'url', 'max:255'],
            'date_of_birth'           => ['nullable', 'date', 'before:today'],
            'birthplace'              => ['nullable', 'string', 'max:150'],
            'gender'                  => ['nullable', Rule::in(['male', 'female'])],
            'civil_status'            => ['nullable', Rule::enum(CivilStatus::class)],
            'religion'                => ['nullable', 'string', 'max:100'],
            'number_of_children'      => ['nullable', 'integer', 'min:0', 'max:20'],
            'nationality'             => ['nullable', 'string', 'max:60'],
            'english_proficiency_pct' => ['nullable', 'integer', 'min:0', 'max:100'],

            // ── AIS / Trade Test ──────────────────────────────────────────
            'applied_position'        => ['nullable', 'string', 'max:100'],
            'trade_test_try'          => ['nullable', 'string', 'max:20'],
            'trade_test_date'         => ['nullable', 'date'],

            // ── Physical ──────────────────────────────────────────────────
            'height_cm'               => ['nullable', 'numeric', 'min:50',  'max:250'],
            'weight_kg'               => ['nullable', 'numeric', 'min:20',  'max:300'],
            'dominant_hand'           => ['nullable', Rule::in(['left', 'right', 'both'])],
            'blood_type'              => ['nullable', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],

            // ── Lifestyle (Crucial for AIS) ──────────────────────────────
            'is_smoking'              => ['nullable', 'boolean'],
            'smoking_frequency'       => ['nullable', 'string', 'max:100', 'required_if:is_smoking,true'],
            'is_drinking_alcohol'     => ['nullable', 'boolean'],
            'drinking_frequency'      => ['nullable', 'string', 'max:100', 'required_if:is_drinking_alcohol,true'],

            // ── Address ───────────────────────────────────────────────────
            'current_address'         => ['nullable', 'string', 'max:500'],
            'permanent_address'       => ['nullable', 'string', 'max:500'],
            'city'                    => ['nullable', 'string', 'max:100'],
            'province'                => ['nullable', 'string', 'max:100'],
            'postal_code'             => ['nullable', 'string', 'max:20'],

            // ── Passport / IDs ────────────────────────────────────────────
            'passport_number'            => ['nullable', 'string', 'max:50'],
            'passport_expiry'            => ['nullable', 'date'],
            'passport_issue_date'        => ['nullable', 'date'],
            'passport_issuing_office_id' => ['nullable', 'integer', 'exists:passport_issuing_offices,id'],
            'sss_number'                 => ['nullable', 'string', 'max:50'],
            'tin_number'                 => ['nullable', 'string', 'max:50'],
            'philhealth_number'          => ['nullable', 'string', 'max:50'],
            'pagibig_number'             => ['nullable', 'string', 'max:50'],

            // ── Skill / Trade ─────────────────────────────────────────────
            'skill_category'             => ['nullable', Rule::in(['skilled', 'semi_skilled', 'unskilled'])],
            'trade_or_occupation'        => ['nullable', 'string', 'max:100'],

            // ── Language ──────────────────────────────────────────────────
            'understands_basic_english'  => ['nullable', 'boolean'],
            'jlpt_level'                 => ['nullable', Rule::in(['N5', 'N4', 'N3', 'N2', 'N1'])],

            // ── Japan Deployment ──────────────────────────────────────────
            'willing_to_be_deployed'     => ['nullable', 'boolean'],
            'japan_deployment_ready'     => ['nullable', 'boolean'],
            'preferred_work_location'    => ['nullable', 'string', 'max:100'],

            // ── Japan Experience ──────────────────────────────────────────
            'previous_japan_experience'  => ['nullable', 'boolean'],
            'years_japan_experience'     => [
                'nullable',
                'integer',
                'min:0',
                'max:50',
                Rule::requiredIf(fn () => (bool) $this->input('previous_japan_experience')),
            ],

            // ── Certifications ────────────────────────────────────────────
            'has_titp_certificate'       => ['nullable', 'boolean'],
            'titp_occupation'            => [
                'nullable',
                'string',
                'max:100',
                Rule::requiredIf(fn () => (bool) $this->input('has_titp_certificate')),
            ],
            'ssw_eligible'               => ['nullable', 'boolean'],

            // ── Salary ────────────────────────────────────────────────────
            'expected_salary'            => ['nullable', 'numeric', 'min:0'],
            'expected_salary_currency'   => ['nullable', 'string', 'size:3'],
            'current_salary'             => ['nullable', 'numeric', 'min:0'],
            'current_salary_currency'    => ['nullable', 'string', 'size:3'],

            // ── Family (Including AIS Background) ─────────────────────────
            'father_name'                => ['nullable', 'string', 'max:150'],
            'father_occupation'          => ['nullable', 'string', 'max:100'],
            'father_contact'             => ['nullable', 'string', 'max:30'],
            'mother_name'                => ['nullable', 'string', 'max:150'],
            'mother_occupation'          => ['nullable', 'string', 'max:100'],
            'mother_contact'             => ['nullable', 'string', 'max:30'],
            'spouse_name'                => ['nullable', 'string', 'max:150'],
            'spouse_occupation'          => ['nullable', 'string', 'max:100'],
            'spouse_contact'             => ['nullable', 'string', 'max:30'],
            'spouse_salary'              => ['nullable', 'numeric', 'min:0'],
            'spouse_salary_unit'         => [
                'nullable',
                'required_with:spouse_salary',
                Rule::in(['per_day', 'per_month', 'per_year']),
            ],
            'living_arrangement'         => ['nullable', 'string', 'max:1000'],
            'siblings_description'       => ['nullable', 'string', 'max:1000'],

            // ── Japan Contacts ────────────────────────────────────────────
            'japan_contacts'                     => ['nullable', 'array'],
            'japan_contacts.*.affiliation_type'  => ['required_with:japan_contacts', Rule::in(['marucon', 'non_marucon'])],
            'japan_contacts.*.name'              => ['required_with:japan_contacts', 'string', 'max:150'],
            'japan_contacts.*.batch_no'          => ['nullable', 'string', 'max:50'],
            'japan_contacts.*.company_name'      => ['nullable', 'string', 'max:150'],
            'japan_contacts.*.relation'          => ['nullable', 'string', 'max:100'],
            'japan_contacts.*.contact_number'    => ['nullable', 'string', 'max:30'],

            // ── Emergency Contact ─────────────────────────────────────────
            'emergency_contact_name'         => ['nullable', 'string', 'max:150'],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:60'],
            'emergency_contact_phone'        => ['nullable', 'string', 'max:30'],
            'emergency_contact_address'      => ['nullable', 'string', 'max:500'],

            // ── Staff ─────────────────────────────────────────────────────
            'assigned_staff_id'              => ['nullable', 'integer', 'exists:users,id'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->coerceBooleans([
            'understands_basic_english',
            'willing_to_be_deployed',
            'japan_deployment_ready',
            'previous_japan_experience',
            'has_titp_certificate',
            'ssw_eligible',
            'is_smoking',
            'is_drinking_alcohol',
        ]);
    }

    private function coerceBooleans(array $fields): void
    {
        $patch = [];
        foreach ($fields as $field) {
            // Only coerce if the key exists AND is not null
            if ($this->has($field) && $this->input($field) !== null && $this->input($field) !== '') {
                $patch[$field] = filter_var($this->input($field), FILTER_VALIDATE_BOOLEAN);
            }
        }
        $this->merge($patch);
    }
}