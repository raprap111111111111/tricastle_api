<?php

namespace App\Http\Requests\v1\Portal;

use Illuminate\Foundation\Http\FormRequest;
use App\Enums\CivilStatus;
use Illuminate\Validation\Rule;

class SubmitProfileUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $jsonFields = [
            'guarantors',
            'lifestyle',
            'educations',
            'employments',
            'tattoos',
            'japan_contacts',
            'family',
        ];

        $merged = [];
        foreach ($jsonFields as $field) {
            $val = $this->input($field);
            if (is_string($val)) {
                $decoded = json_decode($val, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $merged[$field] = $decoded;
                }
            }
        }

        // Filter out empty guarantor rows (e.g. unfilled 2nd slot from frontend)
        $guarantors = $merged['guarantors'] ?? $this->input('guarantors');
        if (is_array($guarantors)) {
            $merged['guarantors'] = array_values(array_filter($guarantors, function ($item) {
                return is_array($item) && trim((string) ($item['full_name'] ?? '')) !== '';
            }));
        }

        if (!empty($merged)) {
            $this->merge($merged);
        }
    }

    public function rules(): array
    {
        return [
            // Personal & Physical
            'first_name'                 => ['nullable', 'string', 'max:100'],
            'middle_name'                => ['nullable', 'string', 'max:100'],
            'last_name'                  => ['nullable', 'string', 'max:100'],
            'suffix'                     => ['nullable', 'string', 'max:20'],
            'gender'                     => ['nullable', 'string', 'max:20'],
            'date_of_birth'              => ['nullable', 'string'],
            'birthplace'                 => ['nullable', 'string', 'max:150'],
            'civil_status'               => ['nullable', 'string', 'max:30'],
            'nationality'                => ['nullable', 'string', 'max:100'],
            'religion'                   => ['nullable', 'string', 'max:50'],
            'blood_type'                 => ['nullable', 'string', 'max:20'],
            'height_cm'                  => ['nullable', 'numeric'],
            'weight_kg'                  => ['nullable', 'numeric'],
            'dominant_hand'              => ['nullable', 'string', 'max:20'],
            'understands_basic_english'  => ['nullable'],
            'number_of_children'         => ['nullable', 'numeric'],

            // Contact & Address
            'mobile'                     => ['nullable', 'string', 'max:50'],
            'phone'                      => ['nullable', 'string', 'max:50'],
            'email'                      => ['nullable', 'email', 'max:150'],
            'facebook_url'               => ['nullable', 'string', 'max:255'],
            'current_address'            => ['nullable', 'string', 'max:255'],
            'permanent_address'          => ['nullable', 'string', 'max:255'],
            'region'                     => ['nullable', 'string', 'max:100'],
            'province'                   => ['nullable', 'string', 'max:100'],
            'city'                       => ['nullable', 'string', 'max:100'],
            'barangay'                   => ['nullable', 'string', 'max:100'],
            'postal_code'                => ['nullable', 'string', 'max:20'],

            // Government IDs & Passport
            'passport_number'            => ['nullable', 'string', 'max:50'],
            'passport_issue_date'        => ['nullable', 'string'],
            'passport_expiry'            => ['nullable', 'string'],
            'passport_issue_place'       => ['nullable', 'string', 'max:150'],
            'passport_issuing_office_id' => ['nullable', 'integer'],
            'sss_number'                 => ['nullable', 'string', 'max:50'],
            'tin_number'                 => ['nullable', 'string', 'max:50'],
            'philhealth_number'          => ['nullable', 'string', 'max:50'],
            'pagibig_number'             => ['nullable', 'string', 'max:50'],

            // Family & Living Situation
            'father_name'                    => ['nullable', 'string', 'max:150'],
            'father_occupation'              => ['nullable', 'string', 'max:100'],
            'father_contact'                 => ['nullable', 'string', 'max:50'],
            'mother_name'                    => ['nullable', 'string', 'max:150'],
            'mother_occupation'              => ['nullable', 'string', 'max:100'],
            'mother_contact'                 => ['nullable', 'string', 'max:50'],
            'spouse_name'                    => ['nullable', 'string', 'max:150'],
            'spouse_occupation'              => ['nullable', 'string', 'max:100'],
            'spouse_contact'                 => ['nullable', 'string', 'max:50'],
            'spouse_salary'                  => ['nullable', 'numeric'],
            'spouse_salary_unit'             => ['nullable', 'string', 'max:20'],
            'living_arrangement'             => ['nullable', 'string', 'max:100'],
            'living_situation'               => ['nullable', 'string', 'max:100'],
            'birth_order'                    => ['nullable', 'numeric'],
            'number_of_siblings'             => ['nullable', 'numeric'],
            'siblings_count'                 => ['nullable', 'numeric'],
            'siblings_description'           => ['nullable', 'string', 'max:255'],
            'emergency_contact_name'         => ['nullable', 'string', 'max:150'],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:100'],
            'emergency_contact_phone'        => ['nullable', 'string', 'max:50'],
            'emergency_contact_address'      => ['nullable', 'string', 'max:255'],

            // ═══════════════════════════════════════════════════════
            // 🛡️ GUARANTORS VALIDATION RULES
            // ═══════════════════════════════════════════════════════
            'guarantors' => ['sometimes', 'array', 'max:2'],
            'guarantors.*' => ['required', 'array'],
            'guarantors.*.full_name' => ['required', 'string', 'max:150'],
            'guarantors.*.relationship' => ['nullable', 'string', 'max:100'],
            'guarantors.*.date_of_birth' => ['nullable', 'date'],
            'guarantors.*.age' => ['nullable', 'integer', 'min:0'],
            'guarantors.*.civil_status' => ['nullable', Rule::enum(CivilStatus::class)],
            'guarantors.*.nationality' => ['nullable', 'string', 'max:50'],
            'guarantors.*.address' => ['nullable', 'string', 'max:255'],
            'guarantors.*.residence_cert_no' => ['nullable', 'string', 'max:50'],
            'guarantors.*.residence_cert_issued_at' => ['nullable', 'date'],
            'guarantors.*.residence_cert_place' => ['nullable', 'string', 'max:150'],

            // Relational Sub-arrays
            'family'         => ['nullable', 'array'],
            'lifestyle'      => ['nullable', 'array'],
            'educations'     => ['nullable', 'array'],
            'employments'    => ['nullable', 'array'],
            'tattoos'        => ['nullable', 'array'],
            'japan_contacts' => ['nullable', 'array'],

            // Files
            'id_photo'       => ['nullable', 'file', 'image', 'max:5120'],
            'biodata_file'   => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:10240'],
        ];
    }
}
