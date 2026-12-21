<?php

namespace App\Domain\Portal\Actions;

use App\Domain\Portal\DTOs\PublicRegisterApplicantDTO;
use App\Enums\ApplicantStatus;
use App\Models\Applicant;
use App\Models\ApplicantPortalAccount;
use App\Models\DocumentType;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PublicRegisterApplicantAction
{
    public function execute(PublicRegisterApplicantDTO $dto): array
    {
        return DB::transaction(function () use ($dto) {
            // 1. Create Core Applicant
            $applicant = Applicant::create([
                'status'                         => ApplicantStatus::SelfRegistered,
                'created_by'                     => null,
                'first_name'                     => $dto->firstName,
                'middle_name'                    => $dto->middleName,
                'last_name'                      => $dto->lastName,
                'suffix'                         => $dto->suffix,
                'date_of_birth'                  => $dto->dateOfBirth,
                'birthplace'                     => $dto->birthplace ?? 'Philippines',
                'religion'                       => $dto->religion,
                'nationality'                    => $dto->nationality ?? 'Filipino',
                'gender'                         => $dto->gender,
                'civil_status'                   => $dto->civilStatus,
                'number_of_children'             => $dto->numberOfChildren ?? 0,
                'english_proficiency_pct'        => $dto->englishProficiencyPct ?? 0,
                'phone'                          => $dto->phone,
                'mobile'                         => $dto->mobile,
                'email'                          => $dto->email,
                'facebook_url'                   => $dto->facebookUrl,

                // Physical Metrics
                'height_cm'                      => $dto->heightCm,
                'weight_kg'                      => $dto->weightKg,
                'dominant_hand'                  => $dto->dominantHand,
                'blood_type'                     => $dto->bloodType,

                // Addresses
                'current_address'                => $dto->currentAddress,
                'permanent_address'              => $dto->permanentAddress,
                'city'                           => $dto->city,
                'province'                       => $dto->province,
                'postal_code'                    => $dto->postalCode,

                // Passport & IDs
                'passport_number'                => $dto->passportNumber,
                'passport_issue_date'            => $dto->passportIssueDate,
                'passport_expiry'                => $dto->passportExpiry,
                'passport_issuing_office_id'     => $dto->passportIssuingOfficeId,
                'sss_number'                     => $dto->sssNumber,
                'tin_number'                     => $dto->tinNumber,
                'philhealth_number'              => $dto->philhealthNumber,
                'pagibig_number'                 => $dto->pagibigNumber,

                // AIS Position & Trade Test
                'applied_position'               => $dto->appliedPosition ?? 'Trainee',
                'trade_test_try'                 => $dto->tradeTestTry ?? '1st',
                'trade_test_date'                => $dto->tradeTestDate,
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
            ]);

            // 2. Save Lifestyle Habits
            $lifestyleData = is_array($dto->lifestyle) ? $dto->lifestyle : [];
            if ($dto->isSmoking !== null) {
                $lifestyleData['is_smoking'] = (bool) $dto->isSmoking;
            }
            if (!empty($dto->smokingFrequency)) {
                $lifestyleData['smoking_frequency'] = $dto->smokingFrequency;
            }
            if ($dto->isDrinkingAlcohol !== null) {
                $lifestyleData['is_drinking_alcohol'] = (bool) $dto->isDrinkingAlcohol;
            }
            if (!empty($dto->drinkingFrequency)) {
                $lifestyleData['drinking_frequency'] = $dto->drinkingFrequency;
            }

            if (!empty($lifestyleData)) {
                $applicant->lifestyle()->create($lifestyleData);
            }

            // 3. Save Family Background & Emergency Contacts
            $familyData = array_filter([
                'father_name'                    => $dto->fatherName,
                'father_occupation'              => $dto->fatherOccupation,
                'father_contact'                 => $dto->fatherContact,
                'mother_name'                    => $dto->motherName,
                'mother_occupation'              => $dto->motherOccupation,
                'mother_contact'                 => $dto->motherContact,
                'spouse_name'                    => $dto->spouseName,
                'spouse_occupation'              => $dto->spouseOccupation,
                'spouse_contact'                 => $dto->spouseContact,
                'spouse_salary'                  => $dto->spouseSalary,
                'spouse_salary_unit'             => $dto->spouseSalaryUnit ?? 'per_month',
                'emergency_contact_name'         => $dto->emergencyContactName,
                'emergency_contact_relationship' => $dto->emergencyContactRelationship,
                'emergency_contact_phone'        => $dto->emergencyContactPhone,
                'emergency_contact_address'      => $dto->emergencyContactAddress,
                'living_arrangement'             => $dto->livingArrangement,
                'living_situation'               => $dto->livingSituation,
                'birth_order'                    => $dto->birthOrder,
                'siblings_count'                 => $dto->siblingsCount,
                'siblings_description'           => $dto->siblingsDescription,
            ], fn($v) => !is_null($v));

            if (!empty($familyData)) {
                $familyCols = Schema::getColumnListing('applicant_family');
                $validFamilyData = array_intersect_key($familyData, array_flip($familyCols));
                if (!empty($validFamilyData)) {
                    $applicant->family()->create($validFamilyData);
                }
            }

            // 4. Upload & Link 2x2 ID Photo
            if ($dto->idPhoto) {
                $docTypeId = DocumentType::whereIn('code', ['ID_PHOTO', 'id_photo'])
                    ->orWhere('name', 'like', '%2x2%')
                    ->value('id');

                $filePath = $dto->idPhoto->store("applicants/{$applicant->id}/documents", 'public');

                $applicant->documents()->create([
                    'document_type_id'   => $docTypeId,
                    'file_path'          => $filePath,
                    'file_name'          => $dto->idPhoto->getClientOriginalName(),
                    'file_size'          => $dto->idPhoto->getSize(),
                    'mime_type'          => $dto->idPhoto->getMimeType(),
                    'is_current_version' => true,
                ]);
            }

            // 5. Save Relational Child Records
            if (!empty($dto->educations)) {
                $applicant->educations()->createMany($dto->educations);
            }

            if (!empty($dto->employments)) {
                $applicant->employments()->createMany($dto->employments);
            }

            if (!empty($dto->tattoos)) {
                $applicant->tattoos()->createMany($dto->tattoos);
            }

            if (!empty($dto->japanContacts)) {
                $applicant->japanContacts()->createMany($dto->japanContacts);
            }

            // 6. Save Guarantors (Co-Makers)
            if (!empty($dto->guarantors) && is_array($dto->guarantors)) {
                foreach (array_values($dto->guarantors) as $index => $g) {
                    if (empty($g['full_name'])) {
                        continue;
                    }

                    $dob = !empty($g['date_of_birth']) ? $g['date_of_birth'] : null;
                    $age = $dob ? Carbon::parse($dob)->age : ($g['age'] ?? null);

                    $applicant->guarantors()->create([
                        'sequence'                 => $index + 1,
                        'full_name'                => $g['full_name'],
                        'relationship'             => $g['relationship'] ?? null,
                        'date_of_birth'            => $dob,
                        'age'                      => $age,
                        'civil_status'             => $g['civil_status'] ?? null,
                        'nationality'              => $g['nationality'] ?? 'Filipino',
                        'address'                  => $g['address'] ?? null,
                        'residence_cert_no'        => $g['residence_cert_no'] ?? null,
                        'residence_cert_issued_at' => $g['residence_cert_issued_at'] ?? null,
                        'residence_cert_place'     => $g['residence_cert_place'] ?? null,
                    ]);
                }
            }

            // 7. Create Portal Account
            $password = !empty($dto->password) ? $dto->password : Str::random(12);

            $account = ApplicantPortalAccount::create([
                'applicant_id' => $applicant->id,
                'email'        => strtolower($dto->email),
                'password'     => Hash::make($password),
                'status'       => 'disabled',
            ]);

            return [
                'applicant' => $applicant,
                'account'   => $account,
            ];
        });
    }
}