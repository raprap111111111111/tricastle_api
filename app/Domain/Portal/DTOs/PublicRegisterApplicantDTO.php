<?php

namespace App\Domain\Portal\DTOs;

use App\Enums\CivilStatus;
use App\Http\Requests\v1\Portal\PublicRegisterApplicantRequest;
use Illuminate\Http\UploadedFile;

class PublicRegisterApplicantDTO
{
    public function __construct(
        // Core & Personal
        public string $firstName,
        public string $lastName,
        public string $dateOfBirth,
        public string $email,
        public string $password,
        public ?string $middleName = null,
        public ?string $suffix = null,
        public ?string $birthplace = null,
        public ?string $religion = null,
        public ?string $nationality = 'Filipino',
        public ?string $gender = null,
        public ?CivilStatus $civilStatus = null,
        public ?int $numberOfChildren = 0,
        public ?int $englishProficiencyPct = 0,
        public ?string $phone = null,
        public ?string $mobile = null,
        public ?string $facebookUrl = null,

        // Photo
        public ?UploadedFile $idPhoto = null,

        // Physical
        public ?float $heightCm = null,
        public ?float $weightKg = null,
        public ?string $dominantHand = null,
        public ?string $bloodType = null,

        // Lifestyle
        public ?bool $isSmoking = false,
        public ?string $smokingFrequency = null,
        public ?bool $isDrinkingAlcohol = false,
        public ?string $drinkingFrequency = null,

        // Address
        public ?string $currentAddress = null,
        public ?string $permanentAddress = null,
        public ?string $city = null,
        public ?string $province = null,
        public ?string $postalCode = null,

        // Passport & IDs
        public ?string $passportNumber = null,
        public ?string $passportExpiry = null,
        public ?string $passportIssueDate = null,
        public ?int $passportIssuingOfficeId = null,
        public ?string $sssNumber = null,
        public ?string $tinNumber = null,
        public ?string $philhealthNumber = null,
        public ?string $pagibigNumber = null,

        // AIS Header & Deployment
        public ?string $appliedPosition = null,
        public ?string $tradeTestTry = '1st',
        public ?string $tradeTestDate = null,
        public ?string $skillCategory = null,
        public ?string $tradeOrOccupation = null,
        public ?bool $understandsBasicEnglish = true,
        public ?string $jlptLevel = null,
        public ?bool $willingToBeDeployed = true,
        public ?bool $japanDeploymentReady = false,
        public ?string $preferredWorkLocation = null,
        public ?bool $previousJapanExperience = false,
        public ?int $yearsJapanExperience = 0,
        public ?bool $hasTitpCertificate = false,
        public ?string $titpOccupation = null,
        public ?bool $sswEligible = false,
        public ?float $expectedSalary = null,
        public ?string $expectedSalaryCurrency = 'JPY',

        // Family Background (AIS)
        public ?string $livingArrangement = null,
        public ?string $livingSituation = null,
        public ?int $birthOrder = null,
        public ?int $siblingsCount = null,
        public ?string $siblingsDescription = null,
        public ?string $fatherName = null,
        public ?string $fatherOccupation = null,
        public ?string $fatherContact = null,
        public ?string $motherName = null,
        public ?string $motherOccupation = null,
        public ?string $motherContact = null,
        public ?string $spouseName = null,
        public ?string $spouseOccupation = null,
        public ?string $spouseContact = null,
        public ?float $spouseSalary = null,
        public ?string $spouseSalaryUnit = null,

        // Emergency Contact
        public ?string $emergencyContactName = null,
        public ?string $emergencyContactRelationship = null,
        public ?string $emergencyContactPhone = null,
        public ?string $emergencyContactAddress = null,

        // Relational Data
        public array $educations = [],
        public array $employments = [],
        public ?array $lifestyle = null,
        public array $tattoos = [],
        public array $japanContacts = [],
        public array $guarantors = [],
    ) {}

