<?php

namespace App\Http\Requests\v1\Portal;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PublicRegisterApplicantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // 1. Alias id_photo_file to id_photo if necessary
        if (!$this->hasFile('id_photo') && $this->hasFile('id_photo_file')) {
            $this->files->set('id_photo', $this->file('id_photo_file'));
        }

        // 2. Decode JSON string arrays from multipart/form-data
        $decodeIfJson = function ($field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $decoded = json_decode($this->input($field), true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $this->merge([$field => $decoded]);
                }
            }
        };

        $decodeIfJson('japan_contacts');
        $decodeIfJson('educations');
        $decodeIfJson('employments');
        $decodeIfJson('tattoos');
        $decodeIfJson('lifestyle');

        // 3. Dominant Hand Mapping
        $dominantHand = $this->input('dominant_hand') ?? $this->input('handedness');
        if ($dominantHand) {
            $dominantHand = strtolower(trim($dominantHand));
            if ($dominantHand === 'ambidextrous') {
                $dominantHand = 'both';
            }
        }

        // 4. Address Aliases
        $currentAddress = $this->input('current_address') ?? $this->input('present_address_street');
        $city           = $this->input('city') ?? $this->input('present_address_city');
        $province       = $this->input('province') ?? $this->input('present_address_province');
        $postalCode     = $this->input('postal_code') ?? $this->input('present_address_postal_code');

        // 5. Family & Living Arrangement Aliases
        $livingArrangement = $this->input('living_arrangement') ?? $this->input('living_situation');
        $fatherName        = $this->input('father_name') ?? $this->input('father_full_name');
        $motherName        = $this->input('mother_name') ?? $this->input('mother_full_name');
        $spouseName        = $this->input('spouse_name') ?? $this->input('spouse_full_name');
        $emerName          = $this->input('emergency_contact_name');
        $emerRel           = $this->input('emergency_contact_relationship') ?? $this->input('emergency_contact_relation');
        $emerPhone         = $this->input('emergency_contact_phone');
        $emerAddress       = $this->input('emergency_contact_address');

        // 6. Lifestyle Extraction (supports root or nested lifestyle object)
        $isSmoking = $this->input('is_smoking') ?? $this->input('lifestyle.is_smoking', false);
        $smokingFreq = $this->input('smoking_frequency') ?? $this->input('lifestyle.smoking_frequency');
        $isDrinking = $this->input('is_drinking_alcohol') ?? $this->input('lifestyle.is_drinking_alcohol', false);
        $drinkingFreq = $this->input('drinking_frequency') ?? $this->input('lifestyle.drinking_frequency');

        // 7. Merge Normalized Fields
        $this->merge([
            // Core & Personal
            'first_name'                     => $this->filled('first_name') ? trim($this->input('first_name')) : null,
            'middle_name'                    => $this->filled('middle_name') ? trim($this->input('middle_name')) : null,
            'last_name'                      => $this->filled('last_name') ? trim($this->input('last_name')) : null,
            'suffix'                         => $this->filled('suffix') ? trim($this->input('suffix')) : null,
            'email'                          => $this->filled('email') ? strtolower(trim($this->input('email'))) : null,
            'birthplace'                     => $this->filled('birthplace') ? trim($this->input('birthplace')) : 'Philippines',
            'religion'                       => $this->filled('religion') ? trim($this->input('religion')) : null,
            'nationality'                    => $this->filled('nationality') ? trim($this->input('nationality')) : 'Filipino',
            'gender'                         => $this->filled('gender') ? strtolower(trim($this->input('gender'))) : null,
            'civil_status'                   => $this->filled('civil_status') ? strtolower(trim($this->input('civil_status'))) : null,
            'number_of_children'             => $this->filled('number_of_children') ? (int) $this->input('number_of_children') : 0,
            'english_proficiency_pct'        => $this->filled('english_proficiency_pct') ? (int) $this->input('english_proficiency_pct') : 0,
            'phone'                          => $this->filled('phone') ? trim($this->input('phone')) : null,
            'mobile'                         => $this->filled('mobile') ? trim($this->input('mobile')) : null,
            'facebook_url'                   => $this->filled('facebook_url') ? trim($this->input('facebook_url')) : null,

            // Physical
            'height_cm'                      => $this->filled('height_cm') ? (float) $this->input('height_cm') : null,
            'weight_kg'                      => $this->filled('weight_kg') ? (float) $this->input('weight_kg') : null,
            'dominant_hand'                  => $dominantHand,
            'blood_type'                     => $this->filled('blood_type') ? strtoupper(trim($this->input('blood_type'))) : null,

            // Lifestyle
            'is_smoking'                     => filter_var($isSmoking, FILTER_VALIDATE_BOOLEAN),
            'smoking_frequency'              => $smokingFreq ? trim($smokingFreq) : null,
            'is_drinking_alcohol'            => filter_var($isDrinking, FILTER_VALIDATE_BOOLEAN),
            'drinking_frequency'             => $drinkingFreq ? trim($drinkingFreq) : null,

            // Address
            'current_address'                => $currentAddress ? trim($currentAddress) : null,
            'permanent_address'              => $this->filled('permanent_address') ? trim($this->input('permanent_address')) : null,
            'city'                           => $city ? trim($city) : null,
            'province'                       => $province ? trim($province) : null,
            'postal_code'                    => $postalCode ? trim($postalCode) : null,

            // Passport & IDs
            'passport_number'                => $this->filled('passport_number') ? strtoupper(trim($this->input('passport_number'))) : null,
            'passport_issue_date'            => $this->filled('passport_issue_date') ? $this->input('passport_issue_date') : null,
            'passport_expiry'                => $this->filled('passport_expiry') ? $this->input('passport_expiry') : null,
            'sss_number'                     => $this->filled('sss_number') ? trim($this->input('sss_number')) : null,
            'tin_number'                     => $this->filled('tin_number') ? trim($this->input('tin_number')) : null,
            'philhealth_number'              => $this->filled('philhealth_number') ? trim($this->input('philhealth_number')) : null,
            'pagibig_number'                 => $this->filled('pagibig_number') ? trim($this->input('pagibig_number')) : null,

            // Position & Header
            'applied_position'               => $this->filled('applied_position') ? trim($this->input('applied_position')) : 'Trainee',
            'trade_test_try'                 => $this->filled('trade_test_try') ? trim($this->input('trade_test_try')) : '1st',
            'trade_test_date'                => $this->filled('trade_test_date') ? $this->input('trade_test_date') : null,
            'skill_category'                 => $this->filled('skill_category') ? trim($this->input('skill_category')) : null,
            'trade_or_occupation'            => $this->filled('trade_or_occupation') ? trim($this->input('trade_or_occupation')) : null,
            'understands_basic_english'      => filter_var($this->input('understands_basic_english', true), FILTER_VALIDATE_BOOLEAN),
            'jlpt_level'                     => $this->filled('jlpt_level') ? strtoupper(trim($this->input('jlpt_level'))) : null,
            'willing_to_be_deployed'         => filter_var($this->input('willing_to_be_deployed', true), FILTER_VALIDATE_BOOLEAN),
            'japan_deployment_ready'         => filter_var($this->input('japan_deployment_ready', false), FILTER_VALIDATE_BOOLEAN),
            'preferred_work_location'        => $this->filled('preferred_work_location') ? trim($this->input('preferred_work_location')) : null,
            'previous_japan_experience'      => filter_var($this->input('previous_japan_experience', false), FILTER_VALIDATE_BOOLEAN),
            'years_japan_experience'         => $this->filled('years_japan_experience') ? (int) $this->input('years_japan_experience') : 0,
            'has_titp_certificate'           => filter_var($this->input('has_titp_certificate', false), FILTER_VALIDATE_BOOLEAN),
            'titp_occupation'                => $this->filled('titp_occupation') ? trim($this->input('titp_occupation')) : null,
            'ssw_eligible'                   => filter_var($this->input('ssw_eligible', false), FILTER_VALIDATE_BOOLEAN),
            'expected_salary'                => $this->filled('expected_salary') ? (float) $this->input('expected_salary') : null,
            'expected_salary_currency'       => $this->filled('expected_salary_currency') ? strtoupper(trim($this->input('expected_salary_currency'))) : 'JPY',

            // Family
            'living_arrangement'             => $livingArrangement ? trim($livingArrangement) : null,
            'siblings_description'           => $this->filled('siblings_description') ? trim($this->input('siblings_description')) : null,
            'father_name'                    => $fatherName ? trim($fatherName) : null,
            'father_occupation'              => $this->filled('father_occupation') ? trim($this->input('father_occupation')) : null,
            'father_contact'                 => $this->filled('father_contact') ? trim($this->input('father_contact')) : null,
            'mother_name'                    => $motherName ? trim($motherName) : null,
            'mother_occupation'              => $this->filled('mother_occupation') ? trim($this->input('mother_occupation')) : null,
            'mother_contact'                 => $this->filled('mother_contact') ? trim($this->input('mother_contact')) : null,
            'spouse_name'                    => $spouseName ? trim($spouseName) : null,
            'spouse_occupation'              => $this->filled('spouse_occupation') ? trim($this->input('spouse_occupation')) : null,
            'spouse_contact'                 => $this->filled('spouse_contact') ? trim($this->input('spouse_contact')) : null,
            'spouse_salary'                  => $this->filled('spouse_salary') ? (float) $this->input('spouse_salary') : null,
            'spouse_salary_unit'             => $this->filled('spouse_salary_unit') ? trim($this->input('spouse_salary_unit')) : null,

            // Emergency Contact
            'emergency_contact_name'         => $emerName ? trim($emerName) : null,
            'emergency_contact_relationship' => $emerRel ? trim($emerRel) : null,
            'emergency_contact_phone'        => $emerPhone ? trim($emerPhone) : null,
            'emergency_contact_address'      => $emerAddress ? trim($emerAddress) : null,
        ]);

        // 8. Normalize Educations
        if ($this->has('educations') && is_array($this->input('educations'))) {
            $educations = array_map(function ($edu) {
                if (is_array($edu)) {
                    $status = strtolower(trim($edu['education_status'] ?? 'graduate'));
                    if ($status === 'graduated') {
                        $status = 'graduate';
                    }
                    $edu['education_status'] = $status;
                    $edu['education_level']  = strtolower(trim($edu['education_level'] ?? 'high_school'));
                    $edu['school_name']      = trim($edu['school_name'] ?? '');
                    $edu['course']           = $edu['course'] ?? ($edu['degree_or_field'] ?? ($edu['field_of_study'] ?? null));
                }
                return $edu;
            }, $this->input('educations'));

            $this->merge(['educations' => $educations]);
        }

        // 9. Normalize Tattoos
        if ($this->has('tattoos') && is_array($this->input('tattoos'))) {
            $tattoos = array_map(function ($tat) {
                if (is_array($tat)) {
                    $tat['location']    = trim($tat['location'] ?? ($tat['tattoo_location'] ?? ''));
                    $tat['description'] = $tat['description'] ?? ($tat['tattoo_description'] ?? null);
                    $tat['is_visible']  = filter_var($tat['is_visible'] ?? ($tat['is_visible_unclothed'] ?? false), FILTER_VALIDATE_BOOLEAN);
                }
                return $tat;
            }, $this->input('tattoos'));

            $this->merge(['tattoos' => $tattoos]);
        }
    }

    public function rules(): array
    {
        return [
            // Documents
            'id_photo'                   => ['required', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
            'biodata_file'               => ['nullable', 'file', 'mimes:pdf,doc,docx,jpeg,jpg,png', 'max:10240'],

            // Core Identity
            'first_name'                 => ['required', 'string', 'max:100'],
            'middle_name'                => ['nullable', 'string', 'max:100'],
            'last_name'                  => ['required', 'string', 'max:100'],
            'suffix'                     => ['nullable', 'string', 'max:20'],
            'date_of_birth'              => ['required', 'date', 'before:today'],
            'email'                      => ['required', 'email', 'max:255', 'unique:applicants,email'],
            'password'                   => ['nullable', 'string', 'min:8', 'confirmed'],

            // Personal Info
            'gender'                     => ['required', 'string', 'in:male,female'],
            'civil_status'               => ['required', 'string', 'max:50'],
            'religion'                   => ['nullable', 'string', 'max:100'],
            'birthplace'                 => ['nullable', 'string', 'max:150'],
            'nationality'                => ['required', 'string', 'max:100'],
            'number_of_children'         => ['nullable', 'integer', 'min:0', 'max:20'],
            'english_proficiency_pct'    => ['nullable', 'integer', 'min:0', 'max:100'],
            'mobile'                     => ['required', 'string', 'max:30'],
            'phone'                      => ['nullable', 'string', 'max:30'],
            'facebook_url'               => ['nullable', 'string', 'max:255'],

            // Physical
            'height_cm'                  => ['required', 'numeric', 'min:50', 'max:250'],
            'weight_kg'                  => ['required', 'numeric', 'min:20', 'max:250'],
            'dominant_hand'              => ['nullable', 'string', 'in:left,right,both'],
            'blood_type'                 => ['required', 'string', 'in:A+,A-,B+,B-,AB+,AB-,O+,O-'],

            // Lifestyle
            'is_smoking'                 => ['nullable', 'boolean'],
            'smoking_frequency'          => ['nullable', 'string', 'max:100'],
            'is_drinking_alcohol'        => ['nullable', 'boolean'],
            'drinking_frequency'         => ['nullable', 'string', 'max:100'],
            'lifestyle'                  => ['nullable', 'array'],

            // Address
            'current_address'            => ['required', 'string', 'max:255'],
            'permanent_address'          => ['nullable', 'string', 'max:255'],
            'city'                       => ['required', 'string', 'max:100'],
            'province'                   => ['required', 'string', 'max:100'],
            'postal_code'                => ['required', 'string', 'max:20'],

            // Passport & IDs
            'passport_number'            => ['nullable', 'string', 'max:50'],
            'passport_issue_date'        => ['nullable', 'date'],
            'passport_expiry'            => ['nullable', 'date'],
            'sss_number'                 => ['nullable', 'string', 'max:50'],
            'tin_number'                 => ['nullable', 'string', 'max:50'],
            'philhealth_number'          => ['nullable', 'string', 'max:50'],
            'pagibig_number'             => ['nullable', 'string', 'max:50'],

            // AIS Header & Trade Details
            'applied_position'           => ['nullable', 'string', 'max:150'],
            'trade_test_try'             => ['nullable', 'string', 'max:50'],
            'trade_test_date'            => ['nullable', 'date'],
            'skill_category'             => ['nullable', 'string', 'in:skilled,semi_skilled,unskilled'],
            'trade_or_occupation'        => ['nullable', 'string', 'max:150'],
            'jlpt_level'                 => ['nullable', 'string', 'in:N1,N2,N3,N4,N5'],
            'understands_basic_english'  => ['nullable', 'boolean'],
            'willing_to_be_deployed'     => ['nullable', 'boolean'],
            'japan_deployment_ready'     => ['nullable', 'boolean'],
            'preferred_work_location'    => ['nullable', 'string', 'max:150'],
            'previous_japan_experience'  => ['nullable', 'boolean'],
            'years_japan_experience'     => ['nullable', 'integer', 'min:0'],
            'has_titp_certificate'       => ['nullable', 'boolean'],
            'titp_occupation'            => ['nullable', 'string', 'max:150'],
            'ssw_eligible'               => ['nullable', 'boolean'],
            'expected_salary'            => ['nullable', 'numeric', 'min:0'],
            'expected_salary_currency'   => ['nullable', 'string', 'max:10'],

            // Family Background
            'living_arrangement'         => ['nullable', 'string', 'max:255'],
            'siblings_description'       => ['nullable', 'string', 'max:100'],
            'father_name'                => ['required', 'string', 'max:150'],
            'father_occupation'          => ['nullable', 'string', 'max:100'],
            'father_contact'             => ['nullable', 'string', 'max:30'],
            'mother_name'                => ['required', 'string', 'max:150'],
            'mother_occupation'          => ['nullable', 'string', 'max:100'],
            'mother_contact'             => ['nullable', 'string', 'max:30'],

            // Spouse
            'spouse_name'                => [
                Rule::requiredIf(fn() => strtolower((string)$this->input('civil_status')) === 'married'),
                'nullable',
                'string',
                'max:150',
            ],
            'spouse_occupation'          => [
                Rule::requiredIf(fn() => strtolower((string)$this->input('civil_status')) === 'married'),
                'nullable',
                'string',
                'max:100',
            ],
            'spouse_contact'             => ['nullable', 'string', 'max:30'],
            'spouse_salary'              => ['nullable', 'numeric', 'min:0'],
            'spouse_salary_unit'         => ['nullable', Rule::in(['per_day', 'per_month', 'per_year'])],

            // Emergency Contact
            'emergency_contact_name'         => ['required', 'string', 'max:150'],
            'emergency_contact_relationship' => ['required', 'string', 'max:50'],
            'emergency_contact_phone'        => ['required', 'string', 'max:30'],
            'emergency_contact_address'      => ['nullable', 'string', 'max:255'],

            // Educations
            'educations'                     => ['nullable', 'array'],
            'educations.*.education_level'   => ['nullable', 'string'],
            'educations.*.education_status'  => ['nullable', 'string'],
            'educations.*.school_name'       => ['required_with:educations', 'string', 'max:200'],
            'educations.*.course'            => ['nullable', 'string', 'max:150'],
            'educations.*.year_started'      => ['nullable', 'integer', 'min:1950', 'max:2099'],
            'educations.*.year_ended'        => ['nullable', 'integer', 'min:1950', 'max:2099'],

            // Employments
            'employments'                    => ['nullable', 'array'],
            'employments.*.company_name'     => ['required_with:employments', 'string', 'max:200'],
            'employments.*.position'         => ['nullable', 'string', 'max:150'],

            // Tattoos
            'tattoos'                        => ['nullable', 'array'],
            'tattoos.*.location'             => ['required_with:tattoos', 'string', 'max:150'],
            'tattoos.*.size'                 => ['nullable', 'string'],
            'tattoos.*.description'          => ['nullable', 'string', 'max:255'],
            'tattoos.*.is_visible'           => ['nullable', 'boolean'],

            // Japan Contacts
            'japan_contacts'                    => ['nullable', 'array'],
            'japan_contacts.*.affiliation_type' => ['required_with:japan_contacts', 'string', 'in:marucon,non_marucon'],
            'japan_contacts.*.name'             => ['required_with:japan_contacts', 'string', 'max:150'],
            'japan_contacts.*.batch_no'         => ['nullable', 'string', 'max:50'],
            'japan_contacts.*.company_name'     => ['nullable', 'string', 'max:150'],
            'japan_contacts.*.relation'         => ['nullable', 'string', 'max:100'],
            'japan_contacts.*.contact_number'   => ['nullable', 'string', 'max:30'],
        ];
    }
}