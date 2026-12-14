<?php

namespace App\Domain\Portal\Actions;

use App\Domain\Portal\DTOs\PublicRegisterApplicantDTO;
use App\Enums\ApplicantStatus;
use App\Models\Applicant;
use App\Models\ApplicantPortalAccount;
use Illuminate\Support\Facades\DB;

class PublicRegisterApplicantAction
{
    public function execute(PublicRegisterApplicantDTO $dto): array
    {
        return DB::transaction(function () use ($dto) {
            // 1. Create Applicant with full public registration profile
            $applicant = Applicant::create([
                'status'                         => ApplicantStatus::SelfRegistered,
                'created_by'                     => null,
                'first_name'                     => $dto->firstName,
                'middle_name'                    => $dto->middleName,
                'last_name'                      => $dto->lastName,
                'suffix'                         => $dto->suffix,
                'date_of_birth'                  => $dto->dateOfBirth,
                'birthplace'                     => $dto->birthplace,
                'religion'                       => $dto->religion,
                'nationality'                    => $dto->nationality ?? 'Filipino',
                'gender'                         => $dto->gender,
                'civil_status'                   => $dto->civilStatus,
                'number_of_children'             => $dto->numberOfChildren ?? 0,
                'phone'                          => $dto->phone,
                'mobile'                         => $dto->mobile,
                'email'                          => $dto->email,
                'facebook_url'                   => $dto->facebookUrl,

                // Physical
                'height_cm'                      => $dto->heightCm,
                'weight_kg'                      => $dto->weightKg,
                'dominant_hand'                  => $dto->dominantHand,
                'blood_type'                     => $dto->bloodType,

                // Address
                'current_address'                => $dto->currentAddress,
                'permanent_address'              => $dto->permanentAddress,
                'city'                           => $dto->city,
                'province'                       => $dto->province,
                'postal_code'                    => $dto->postalCode,

                // Passport & IDs
                'passport_number'                => $dto->passportNumber,
                'passport_issue_date'            => $dto->passportIssueDate,       // 👈 ADDED HERE
                'passport_expiry'                => $dto->passportExpiry,
                'passport_issuing_office_id'     => $dto->passportIssuingOfficeId, // 👈 ADDED HERE
                'sss_number'                     => $dto->sssNumber,
                'tin_number'                     => $dto->tinNumber,
                'philhealth_number'              => $dto->philhealthNumber,
                'pagibig_number'                 => $dto->pagibigNumber,

                // Position & Deployment
                'applied_position'               => $dto->appliedPosition,
                'skill_category'                 => $dto->skillCategory,
                'trade_or_occupation'            => $dto->tradeOrOccupation,
                'understands_basic_english'      => $dto->understandsBasicEnglish ?? true,
                'jlpt_level'                     => $dto->jlptLevel,
                'willing_to_be_deployed'         => $dto->willingToBeDeployed ?? true,
                'japan_deployment_ready'         => $dto->japanDeploymentReady ?? false,
                'preferred_work_location'        => $dto->preferredWorkLocation,
                'previous_japan_experience'      => $dto->previousJapanExperience ?? false,
                'years_japan_experience'         => $dto->yearsJapanExperience ?? 0,
                'has_titp_certificate'           => $dto->hasTitpCertificate ?? false,
                'titp_occupation'                => $dto->titpOccupation,
                'ssw_eligible'                   => $dto->sswEligible ?? false,
                'expected_salary'                => $dto->expectedSalary,
                'expected_salary_currency'       => $dto->expectedSalaryCurrency ?? 'JPY',

                // Family
                'father_name'                    => $dto->fatherName,
                'father_occupation'              => $dto->fatherOccupation,
                'father_contact'                 => $dto->fatherContact,
                'mother_name'                    => $dto->motherName,
                'mother_occupation'              => $dto->motherOccupation,
                'mother_contact'                 => $dto->motherContact,
                'spouse_name'                    => $dto->spouseName,
                'spouse_occupation'              => $dto->spouseOccupation,
                'spouse_contact'                 => $dto->spouseContact,

                // Emergency Contact
                'emergency_contact_name'         => $dto->emergencyContactName,
                'emergency_contact_relationship' => $dto->emergencyContactRelationship,
                'emergency_contact_phone'        => $dto->emergencyContactPhone,
                'emergency_contact_address'      => $dto->emergencyContactAddress,
            ]);


            // 2. Save Relational Child Records
            if (!empty($dto->educations)) {
                $applicant->educations()->createMany($dto->educations);
            }

            if (!empty($dto->employments)) {
                $applicant->employments()->createMany($dto->employments);
            }

            if (!empty($dto->lifestyle)) {
                $applicant->lifestyle()->create($dto->lifestyle);
            }

            if (!empty($dto->tattoos)) {
                $applicant->tattoos()->createMany($dto->tattoos);
            }


            // 3. Create Portal Account (status: disabled prevents login until staff accepts)
            $account = ApplicantPortalAccount::create([
                'applicant_id' => $applicant->id,
                'email'        => $dto->email,
                'password'     => $dto->password,
                'status'       => 'disabled',
            ]);

            return [
                'applicant' => $applicant,
                'account'   => $account,
            ];
        });
    }
}