    public static function fromRequest(PublicRegisterApplicantRequest $request): self
    {
        $v = $request->validated();

        $civilStatusEnum = null;
        if (!empty($v['civil_status'])) {
            $civilStatusEnum = $v['civil_status'] instanceof CivilStatus
                ? $v['civil_status']
                : CivilStatus::tryFrom((string) $v['civil_status']);
        }

        $guarantors = $request->input('guarantors');
        if (is_string($guarantors)) {
            $guarantors = json_decode($guarantors, true);
        }

        return new self(
            firstName: $v['first_name'],
            lastName: $v['last_name'],
            dateOfBirth: $v['date_of_birth'],
            email: $v['email'],
            password: $v['password'],
            middleName: $v['middle_name'] ?? null,
            suffix: $v['suffix'] ?? null,
            birthplace: $v['birthplace'] ?? null,
            religion: $v['religion'] ?? null,
            nationality: $v['nationality'] ?? 'Filipino',
            gender: $v['gender'] ?? null,
            civilStatus: $civilStatusEnum,
            numberOfChildren: isset($v['number_of_children']) ? (int) $v['number_of_children'] : 0,
            englishProficiencyPct: isset($v['english_proficiency_pct']) ? (int) $v['english_proficiency_pct'] : 0,
            phone: $v['phone'] ?? null,
            mobile: $v['mobile'] ?? null,
            facebookUrl: $v['facebook_url'] ?? null,

            idPhoto: $request->file('id_photo'),

            heightCm: isset($v['height_cm']) ? (float) $v['height_cm'] : null,
            weightKg: isset($v['weight_kg']) ? (float) $v['weight_kg'] : null,
            dominantHand: $v['dominant_hand'] ?? null,
            bloodType: $v['blood_type'] ?? null,

            isSmoking: (bool) ($v['is_smoking'] ?? false),
            smokingFrequency: $v['smoking_frequency'] ?? null,
            isDrinkingAlcohol: (bool) ($v['is_drinking_alcohol'] ?? false),
            drinkingFrequency: $v['drinking_frequency'] ?? null,

            currentAddress: $v['current_address'] ?? null,
            permanentAddress: $v['permanent_address'] ?? null,
            city: $v['city'] ?? null,
            province: $v['province'] ?? null,
            postalCode: $v['postal_code'] ?? null,

            passportNumber: $v['passport_number'] ?? null,
            passportExpiry: $v['passport_expiry'] ?? null,
            passportIssueDate: $v['passport_issue_date'] ?? null,
            passportIssuingOfficeId: isset($v['passport_issuing_office_id']) ? (int) $v['passport_issuing_office_id'] : null,
            sssNumber: $v['sss_number'] ?? null,
            tinNumber: $v['tin_number'] ?? null,
            philhealthNumber: $v['philhealth_number'] ?? null,
            pagibigNumber: $v['pagibig_number'] ?? null,

            appliedPosition: $v['applied_position'] ?? null,
            tradeTestTry: $v['trade_test_try'] ?? '1st',
            tradeTestDate: $v['trade_test_date'] ?? null,
            skillCategory: $v['skill_category'] ?? null,
            tradeOrOccupation: $v['trade_or_occupation'] ?? null,
            understandsBasicEnglish: $v['understands_basic_english'] ?? true,
            jlptLevel: $v['jlpt_level'] ?? null,
            willingToBeDeployed: $v['willing_to_be_deployed'] ?? true,
            japanDeploymentReady: $v['japan_deployment_ready'] ?? false,
            preferredWorkLocation: $v['preferred_work_location'] ?? null,
            previousJapanExperience: $v['previous_japan_experience'] ?? false,
            yearsJapanExperience: isset($v['years_japan_experience']) ? (int) $v['years_japan_experience'] : 0,
            hasTitpCertificate: $v['has_titp_certificate'] ?? false,
            titpOccupation: $v['titp_occupation'] ?? null,
            sswEligible: $v['ssw_eligible'] ?? false,
            expectedSalary: isset($v['expected_salary']) ? (float) $v['expected_salary'] : null,
            expectedSalaryCurrency: $v['expected_salary_currency'] ?? 'JPY',

            livingArrangement: $v['living_arrangement'] ?? null,
            livingSituation: $v['living_situation'] ?? null,
            birthOrder: isset($v['birth_order']) ? (int) $v['birth_order'] : null,
            siblingsCount: isset($v['number_of_siblings']) ? (int) $v['number_of_siblings'] : (isset($v['siblings_count']) ? (int) $v['siblings_count'] : null),
            siblingsDescription: $v['siblings_description'] ?? null,
            fatherName: $v['father_name'] ?? null,
            fatherOccupation: $v['father_occupation'] ?? null,
            fatherContact: $v['father_contact'] ?? null,
            motherName: $v['mother_name'] ?? null,
            motherOccupation: $v['mother_occupation'] ?? null,
            motherContact: $v['mother_contact'] ?? null,
            spouseName: $v['spouse_name'] ?? null,
            spouseOccupation: $v['spouse_occupation'] ?? null,
            spouseContact: $v['spouse_contact'] ?? null,
            spouseSalary: isset($v['spouse_salary']) ? (float) $v['spouse_salary'] : null,
            spouseSalaryUnit: $v['spouse_salary_unit'] ?? null,

            emergencyContactName: $v['emergency_contact_name'] ?? null,
            emergencyContactRelationship: $v['emergency_contact_relationship'] ?? null,
            emergencyContactPhone: $v['emergency_contact_phone'] ?? null,
            emergencyContactAddress: $v['emergency_contact_address'] ?? null,

            educations: $v['educations'] ?? [],
            employments: $v['employments'] ?? [],
            lifestyle: [
                'is_smoking'          => (bool) ($v['is_smoking'] ?? false),
                'smoking_frequency'   => $v['smoking_frequency'] ?? null,
                'is_drinking_alcohol' => (bool) ($v['is_drinking_alcohol'] ?? false),
                'drinking_frequency'  => $v['drinking_frequency'] ?? null,
            ],
            tattoos: $v['tattoos'] ?? [],
            japanContacts: $v['japan_contacts'] ?? [],
            guarantors: is_array($guarantors) ? $guarantors : [],
        );
    }
}