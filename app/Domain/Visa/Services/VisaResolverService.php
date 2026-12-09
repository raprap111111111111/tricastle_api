<?php

namespace App\Domain\Visa\Services;

use App\Domain\Visa\DTOs\GenerateVisaDTO;
use App\Models\Applicant;
use App\Models\ApplicantInternship;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Str;

class VisaResolverService
{
    /**
     * Safely convert any value (including Enums and Dates) into a string.
     */
    private function stringify(mixed $val): string
    {
        if ($val === null) {
            return '';
        }

        if ($val instanceof \BackedEnum) {
            return (string) $val->value;
        }

        if ($val instanceof \UnitEnum) {
            return (string) $val->name;
        }

        if ($val instanceof DateTimeInterface) {
            return $val->format('Y-m-d H:i:s');
        }

        if (is_array($val) || (is_object($val) && ! method_exists($val, '__toString'))) {
            return '';
        }

        return (string) $val;
    }

    /**
     * Pick the first non-empty attribute from a model across candidate names.
     */
    private function pick(?object $model, array $candidates): ?string
    {
        if (! $model) {
            return null;
        }

        foreach ($candidates as $candidate) {
            try {
                $val = $model->{$candidate} ?? null;
            } catch (\Throwable) {
                continue;
            }

            $str = $this->stringify($val);
            if (trim($str) !== '') {
                return $str;
            }
        }

        return null;
    }

    /**
     * Safely format any date value into DD/MM/YYYY.
     */
    private function formatDate(mixed $value): string
    {
        if (empty($value)) {
            return '';
        }

        try {
            if ($value instanceof DateTimeInterface) {
                return $value->format('d/m/Y');
            }

            $str = $this->stringify($value);
            if (trim($str) === '') {
                return '';
            }

            return Carbon::parse($str)->format('d/m/Y');
        } catch (\Throwable) {
            return (string) $value;
        }
    }

