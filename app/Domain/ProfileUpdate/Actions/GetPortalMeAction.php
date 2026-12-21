<?php

namespace App\Domain\ProfileUpdate\Actions;

use App\Models\ApplicantProfileUpdate;
use App\Models\ApplicantPortalAccount;

class GetPortalMeAction
{
    protected array $requiredFields = [
        'current_address',
        'city',
        'province',
        'mobile',
        'birthplace',
        'civil_status',
        'religion',
        'passport_number',
        'passport_expiry',
        'passport_issue_date',
        'emergency_contact_name',
        'emergency_contact_relationship',
        'emergency_contact_phone',
        'date_of_birth',
        'gender',
        'nationality',
        'facebook_url',
    ];

    public function execute(ApplicantPortalAccount $account): array
    {
        $account->loadMissing(['applicant.family', 'applicant.guarantors']);
        $applicant = $account->applicant;

        $applicantData = null;
        $missingFields = [];
        $pendingRequest = null;

        if ($applicant) {
            // Auto-replace placeholder .legacy email with the portal login email
            if (!empty($account->email) && (empty($applicant->email) || str_ends_with($applicant->email, '.legacy'))) {
                $applicant->update(['email' => $account->email]);
                $applicant->email = $account->email;
            }

            $family = $applicant->family;

            $applicantData = [
                'id'                 => $applicant->id,
                'first_name'         => $applicant->first_name,
                'middle_name'        => $applicant->middle_name,
                'last_name'          => $applicant->last_name,
                'applicant_code'     => $applicant->applicant_code,
                'email'              => $applicant->email,
                'mobile'             => $applicant->mobile,
                'phone'              => $applicant->phone,
                'facebook_url'       => $applicant->facebook_url,
                'gender'             => $applicant->gender,
                'civil_status'       => $applicant->civil_status?->value ?? $applicant->civil_status,
                'date_of_birth'      => $applicant->date_of_birth ? \Carbon\Carbon::parse($applicant->date_of_birth)->format('Y-m-d') : null,
                'number_of_children' => $applicant->number_of_children,
                'nationality'        => $applicant->nationality,

                // Address & Physical
                'height_cm'          => $applicant->height_cm,
                'weight_kg'          => $applicant->weight_kg,
                'dominant_hand'      => $applicant->dominant_hand,
                'blood_type'         => $applicant->blood_type,
                'province'           => $applicant->province,
                'city'               => $applicant->city,
                'current_address'    => $applicant->current_address,
                'permanent_address'  => $applicant->permanent_address,
                'postal_code'        => $applicant->postal_code,
                'birthplace'         => $applicant->birthplace,
                'religion'           => $applicant->religion,

                // Documents & IDs
                'passport_number'     => $applicant->passport_number,
                'passport_expiry'     => $applicant->passport_expiry ? \Carbon\Carbon::parse($applicant->passport_expiry)->format('Y-m-d') : null,
                'passport_issue_date' => $applicant->passport_issue_date ? \Carbon\Carbon::parse($applicant->passport_issue_date)->format('Y-m-d') : null,
                'sss_number'          => $applicant->sss_number,
                'tin_number'          => $applicant->tin_number,
                'philhealth_number'   => $applicant->philhealth_number,
                'pagibig_number'      => $applicant->pagibig_number,

                // Deployment & Skills
                'trade_or_occupation'        => $applicant->trade_or_occupation,
                'skill_category'             => $applicant->skill_category,
                'jlpt_level'                 => $applicant->jlpt_level,
                'understands_basic_english'  => (bool) $applicant->understands_basic_english,
                'willing_to_be_deployed'     => (bool) $applicant->willing_to_be_deployed,
                'japan_deployment_ready'     => (bool) $applicant->japan_deployment_ready,
                'previous_japan_experience'  => (bool) $applicant->previous_japan_experience,
                'years_japan_experience'     => $applicant->years_japan_experience,
                'has_titp_certificate'       => (bool) $applicant->has_titp_certificate,
                'titp_occupation'            => $applicant->titp_occupation,
                'ssw_eligible'               => (bool) $applicant->ssw_eligible,

                // ═══════════════════════════════════════════════════════
                // 👨‍👩‍👦 COMPLETE FAMILY DETAILS (All 21 Columns)
                // ═══════════════════════════════════════════════════════
                'father_name'                    => $family?->father_name ?? $applicant->father_name,
                'father_occupation'              => $family?->father_occupation,
                'father_contact'                 => $family?->father_contact,
                'mother_name'                    => $family?->mother_name ?? $applicant->mother_name,
                'mother_occupation'              => $family?->mother_occupation,
                'mother_contact'                 => $family?->mother_contact,
                'spouse_name'                    => $family?->spouse_name ?? $applicant->spouse_name,
                'spouse_occupation'              => $family?->spouse_occupation,
                'spouse_contact'                 => $family?->spouse_contact,
                'spouse_salary'                  => $family?->spouse_salary,
                'spouse_salary_unit'             => $family?->spouse_salary_unit ?? 'per_month',
                'emergency_contact_name'         => $family?->emergency_contact_name ?? $applicant->emergency_contact_name,
                'emergency_contact_relationship' => $family?->emergency_contact_relationship ?? $applicant->emergency_contact_relationship,
                'emergency_contact_phone'        => $family?->emergency_contact_phone ?? $applicant->emergency_contact_phone,
                'emergency_contact_address'      => $family?->emergency_contact_address ?? $applicant->emergency_contact_address,
                'living_arrangement'             => $family?->living_arrangement,
                'living_situation'               => $family?->living_situation,
                'birth_order'                    => $family?->birth_order,
                'siblings_count'                 => $family?->siblings_count,
                'number_of_siblings'             => $family?->siblings_count,
                'siblings_description'           => $family?->siblings_description,

                // Structured Family Object (if frontend uses nested state)
                'family' => [
                    'father' => [
                        'name'       => $family?->father_name ?? $applicant->father_name,
                        'occupation' => $family?->father_occupation,
                        'contact'    => $family?->father_contact,
                    ],
                    'mother' => [
                        'name'       => $family?->mother_name ?? $applicant->mother_name,
                        'occupation' => $family?->mother_occupation,
                        'contact'    => $family?->mother_contact,
                    ],
                    'spouse' => [
                        'name'        => $family?->spouse_name ?? $applicant->spouse_name,
                        'occupation'  => $family?->spouse_occupation,
                        'contact'     => $family?->spouse_contact,
                        'salary'      => $family?->spouse_salary,
                        'salary_unit' => $family?->spouse_salary_unit ?? 'per_month',
                    ],
                    'emergency_contact' => [
                        'name'         => $family?->emergency_contact_name ?? $applicant->emergency_contact_name,
                        'relationship' => $family?->emergency_contact_relationship ?? $applicant->emergency_contact_relationship,
                        'phone'        => $family?->emergency_contact_phone ?? $applicant->emergency_contact_phone,
                        'address'      => $family?->emergency_contact_address ?? $applicant->emergency_contact_address,
                    ],
                    'living_arrangement'   => $family?->living_arrangement,
                    'living_situation'     => $family?->living_situation,
                    'birth_order'          => $family?->birth_order,
                    'siblings_count'       => $family?->siblings_count,
                    'siblings_description' => $family?->siblings_description,
                ],

                // ═══════════════════════════════════════════════════════
                // 🛡️ GUARANTORS LIST FOR PORTAL
                // ═══════════════════════════════════════════════════════
                'guarantors' => $applicant->guarantors->map(fn($g) => [
                    'id'                       => $g->id,
                    'sequence'                 => $g->sequence,
                    'full_name'                => $g->full_name,
                    'relationship'             => $g->relationship,
                    'date_of_birth'            => $g->date_of_birth?->format('Y-m-d'),
                    'age'                      => $g->age ?? $g->computed_age,
                    'civil_status'             => $g->civil_status?->value ?? $g->civil_status,
                    'nationality'              => $g->nationality,
                    'address'                  => $g->address,
                    'residence_cert_no'        => $g->residence_cert_no,
                    'residence_cert_issued_at' => $g->residence_cert_issued_at?->format('Y-m-d'),
                    'residence_cert_place'     => $g->residence_cert_place,
                ]),
            ];

            // Calculate missing fields including family and guarantors
            $missingFields = collect($this->requiredFields)->filter(function ($field) use ($applicant, $family) {
                $val = $applicant->{$field} ?? $family?->{$field};
                return empty($val);
            })->values()->all();

            $pending = ApplicantProfileUpdate::where('applicant_id', $applicant->id)
                ->where('status', 'pending')
                ->first();

            if ($pending) {
                $pendingRequest = [
                    'id'               => $pending->id,
                    'proposed_payload' => $pending->proposed_payload,
                    'status'           => $pending->status,
                    'created_at'       => $pending->created_at?->toIso8601String(),
                ];
            }
        }

        return [
            'account'         => [
                'id'            => $account->id,
                'email'         => $account->email,
                'applicant_id'  => $account->applicant_id,
                'status'        => $account->status,
                'last_login_at' => $account->last_login_at?->toIso8601String(),
            ],
            'applicant'       => $applicantData,
            'missing_fields'  => $missingFields,
            'pending_request' => $pendingRequest,
        ];
    }
}