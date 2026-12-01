<?php

namespace App\Domain\Applicant\Actions;

use App\Models\Applicant;
use App\Models\ApplicantFamily;
use Illuminate\Support\Facades\DB;

class UpdateApplicantFamilyAction
{
    public function execute(Applicant $applicant, array $data): ApplicantFamily
    {
        return DB::transaction(function () use ($applicant, $data) {
            // 1. Update or create the ApplicantFamily record
            $family = $applicant->family()->updateOrCreate(
                ['applicant_id' => $applicant->id],
                [
                    'spouse_name'          => $data['spouse_name'] ?? null,
                    'spouse_occupation'    => $data['spouse_occupation'] ?? null,
                    'spouse_salary'        => $data['spouse_salary'] ?? null,
                    'spouse_salary_unit'   => $data['spouse_salary_unit'] ?? 'per_month',
                    'father_name'          => $data['father_name'] ?? null,
                    'mother_name'          => $data['mother_name'] ?? null,
                    'living_arrangement'   => $data['living_arrangement'] ?? null,
                    'siblings_description' => $data['siblings_description'] ?? null,
                ]
            );

            // 2. Keep main applicant table in sync (if your system keeps mirror legacy columns)
            $applicant->update([
                'father_name'       => $data['father_name'] ?? $applicant->father_name,
                'father_occupation' => $data['father_occupation'] ?? $applicant->father_occupation,
                'father_contact'    => $data['father_contact'] ?? $applicant->father_contact,
                'mother_name'       => $data['mother_name'] ?? $applicant->mother_name,
                'mother_occupation' => $data['mother_occupation'] ?? $applicant->mother_occupation,
                'mother_contact'    => $data['mother_contact'] ?? $applicant->mother_contact,
                'spouse_name'       => $data['spouse_name'] ?? $applicant->spouse_name,
                'spouse_occupation' => $data['spouse_occupation'] ?? $applicant->spouse_occupation,
                'spouse_contact'    => $data['spouse_contact'] ?? $applicant->spouse_contact,
            ]);

            return $family;
        });
    }
}