    /**
     * Resolve applicant variables from Applicant, ApplicantInternship, or ID.
     */
    public function resolve(Applicant|ApplicantInternship|int $target, ?GenerateVisaDTO $dto = null): array
    {
        if ($target instanceof Applicant) {
            $applicant = $target;
        } elseif ($target instanceof ApplicantInternship) {
            $applicant = $target->applicant ?? Applicant::find($target->applicant_id);
        } else {
            $applicant = Applicant::find($target);
        }

        if (! $applicant) {
            return [];
        }

        // 1. Names
        $lastName   = Str::upper($this->pick($applicant, ['last_name', 'surname', 'lastname', 'family_name']) ?? '');
        $firstName  = Str::upper($this->pick($applicant, ['first_name', 'firstname', 'given_name', 'given_names']) ?? '');
        $middleName = Str::upper($this->pick($applicant, ['middle_name', 'middlename']) ?? '');
        $givenNames = trim("{$firstName} {$middleName}");

        // 2. Date of birth
        $rawBirthDate = $this->pick($applicant, [
            'date_of_birth', 'birth_date', 'birthdate', 'dob', 'bdate', 'birthday', 'birth_day',
        ]);
        $birthDate = $this->formatDate($rawBirthDate);

        // 3. Place of birth (City, Province, Country)
        $rawBirthPlace = trim($this->pick($applicant, ['place_of_birth', 'birth_place', 'birthplace', 'pob']) ?? '');

        $city = '';
        $province = '';
        $country = 'PHILIPPINES';

        if (! empty($rawBirthPlace)) {
            $parts = array_values(array_filter(array_map('trim', explode(',', $rawBirthPlace))));
            if (count($parts) >= 2) {
                $city = Str::upper($parts[0]);
                $province = Str::upper($parts[1]);
                if (isset($parts[2]) && ! empty($parts[2])) {
                    $country = Str::upper($parts[2]);
                }
            } else {
                $city = Str::upper($parts[0] ?? '');
                $province = Str::upper($this->pick($applicant, ['province', 'address_province', 'state']) ?? '');
            }
        } else {
            $city = Str::upper($this->pick($applicant, ['city', 'municipality', 'address_city', 'town']) ?? '');
            $province = Str::upper($this->pick($applicant, ['province', 'address_province', 'state']) ?? '');
        }

        // 4. Gender (Sex) Checkboxes
        $rawGender = strtolower(trim(
            $dto?->gender
            ?? $this->pick($applicant, ['gender', 'sex'])
            ?? ''
        ));
        
        $isFemale = Str::startsWith($rawGender, 'f') || in_array($rawGender, ['female', 'f', '2', 'woman'], true);
        $isMale   = ! $isFemale && (Str::startsWith($rawGender, 'm') || in_array($rawGender, ['male', 'm', '1', 'man'], true));

        $checkMale   = $isMale ? '☒' : '☐';
        $checkFemale = $isFemale ? '☒' : '☐';

        // 5. Civil / Marital Status Checkboxes
        $rawStatus  = strtolower(trim($this->pick($applicant, ['civil_status', 'marital_status']) ?? 'single'));
        $isSingle   = Str::contains($rawStatus, ['single', 'unmarried']);
        $isMarried  = Str::contains($rawStatus, ['married']);
        $isWidowed  = Str::contains($rawStatus, ['widow', 'widowed']);
        $isDivorced = Str::contains($rawStatus, ['divorce', 'divorced', 'separated', 'annulled']);

        $msSingle   = $isSingle ? '☒' : '☐';
        $msMarried  = $isMarried ? '☒' : '☐';
        $msWidowed  = $isWidowed ? '☒' : '☐';
        $msDivorced = $isDivorced ? '☒' : '☐';

        // 6. Nationality
        $nationality = Str::upper($this->pick($applicant, ['nationality', 'citizenship']) ?? 'FILIPINO');

        // 7. Passport Details
        $passport = $applicant->passport
            ?? $applicant->passportInformation
            ?? $applicant->passport_information
            ?? $applicant->latestPassport
            ?? null;

        $passportNumber = Str::upper(
            $this->pick($passport, ['passport_number', 'passport_no', 'number', 'document_no'])
            ?? $this->pick($applicant, ['passport_number', 'passport_no', 'id_number'])
            ?? ''
        );

        $officeModel = $applicant->passportIssuingOffice ?? $applicant->passportOffice ?? null;
        $officeName  = $officeModel ? ($officeModel->name ?? $officeModel->office_name ?? '') : '';

        $placeOfIssue = Str::upper(
            $dto?->place_of_issue
            ?? $this->pick($passport, ['place_of_issue', 'issuing_office', 'issue_place', 'office'])
            ?? (! empty($officeName) ? $officeName : null)
            ?? $this->pick($applicant, ['passport_issue_place', 'passport_place_of_issue', 'passport_issuing_office'])
            ?? 'DFA BACOLOD'
        );

        // Issuing authority (Default to 'DFA')
        $issuingAuthority = Str::upper(
            $dto?->issuing_authority
            ?? $this->pick($passport, ['issuing_authority', 'authority', 'issued_by'])
            ?? $this->pick($applicant, ['passport_issuing_authority', 'issuing_authority'])
            ?? 'DFA'
        );

        $rawIssueDate = $this->pick($passport, ['date_of_issue', 'issue_date', 'issued_date', 'date_issued', 'issued_at'])
            ?? $this->pick($applicant, ['passport_issue_date', 'passport_date_of_issue', 'passport_date_issued']);
        $dateIssue = $this->formatDate($rawIssueDate);

        $rawExpiryDate = $this->pick($passport, ['date_of_expiry', 'expiry_date', 'expiration_date', 'date_expired', 'expires_at', 'valid_until'])
            ?? $this->pick($applicant, ['passport_expiry_date', 'passport_date_of_expiry', 'passport_expiration_date', 'passport_expiry']);
        $dateExpiry = $this->formatDate($rawExpiryDate);

        // 8. Port of Entry into Japan (Default: Narita)
        $rawPort = $dto?->port_of_entry
            ?? $dto?->portOfEntry
            ?? (is_array($dto?->customFields ?? null) ? ($dto->customFields['port_of_entry'] ?? null) : null)
            ?? 'Narita';
        $portOfEntry = trim((string) $rawPort);
        if ($portOfEntry === '') {
            $portOfEntry = 'Narita';
        }

        // 9. Date of arrival in Japan (Nullable)
        $rawArrival = $dto?->arrival_date
            ?? $dto?->arrivalDate
            ?? (is_array($dto?->customFields ?? null) ? ($dto->customFields['arrival_date'] ?? null) : null)
            ?? '';
        $dateArrival = ! empty($rawArrival) ? $this->formatDate($rawArrival) : '';

        // 10. Residential Address
        $rawAddress = $dto?->hotel_address
            ?? $this->pick($applicant, ['current_address', 'permanent_address', 'address'])
            ?? '';
        $address = Str::upper(trim((string) $rawAddress));

        // 11. Contact Number (Mobile / Tel)
        $rawContact = $dto?->hotel_tel
            ?? $this->pick($applicant, ['mobile', 'phone', 'contact_number', 'emergency_contact_phone'])
            ?? '';
        $contactNumber = trim((string) $rawContact);

        return [
            // Names
            'L_NAME'                   => $lastName,
            'L _ N A M E'              => $lastName,
            'M_NAME'                   => $givenNames,
            'M _ NAME'                 => $givenNames,
            'GIVEN_NAME'               => $givenNames,

            // Date of birth
            'BIRTHDATE'                => $birthDate,
            'DATE_OF_BIRTH'            => $birthDate,
            'DOB'                      => $birthDate,

            // Birthplace
            'CITY'                     => $city,
            'PROVINCE'                 => $province,
            'COUNTRY'                  => $country,
            'P_BIRTHDATE'              => $city,
            'P_CITY'                   => $city,
            'P_PROVINCE'               => $province,

            // Sex Checkboxes
            'SEX_M'                    => $checkMale,
            'SEX_F'                    => $checkFemale,
            'm'                        => $checkMale,
            'f'                        => $checkFemale,

            // Marital Status Checkboxes
            'MS_SINGLE'                => $msSingle,
            'MS_MARRIED'               => $msMarried,
            'MS_WIDOWED'               => $msWidowed,
            'MS_DIVORCED'              => $msDivorced,
            'ms_s'                     => $msSingle,
            'ms_m'                     => $msMarried,
            'ms_w'                     => $msWidowed,
            'ms_d'                     => $msDivorced,

            // Nationality
            'NATIONALITY'              => $nationality,

            // Passport Details
            'PASSPORT_NUMBER'          => $passportNumber,
            'PASSPORT _ NUMBER'        => $passportNumber,
            'PASSPORT_NO'              => $passportNumber,
            'PASSPORT_ISSUING_OFFICES' => $placeOfIssue,
            'PASSPORT_ISSUING_OFFICE'  => $placeOfIssue,
            'ISSUING'                  => $issuingAuthority,
            'DATE_ISSUE'               => $dateIssue,
            'DATE ISSUE'               => $dateIssue,
            'DATE_EXPIRY'              => $dateExpiry,
            'DATE EXPIRY'              => $dateExpiry,

            // Japan Arrival & Port
            'PORT'                     => $portOfEntry,
            'PORT_OF_ENTRY'            => $portOfEntry,
            'DATE_ARRIVAL'             => $dateArrival,
            'ARRIVAL_DATE'             => $dateArrival,

            // Residential Address & Contact
            'ADDRESS'                  => $address,
            'CURRENT_ADDRESS'          => $address,
            'CONTACT_N'                => $contactNumber,
            'CONTACT_NO'               => $contactNumber,
            'MOBILE_NO'                => $contactNumber,
            'PHONE'                    => $contactNumber,
        ];
    }
}