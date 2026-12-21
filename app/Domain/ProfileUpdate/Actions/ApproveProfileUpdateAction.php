<?php

namespace App\Domain\ProfileUpdate\Actions;

use App\Models\Applicant;
use App\Models\ApplicantEducation;
use App\Models\ApplicantEmployment;
use App\Models\ApplicantGuarantor;
use App\Models\ApplicantJapanContact;
use App\Models\ApplicantProfileUpdate;
use App\Models\ApplicantTattoo;
use App\Models\PassportIssuingOffice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ApproveProfileUpdateAction
{
    public function execute(ApplicantProfileUpdate $update, int $staffId): void
    {
        DB::transaction(function () use ($update, $staffId) {
            /** @var Applicant|null $applicant */
            $applicant = $update->applicant;

            if ($applicant && !empty($update->proposed_payload)) {
                $rawPayload = (array) $update->proposed_payload;

                // 1. Extract relational sub-payloads before applicant column update
                $guarantorsData    = $rawPayload['guarantors'] ?? null;
                $lifestyleData     = $rawPayload['lifestyle'] ?? null;
                $educationsData    = $rawPayload['educations'] ?? null;
                $employmentsData   = $rawPayload['employments'] ?? null;
                $tattoosData       = $rawPayload['tattoos'] ?? null;
                $japanContactsData = $rawPayload['japan_contacts'] ?? null;

                // 2. Lookup passport issuing office ID if text location was provided
                if (!empty($rawPayload['passport_issue_place']) && empty($rawPayload['passport_issuing_office_id'])) {
                    $office = PassportIssuingOffice::where('name', 'LIKE', '%' . trim($rawPayload['passport_issue_place']) . '%')
                        ->orWhere('code', 'LIKE', '%' . trim($rawPayload['passport_issue_place']) . '%')
                        ->first();
                    if ($office) {
                        $rawPayload['passport_issuing_office_id'] = $office->id;
                    }
                }

                // 3. Strip relational & non-applicant array fields
                $applicantPayload = collect($rawPayload)
                    ->except([
                        'id',
                        'applicant_code',
                        'status',
                        'created_at',
                        'updated_at',
                        'deleted_at',
                        'guarantors',
                        'lifestyle',
                        'educations',
                        'employments',
                        'tattoos',
                        'japan_contacts',
                        'documents',
                        'family',
                        'id_photo',
                        'biodata_file',
                    ])
                    ->toArray();

                // 4. Sanitize data and filter ONLY against columns that actually exist on 'applicants' table
                $sanitizedApplicantData = $this->sanitizePayload($applicantPayload);
                $applicantCols = Schema::getColumnListing($applicant->getTable());
                $validApplicantData = array_intersect_key($sanitizedApplicantData, array_flip($applicantCols));

                if (!empty($validApplicantData)) {
                    $applicant->update($validApplicantData);
                }

                // 5. Synchronize Family details (ApplicantFamily table)
                $this->syncFamily($applicant, $rawPayload);

                // 6. Synchronize other relational child tables
                if (is_array($guarantorsData)) {
                    $this->syncGuarantors($applicant, $guarantorsData);
                }

                if (is_array($lifestyleData)) {
                    $this->syncLifestyle($applicant, $lifestyleData);
                }

                if (is_array($educationsData)) {
                    $this->syncEducations($applicant, $educationsData);
                }

                if (is_array($employmentsData)) {
                    $this->syncEmployments($applicant, $employmentsData);
                }

                if (is_array($tattoosData)) {
                    $this->syncTattoos($applicant, $tattoosData);
                }

                if (is_array($japanContactsData)) {
                    $this->syncJapanContacts($applicant, $japanContactsData);
                }

                // 7. Attach uploaded files if present in the update
                if (!empty($rawPayload['id_photo']) && is_array($rawPayload['id_photo']) && !empty($rawPayload['id_photo']['file_path'])) {
                    $docTypeId = \App\Models\DocumentType::whereIn('code', ['ID_PHOTO', 'id_photo'])
                        ->orWhere('name', 'like', '%2x2%')
                        ->value('id');

                    $applicant->documents()->create([
                        'document_type_id'   => $docTypeId,
                        'file_path'          => $rawPayload['id_photo']['file_path'],
                        'file_name'          => $rawPayload['id_photo']['file_name'] ?? '2x2_photo.jpg',
                        'file_size'          => $rawPayload['id_photo']['file_size'] ?? 0,
                        'mime_type'          => $rawPayload['id_photo']['mime_type'] ?? 'image/jpeg',
                        'is_current_version' => true,
                    ]);
                }
            }

            // 8. Mark update request as approved
            $update->update([
                'status'      => 'approved',
                'reviewed_by' => $staffId,
                'reviewed_at' => now(),
            ]);
        });
    }

    /**
     * Synchronize Family & Emergency Contact details to ApplicantFamily model.
     */
    protected function syncFamily(Applicant $applicant, array $rawPayload): void
    {
        $fam = is_array($rawPayload['family'] ?? null) ? $rawPayload['family'] : [];

        $fatherName       = $rawPayload['father_name'] ?? $fam['father']['name'] ?? $fam['father_name'] ?? null;
        $fatherOccupation = $rawPayload['father_occupation'] ?? $fam['father']['occupation'] ?? $fam['father_occupation'] ?? null;
        $fatherContact    = $rawPayload['father_contact'] ?? $fam['father']['contact'] ?? $fam['father_contact'] ?? null;

        $motherName       = $rawPayload['mother_name'] ?? $fam['mother']['name'] ?? $fam['mother_name'] ?? null;
        $motherOccupation = $rawPayload['mother_occupation'] ?? $fam['mother']['occupation'] ?? $fam['mother_occupation'] ?? null;
        $motherContact    = $rawPayload['mother_contact'] ?? $fam['mother']['contact'] ?? $fam['mother_contact'] ?? null;

        $spouseName       = $rawPayload['spouse_name'] ?? $fam['spouse']['name'] ?? $fam['spouse_name'] ?? null;
        $spouseOccupation = $rawPayload['spouse_occupation'] ?? $fam['spouse']['occupation'] ?? $fam['spouse_occupation'] ?? null;
        $spouseContact    = $rawPayload['spouse_contact'] ?? $fam['spouse']['contact'] ?? $fam['spouse_contact'] ?? null;
        $spouseSalary     = $rawPayload['spouse_salary'] ?? $fam['spouse']['salary'] ?? $fam['spouse_salary'] ?? null;
        $spouseSalaryUnit = $rawPayload['spouse_salary_unit'] ?? $fam['spouse']['salary_unit'] ?? $fam['spouse_salary_unit'] ?? 'per_month';

        $emergencyName         = $rawPayload['emergency_contact_name'] ?? $fam['emergency_contact']['name'] ?? $fam['emergency_contact_name'] ?? null;
        $emergencyRelationship = $rawPayload['emergency_contact_relationship'] ?? $fam['emergency_contact']['relationship'] ?? $fam['emergency_contact_relationship'] ?? null;
        $emergencyPhone        = $rawPayload['emergency_contact_phone'] ?? $fam['emergency_contact']['phone'] ?? $fam['emergency_contact_phone'] ?? null;
        $emergencyAddress      = $rawPayload['emergency_contact_address'] ?? $fam['emergency_contact']['address'] ?? $fam['emergency_contact_address'] ?? null;

        $livingArrangement   = $rawPayload['living_arrangement'] ?? $fam['living_arrangement'] ?? null;
        $livingSituation     = $rawPayload['living_situation'] ?? $fam['living_situation'] ?? null;
        $birthOrder          = $rawPayload['birth_order'] ?? $fam['birth_order'] ?? null;
        $siblingsCount       = $rawPayload['number_of_siblings'] ?? $rawPayload['siblings_count'] ?? $fam['siblings_count'] ?? $fam['number_of_siblings'] ?? null;
        $siblingsDescription = $rawPayload['siblings_description'] ?? $fam['siblings_description'] ?? null;

        $familyData = [
            'father_name'                    => $fatherName ? mb_substr((string)$fatherName, 0, 150) : null,
            'father_occupation'              => $fatherOccupation ? mb_substr((string)$fatherOccupation, 0, 100) : null,
            'father_contact'                 => $fatherContact ? mb_substr((string)$fatherContact, 0, 50) : null,
            'mother_name'                    => $motherName ? mb_substr((string)$motherName, 0, 150) : null,
            'mother_occupation'              => $motherOccupation ? mb_substr((string)$motherOccupation, 0, 100) : null,
            'mother_contact'                 => $motherContact ? mb_substr((string)$motherContact, 0, 50) : null,
            'spouse_name'                    => $spouseName ? mb_substr((string)$spouseName, 0, 150) : null,
            'spouse_occupation'              => $spouseOccupation ? mb_substr((string)$spouseOccupation, 0, 100) : null,
            'spouse_contact'                 => $spouseContact ? mb_substr((string)$spouseContact, 0, 50) : null,
            'spouse_salary'                  => is_numeric($spouseSalary) ? (float)$spouseSalary : null,
            'spouse_salary_unit'             => $spouseSalaryUnit ? mb_substr((string)$spouseSalaryUnit, 0, 20) : 'per_month',
            'emergency_contact_name'         => $emergencyName ? mb_substr((string)$emergencyName, 0, 150) : null,
            'emergency_contact_relationship' => $emergencyRelationship ? mb_substr((string)$emergencyRelationship, 0, 100) : null,
            'emergency_contact_phone'        => $emergencyPhone ? mb_substr((string)$emergencyPhone, 0, 50) : null,
            'emergency_contact_address'      => $emergencyAddress ? mb_substr((string)$emergencyAddress, 0, 255) : null,
            'living_arrangement'             => $livingArrangement ? mb_substr((string)$livingArrangement, 0, 100) : null,
            'living_situation'               => $livingSituation ? mb_substr((string)$livingSituation, 0, 100) : null,
            'birth_order'                    => is_numeric($birthOrder) ? (int)$birthOrder : null,
            'siblings_count'                 => is_numeric($siblingsCount) ? (int)$siblingsCount : null,
            'siblings_description'           => $siblingsDescription ? mb_substr((string)$siblingsDescription, 0, 255) : null,
        ];

        $familyTable = $applicant->family()->getRelated()->getTable();
        $familyCols = Schema::getColumnListing($familyTable);
        $validFamilyData = array_intersect_key($familyData, array_flip($familyCols));

        $applicant->family()->updateOrCreate(
            ['applicant_id' => $applicant->id],
            $validFamilyData
        );
    }

    protected function sanitizePayload(array $payload): array
    {
        $trimStr = function ($val, int $max = 255): ?string {
            if ($val === null || $val === '') return null;
            $str = trim((string) $val);
            return $str !== '' ? mb_substr($str, 0, $max) : null;
        };

        $stringLimits = [
            'first_name'              => 100,
            'middle_name'             => 100,
            'last_name'               => 100,
            'suffix'                  => 20,
            'mobile'                  => 50,
            'phone'                   => 50,
            'email'                   => 150,
            'facebook_url'            => 255,
            'nationality'             => 100,
            'religion'                => 50,
            'birthplace'              => 150,
            'current_address'         => 255,
            'permanent_address'       => 255,
            'region'                  => 100,
            'province'                => 100,
            'city'                    => 100,
            'barangay'                => 100,
            'postal_code'             => 20,
            'passport_number'         => 50,
            'sss_number'              => 50,
            'tin_number'              => 50,
            'philhealth_number'       => 50,
            'pagibig_number'          => 50,
            'applied_position'        => 150,
            'trade_test_try'          => 20,
            'trade_or_occupation'     => 150,
            'skill_category'          => 150,
            'titp_occupation'         => 100,
            'preferred_work_location' => 150,
            'current_company'         => 150,
        ];

        foreach ($stringLimits as $field => $maxLen) {
            if (array_key_exists($field, $payload)) {
                $payload[$field] = $trimStr($payload[$field], $maxLen);
            }
        }

        if (array_key_exists('number_of_children', $payload)) {
            $payload['number_of_children'] = is_numeric($payload['number_of_children']) ? (int) $payload['number_of_children'] : 0;
        }
        if (array_key_exists('years_japan_experience', $payload)) {
            $payload['years_japan_experience'] = is_numeric($payload['years_japan_experience']) ? (int) $payload['years_japan_experience'] : null;
        }
        if (array_key_exists('height_cm', $payload)) {
            $payload['height_cm'] = is_numeric($payload['height_cm']) ? (float) $payload['height_cm'] : null;
        }
        if (array_key_exists('weight_kg', $payload)) {
            $payload['weight_kg'] = is_numeric($payload['weight_kg']) ? (float) $payload['weight_kg'] : null;
        }
        if (array_key_exists('expected_salary', $payload)) {
            $payload['expected_salary'] = is_numeric($payload['expected_salary']) ? (float) $payload['expected_salary'] : null;
        }
        if (array_key_exists('current_salary', $payload)) {
            $payload['current_salary'] = is_numeric($payload['current_salary']) ? (float) $payload['current_salary'] : null;
        }

        $boolFields = [
            'understands_basic_english',
            'willing_to_be_deployed',
            'japan_deployment_ready',
            'previous_japan_experience',
            'has_titp_certificate',
            'ssw_eligible',
        ];
        foreach ($boolFields as $bField) {
            if (array_key_exists($bField, $payload)) {
                $payload[$bField] = filter_var($payload[$bField], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            }
        }

        if (array_key_exists('jlpt_level', $payload)) {
            $jlpt = strtoupper(trim((string) ($payload['jlpt_level'] ?? '')));
            $allowedJlpt = ['N1', 'N2', 'N3', 'N4', 'N5'];
            $payload['jlpt_level'] = in_array($jlpt, $allowedJlpt, true) ? $jlpt : null;
        }

        if (isset($payload['dominant_hand'])) {
            $hand = strtolower(trim((string) $payload['dominant_hand']));
            if ($hand === 'ambidextrous') {
                $payload['dominant_hand'] = 'both';
            } else {
                $payload['dominant_hand'] = in_array($hand, ['left', 'right', 'both'], true) ? $hand : null;
            }
        }

        if (isset($payload['gender']) && $payload['gender'] !== null) {
            $gender = strtolower(trim((string) $payload['gender']));
            $payload['gender'] = in_array($gender, ['male', 'female'], true) ? $trimStr($gender, 20) : null;
        }

        if (isset($payload['civil_status']) && $payload['civil_status'] !== null) {
            $status  = strtolower(trim((string) $payload['civil_status']));
            $allowed = ['single', 'married', 'widowed', 'separated', 'divorced'];
            $payload['civil_status'] = in_array($status, $allowed, true) ? $trimStr($status, 30) : null;
        }

        if (array_key_exists('blood_type', $payload) && $payload['blood_type'] !== null) {
            $bt = strtoupper(trim((string) $payload['blood_type']));
            $payload['blood_type'] = $bt !== '' ? mb_substr($bt, 0, 20) : null;
        }

        $dateFields = [
            'date_of_birth',
            'passport_expiry',
            'passport_issue_date',
            'trade_test_date',
            'passport_received_at',
            'passport_expiration_date',
        ];

        foreach ($dateFields as $dateField) {
            if (array_key_exists($dateField, $payload)) {
                $payload[$dateField] = !empty($payload[$dateField]) ? $this->parseDate($payload[$dateField]) : null;
            }
        }

        return $payload;
    }

    protected function syncGuarantors(Applicant $applicant, array $guarantors): void
    {
        $applicant->guarantors()->delete();

        foreach (array_slice($guarantors, 0, 2) as $index => $item) {
            if (!is_array($item)) continue;

            $fullName = trim((string)($item['full_name'] ?? ''));
            if ($fullName === '') continue;

            $dob = !empty($item['date_of_birth']) ? $this->parseDate($item['date_of_birth']) : null;
            $age = $dob ? Carbon::parse($dob)->age : (isset($item['age']) && is_numeric($item['age']) ? (int)$item['age'] : null);
            $issuedAt = !empty($item['residence_cert_issued_at']) ? $this->parseDate($item['residence_cert_issued_at']) : null;

            ApplicantGuarantor::create([
                'applicant_id'             => $applicant->id,
                'sequence'                 => $index + 1,
                'full_name'                => mb_substr($fullName, 0, 150),
                'relationship'             => !empty($item['relationship']) ? mb_substr((string)$item['relationship'], 0, 100) : null,
                'date_of_birth'            => $dob,
                'age'                      => $age,
                'civil_status'             => !empty($item['civil_status']) ? mb_substr((string)$item['civil_status'], 0, 30) : null,
                'nationality'              => !empty($item['nationality']) ? mb_substr((string)$item['nationality'], 0, 50) : 'Filipino',
                'address'                  => !empty($item['address']) ? mb_substr((string)$item['address'], 0, 255) : null,
                'residence_cert_no'        => !empty($item['residence_cert_no']) ? mb_substr((string)$item['residence_cert_no'], 0, 50) : null,
                'residence_cert_issued_at' => $issuedAt,
                'residence_cert_place'     => !empty($item['residence_cert_place']) ? mb_substr((string)$item['residence_cert_place'], 0, 150) : null,
            ]);
        }
    }

    protected function syncLifestyle(Applicant $applicant, array $data): void
    {
        $applicant->lifestyle()->updateOrCreate(
            ['applicant_id' => $applicant->id],
            [
                'smoking'               => filter_var($data['smoking'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'smoking_frequency'     => !empty($data['smoking_frequency']) ? (string)$data['smoking_frequency'] : null,
                'drinking'              => filter_var($data['drinking'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'drinking_frequency'    => !empty($data['drinking_frequency']) ? (string)$data['drinking_frequency'] : null,
                'has_allergies'         => filter_var($data['has_allergies'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'allergies_description' => !empty($data['allergies_description']) ? (string)$data['allergies_description'] : null,
                'surgery_history'       => filter_var($data['surgery_history'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'surgery_details'       => !empty($data['surgery_details']) ? (string)$data['surgery_details'] : null,
                'food_restrictions'     => !empty($data['food_restrictions']) ? (string)$data['food_restrictions'] : null,
                'hobbies'               => !empty($data['hobbies']) ? (string)$data['hobbies'] : null,
            ]
        );
    }

    protected function syncEducations(Applicant $applicant, array $educations): void
    {
        $applicant->educations()->delete();

        foreach ($educations as $item) {
            if (!is_array($item) || empty($item['school_name'])) {
                continue;
            }

            $rawLevel   = $item['education_level'] ?? $item['level'] ?? '';
            $levelEnum  = \App\Enums\EducationLevel::tryFromString($rawLevel) ?? \App\Enums\EducationLevel::COLLEGE;

            $yearStarted = $item['year_started'] ?? $item['year_from'] ?? null;
            $yearEnded   = $item['year_ended'] ?? $item['year_to'] ?? null;

            $rawStatus  = $item['education_status'] ?? $item['status'] ?? null;
            $statusEnum = \App\Enums\EducationStatus::tryFromString($rawStatus);

            if (!$statusEnum) {
                $statusEnum = !empty($yearEnded) ? \App\Enums\EducationStatus::GRADUATE : \App\Enums\EducationStatus::GRADUATE;
            }

            ApplicantEducation::create([
                'applicant_id'     => $applicant->id,
                'education_level'  => $levelEnum->value,
                'education_status' => $statusEnum->value,
                'school_name'      => mb_substr((string)($item['school_name'] ?? ''), 0, 150),
                'course'           => !empty($item['course']) ? mb_substr((string)$item['course'], 0, 150) : null,
                'year_started'     => !empty($yearStarted) && is_numeric($yearStarted) ? (int)$yearStarted : null,
                'year_ended'       => !empty($yearEnded) && is_numeric($yearEnded) ? (int)$yearEnded : null,
                'honors'           => !empty($item['honors']) ? mb_substr((string)$item['honors'], 0, 100) : null,
                'remarks'          => !empty($item['remarks']) ? mb_substr((string)$item['remarks'], 0, 255) : null,
            ]);
        }
    }

    protected function syncEmployments(Applicant $applicant, array $employments): void
    {
        $applicant->employments()->delete();

        foreach ($employments as $item) {
            if (!is_array($item) || empty($item['company_name'])) {
                continue;
            }

            $rawDateStarted = $item['date_started'] ?? $item['date_from'] ?? null;
            $rawDateEnded   = $item['date_ended'] ?? $item['date_to'] ?? null;

            $dateStarted = $this->parseDate($rawDateStarted) ?? now()->format('Y-m-d');
            $dateEnded   = $this->parseDate($rawDateEnded);

            $isCurrent = isset($item['is_current'])
                ? filter_var($item['is_current'], FILTER_VALIDATE_BOOLEAN)
                : empty($dateEnded);

            ApplicantEmployment::create([
                'applicant_id'       => $applicant->id,
                'company_name'       => mb_substr((string)($item['company_name'] ?? ''), 0, 150),
                'position'           => mb_substr((string)($item['position'] ?? ''), 0, 100),
                'country'            => !empty($item['country']) ? mb_substr((string)$item['country'], 0, 100) : 'Philippines',
                'date_started'       => $dateStarted,
                'date_ended'         => $dateEnded,
                'is_current'         => $isCurrent ? 1 : 0,
                'salary_currency'    => !empty($item['salary_currency']) ? mb_substr((string)$item['salary_currency'], 0, 10) : 'PHP',
                'monthly_salary'     => !empty($item['monthly_salary']) && is_numeric($item['monthly_salary']) ? (float)$item['monthly_salary'] : null,
                'reason_for_leaving' => !empty($item['reason_for_leaving']) ? mb_substr((string)$item['reason_for_leaving'], 0, 255) : null,
            ]);
        }
    }

    protected function syncTattoos(Applicant $applicant, array $tattoos): void
    {
        $applicant->tattoos()->delete();

        foreach ($tattoos as $item) {
            if (!is_array($item)) {
                continue;
            }

            $location = trim((string)($item['location'] ?? $item['body_location'] ?? ''));
            if ($location === '') {
                continue;
            }

            ApplicantTattoo::create([
                'applicant_id' => $applicant->id,
                'location'     => mb_substr($location, 0, 100),
                'size'         => !empty($item['size']) ? mb_substr((string)$item['size'], 0, 50) : null,
                'description'  => !empty($item['description']) ? mb_substr((string)$item['description'], 0, 255) : null,
            ]);
        }
    }

    protected function syncJapanContacts(Applicant $applicant, array $contacts): void
    {
        $applicant->japanContacts()->delete();

        foreach ($contacts as $item) {
            if (!is_array($item) || empty($item['name'])) continue;

            ApplicantJapanContact::create([
                'applicant_id' => $applicant->id,
                'name'         => mb_substr((string)($item['name'] ?? ''), 0, 150),
                'relationship' => !empty($item['relationship']) ? mb_substr((string)$item['relationship'], 0, 100) : null,
                'phone'        => !empty($item['phone']) ? mb_substr((string)$item['phone'], 0, 50) : null,
                'address'      => !empty($item['address']) ? mb_substr((string)$item['address'], 0, 255) : null,
            ]);
        }
    }

    protected function parseDate(?string $value): ?string
    {
        if (empty($value)) return null;

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }
}