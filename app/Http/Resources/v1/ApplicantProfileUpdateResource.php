<?php

namespace App\Http\Resources\v1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ApplicantProfileUpdateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $proposed = $this->proposed_payload ?? [];

        $guarantorsSubmitted = array_key_exists('guarantors', $proposed);
        $proposedGuarantors = is_array($proposed['guarantors'] ?? null)
            ? $proposed['guarantors']
            : [];

        $applicant = $this->relationLoaded('applicant')
            ? $this->applicant
            : null;

        $existingGuarantors = $applicant && $applicant->relationLoaded('guarantors')
            ? $applicant->guarantors
            : null;


        return [
            'id'               => $this->id,
            'applicant_id'     => $this->applicant_id,
            'status'           => $this->status,
            'proposed_payload' => $this->proposed_payload,
            'decline_reason'   => $this->decline_reason,
            'reviewed_by'      => $this->reviewed_by,
            'reviewed_at'      => $this->reviewed_at,
            'created_at'       => $this->created_at,
            'updated_at'       => $this->updated_at,

            // ═══════════════════════════════════════════════════════
            // 🛡️ GUARANTORS STATUS & COMPARISON FOR STAFF
            // ═══════════════════════════════════════════════════════
            'guarantors_summary' => [
                // Distinguishes an omitted field from [] (a request to remove all).
                'guarantors_submitted' => $guarantorsSubmitted,
                'proposed_guarantors_count' => count($proposedGuarantors),
                'proposed_guarantors' => $proposedGuarantors,

                // Null means the relationship was not loaded, not that it is empty.
                'has_existing_guarantors' => $existingGuarantors?->isNotEmpty(),
                'existing_guarantors_count' => $existingGuarantors?->count(),
                'existing_guarantors' => $existingGuarantors?->map(fn($g) => [
                    'id' => $g->id,
                    'sequence' => $g->sequence,
                    'full_name' => $g->full_name,
                    'relationship' => $g->relationship,
                    'date_of_birth' => $g->date_of_birth?->format('Y-m-d'),
                    'age' => $g->age,
                    'civil_status' => $g->civil_status?->value,
                    'nationality' => $g->nationality,
                    'address' => $g->address,
                    'residence_cert_no' => $g->residence_cert_no,
                    'residence_cert_issued_at' => $g->residence_cert_issued_at?->format('Y-m-d'),
                    'residence_cert_place' => $g->residence_cert_place,
                ]),
            ],

            'applicant' => $this->whenLoaded('applicant', function () use ($existingGuarantors) {
                return [
                    'id'               => $this->applicant->id,
                    'first_name'       => $this->applicant->first_name,
                    'middle_name'      => $this->applicant->middle_name,
                    'last_name'        => $this->applicant->last_name,
                    'full_name'        => trim("{$this->applicant->first_name} {$this->applicant->last_name}"),
                    'applicant_code'   => $this->applicant->applicant_code,
                    'city'             => $this->applicant->city,
                    'province'         => $this->applicant->province,
                    'mobile'           => $this->applicant->mobile,
                    'passport_number'  => $this->applicant->passport_number,
                    'status'           => $this->applicant->status ?? null,
                    'has_guarantors' => $existingGuarantors?->isNotEmpty(),
                    'guarantors_count' => $existingGuarantors?->count(),
                ];
            }),

            // Who approved / declined it
            'reviewer' => $this->whenLoaded('reviewer', function () {
                if (!$this->reviewer) {
                    return null;
                }

                $fullName = trim(
                    "{$this->reviewer->first_name} " .
                        ($this->reviewer->middle_name ? "{$this->reviewer->middle_name} " : '') .
                        "{$this->reviewer->last_name}"
                );

                return [
                    'id'          => $this->reviewer->id,
                    'first_name'  => $this->reviewer->first_name,
                    'middle_name' => $this->reviewer->middle_name,
                    'last_name'   => $this->reviewer->last_name,
                    'full_name'   => $fullName,
                    'name'        => $fullName,
                ];
            }),
        ];
    }
}
