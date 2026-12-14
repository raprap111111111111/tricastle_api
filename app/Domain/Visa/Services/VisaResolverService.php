<?php

declare(strict_types=1);

namespace App\Domain\Visa\Services;

use App\Domain\Visa\DTOs\GenerateVisaDTO;
use App\Models\Applicant;
use App\Models\ApplicantInternship;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Str;

class VisaResolverService
{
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

    private function toTitleCase(?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return '';
        }

        $cleaned = (string) preg_replace('/\s+/', ' ', trim($value));
        $titled  = mb_convert_case($cleaned, MB_CASE_TITLE, 'UTF-8');

        $acronyms     = ['Dfa', 'Sss', 'Tin', 'Ncr', 'Poea', 'Dmw', 'Ii', 'Iii', 'Iv', 'Jr', 'Sr', 'Ph', 'Usa', 'Uk'];
        $replacements = ['DFA', 'SSS', 'TIN', 'NCR', 'POEA', 'DMW', 'II', 'III', 'IV', 'Jr.', 'Sr.', 'PH', 'USA', 'UK'];

        return (string) preg_replace_callback(
            '/\b(' . implode('|', $acronyms) . ')\b/i',
            static function ($m) use ($acronyms, $replacements) {
                $key = array_search(strtolower($m[0]), array_map('strtolower', $acronyms), true);
                return $key !== false ? $replacements[$key] : $m[0];
            },
            $titled
        );
    }

    private function formatContactNumber(?string $contact): string
    {
        if (! $contact) {
            return '';
        }

        $trimmed = trim($contact);
        $digits  = (string) preg_replace('/\D/', '', $trimmed);

        if (str_starts_with($digits, '63') && strlen($digits) === 12) {
            $digits = '0' . substr($digits, 2);
        }

        if (strlen($digits) === 11 && str_starts_with($digits, '09')) {
            return sprintf('%s-%s-%s', substr($digits, 0, 4), substr($digits, 4, 4), substr($digits, 8, 3));
        }

        if (strlen($digits) === 10 && str_starts_with($digits, '0')) {
            return sprintf('%s-%s-%s', substr($digits, 0, 3), substr($digits, 3, 3), substr($digits, 6, 4));
        }

        if (strlen($digits) === 7) {
            return sprintf('%s-%s', substr($digits, 0, 3), substr($digits, 3, 4));
        }

        return $trimmed;
    }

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
        $lastName   = $this->toTitleCase($this->pick($applicant, ['last_name', 'surname', 'lastname', 'family_name']) ?? '');
        $firstName  = $this->toTitleCase($this->pick($applicant, ['first_name', 'firstname', 'given_name', 'given_names']) ?? '');
        $middleName = $this->toTitleCase($this->pick($applicant, ['middle_name', 'middlename']) ?? '');
        $givenNames = trim("{$firstName} {$middleName}");

        // 2. Date of birth (DD/MM/YYYY)
        // 2. Date of birth (DD/MM/YYYY)
        $rawBirthDate = $this->pick($applicant, [
            'date_of_birth',
            'birth_date',
            'birthdate',
            'dob',
            'bdate',
            'birthday',
            'birth_day',
        ]);
        $birthDate = $this->formatDate($rawBirthDate);

        // 3. Resolve Complete Residential Address (Street/Barangay, City, Province, Philippines)
        $rawCurrent = trim((string) ($dto?->hotel_address ?? $this->pick($applicant, [
            'current_address',
            'address',
            'present_address',
            'permanent_address',
            'residential_address',
            'street_address',
            'home_address',
            'full_address',
            'address_1',
            'street',
        ]) ?? ''));

        $barangay = trim((string) ($this->pick($applicant, ['barangay', 'brgy', 'village', 'subdivision_name']) ?? ''));
        $appCity  = trim((string) ($this->pick($applicant, ['city', 'municipality', 'address_city', 'town']) ?? ''));
        $appProv  = trim((string) ($this->pick($applicant, ['province', 'address_province', 'state']) ?? ''));

        $addressParts = [];
        if ($rawCurrent !== '') {
            $addressParts[] = rtrim($rawCurrent, ',');
        }
        if ($barangay !== '' && ! Str::contains(strtolower($rawCurrent), strtolower($barangay))) {
            $addressParts[] = $barangay;
        }
        if ($appCity !== '' && ! Str::contains(strtolower($rawCurrent), strtolower($appCity))) {
            $addressParts[] = $appCity;
        }
        if ($appProv !== '' && ! Str::contains(strtolower($rawCurrent), strtolower($appProv))) {
            $addressParts[] = $appProv;
        }

        $combined = implode(', ', $addressParts);
        if ($combined !== '' && ! Str::contains(strtolower($combined), 'philippines')) {
            $addressParts[] = 'Philippines';
        }

        $address = $this->toTitleCase(implode(', ', $addressParts));

        // 4. Place of birth (City, Province, Country)
        $rawBirthPlace = trim((string) ($this->pick($applicant, [
            'birthplace',
            'place_of_birth',
            'birth_place',
            'pob',
            'birth_city',
            'city_of_birth',
        ]) ?? ''));

        $city     = '';
        $province = '';
        $country  = 'Philippines';

        if ($rawBirthPlace !== '' && strcasecmp($rawBirthPlace, 'Philippines') !== 0) {
            $parts = array_values(array_filter(array_map('trim', explode(',', $rawBirthPlace))));
            if (count($parts) >= 3) {
                $city     = $this->toTitleCase($parts[0]);
                $province = $this->toTitleCase($parts[1]);
                $country  = $this->toTitleCase($parts[2]);
            } elseif (count($parts) === 2) {
                $city = $this->toTitleCase($parts[0]);
                if (strcasecmp($parts[1], 'Philippines') === 0) {
                    $province = $this->toTitleCase($this->pick($applicant, ['province', 'address_province', 'state']) ?? '');
                } else {
                    $province = $this->toTitleCase($parts[1]);
                }
            } else {
                $city     = $this->toTitleCase($parts[0]);
                $province = $this->toTitleCase($this->pick($applicant, ['province', 'address_province', 'state']) ?? '');
            }
        } else {
            // Fallback to applicant city & province fields
            $city     = $this->toTitleCase($this->pick($applicant, ['city', 'municipality', 'address_city', 'town']) ?? '');
            $province = $this->toTitleCase($this->pick($applicant, ['province', 'address_province', 'state']) ?? '');
        }

        // If city/province are still blank, extract from address
        if ($city === '' && $rawCurrent !== '') {
            $addrParts = array_values(array_filter(array_map('trim', explode(',', $rawCurrent))));
            if (count($addrParts) >= 2) {
                $city     = $this->toTitleCase($addrParts[count($addrParts) - 2]);
                $province = $this->toTitleCase($addrParts[count($addrParts) - 1]);
            }
        }

        // 4. Gender (Sex) Checkboxes
        $rawGender = strtolower(trim(
            $dto?->gender
                ?? $this->pick($applicant, ['gender', 'sex'])
                ?? ''
        ));
        $isFemale = Str::startsWith($rawGender, 'f') || in_array($rawGender, ['female', 'f', '2', 'woman'], true);
        $isMale   = ! $isFemale && (Str::startsWith($rawGender, 'm') || in_array($rawGender, ['male', 'm', '1', 'man'], true));

        $checkMale   = $isMale   ? '☒' : '☐';
        $checkFemale = $isFemale ? '☒' : '☐';

        // 6. Marital Status Checkboxes -> '☒' for selected, '☐' for unselected
        $rawStatus  = strtolower(trim($this->pick($applicant, ['civil_status', 'marital_status']) ?? 'single'));
        $isSingle   = Str::contains($rawStatus, ['single', 'unmarried']);
        $isMarried  = Str::contains($rawStatus, ['married']);
        $isWidowed  = Str::contains($rawStatus, ['widow', 'widowed']);
        $isDivorced = Str::contains($rawStatus, ['divorce', 'divorced', 'separated', 'annulled']);

        $msSingle   = $isSingle   ? '☒' : '☐';
        $msMarried  = $isMarried  ? '☒' : '☐';
        $msWidowed  = $isWidowed  ? '☒' : '☐';
        $msDivorced = $isDivorced ? '☒' : '☐';

        // 7. Nationality
        $nationality = $this->toTitleCase($this->pick($applicant, ['nationality', 'citizenship']) ?? 'Filipino');

        // 8. Passport Details
        $passport = $applicant->passport
            ?? $applicant->passportInformation
            ?? $applicant->passport_information
            ?? $applicant->latestPassport
            ?? null;

        $passportNumber = strtoupper(trim(
            $this->pick($passport, ['passport_number', 'passport_no', 'number', 'document_no'])
                ?? $this->pick($applicant, ['passport_number', 'passport_no', 'id_number'])
                ?? ''
        ));

        if (! $applicant->relationLoaded('passportIssuingOffice') && ! empty($applicant->passport_issuing_office_id)) {
            $applicant->load('passportIssuingOffice');
        }

        if (! $applicant->relationLoaded('passportIssuingOffice') && ! empty($applicant->passport_issuing_office_id)) {
            $applicant->load('passportIssuingOffice');
        }

        $officeModel = $applicant->passportIssuingOffice ?? $applicant->passportOffice ?? null;

        // Extract only the city from PassportIssuingOffice model
        $officeCity = trim((string) (
            $officeModel?->city
            ?? $officeModel?->name
            ?? $officeModel?->office_name
            ?? ''
        ));
        $officeCity = trim((string) preg_replace('/^DFA\s+/i', '', $officeCity));

        $rawPlaceOfIssue = $dto?->place_of_issue
            ?? (! empty($officeCity) ? $officeCity : null)
            ?? $this->pick($passport, ['place_of_issue', 'issuing_office', 'issue_place', 'city', 'office'])
            ?? $this->pick($applicant, ['passport_issue_place', 'passport_place_of_issue', 'passport_issuing_office', 'city'])
            ?? 'Bacolod';

        $placeOfIssue = $this->toTitleCase(trim((string) preg_replace('/^DFA\s+/i', '', (string) $rawPlaceOfIssue)));

        // Issuing authority is strictly DFA
        $issuingAuthority = 'DFA';

        $rawIssueDate = $this->pick($passport, ['date_of_issue', 'issue_date', 'issued_date', 'date_issued', 'issued_at'])
            ?? $this->pick($applicant, ['passport_issue_date', 'passport_date_of_issue', 'passport_date_issued', 'passport_issued_date']);
        $dateIssue = $this->formatDate($rawIssueDate);

        $rawExpiryDate = $this->pick($passport, ['date_of_expiry', 'expiry_date', 'expiration_date', 'date_expired', 'expires_at', 'valid_until'])
            ?? $this->pick($applicant, ['passport_expiry_date', 'passport_date_of_expiry', 'passport_expiration_date', 'passport_expiry']);
        $dateExpiry = $this->formatDate($rawExpiryDate);

        // 9. Port of Entry
        $rawPort = $dto?->port_of_entry
            ?? $dto?->portOfEntry
            ?? (is_array($dto?->customFields ?? null) ? ($dto->customFields['port_of_entry'] ?? null) : null)
            ?? 'Narita';
        $portOfEntry = $this->toTitleCase(trim((string) $rawPort));
        if ($portOfEntry === '') {
            $portOfEntry = 'Narita';
        }

        // 10. Arrival Date
        $rawArrival = $dto?->arrival_date
            ?? $dto?->arrivalDate
            ?? (is_array($dto?->customFields ?? null) ? ($dto->customFields['arrival_date'] ?? null) : null)
            ?? '';
        $dateArrival = ! empty($rawArrival) ? $this->formatDate($rawArrival) : '';

        // 11. Contact Number
        $rawContact = $dto?->hotel_tel
            ?? $this->pick($applicant, ['mobile', 'phone', 'contact_number', 'emergency_contact_phone', 'mobile_no', 'tel_no'])
            ?? '';
        $contactNumber = $this->formatContactNumber((string) $rawContact);

        return [
            // Names
            'L_NAME'                   => $lastName,
            'L _ N A M E'              => $lastName,
            'M_NAME'                   => $givenNames,
            'M _ NAME'                 => $givenNames,
            'GIVEN_NAME'               => $givenNames,

            // Birth Date
            'BIRTHDATE'                => $birthDate,
            'DATE_OF_BIRTH'            => $birthDate,
            'DOB'                      => $birthDate,

            // Birth Place
            'CITY'                     => $city,
            'PROVINCE'                 => $province,
            'COUNTRY'                  => $country,
            'P_BIRTHDATE'              => $city,
            'P_CITY'                   => $city,
            'P_PROVINCE'               => $province,

            // Sex Checkboxes
            'SEXM'                     => $checkMale,
            'SEXF'                     => $checkFemale,
            'SEX_M'                    => $checkMale,
            'SEX_F'                    => $checkFemale,
            'M'                        => $checkMale,
            'F'                        => $checkFemale,

            // Marital Status Checkboxes
            'MSSINGLE'                 => $msSingle,
            'MSMARRIED'                => $msMarried,
            'MSWIDOWED'                => $msWidowed,
            'MSDIVORCED'               => $msDivorced,
            'MS_SINGLE'                => $msSingle,
            'MS_MARRIED'               => $msMarried,
            'MS_WIDOWED'               => $msWidowed,
            'MS_DIVORCED'              => $msDivorced,
            'S'                        => $msSingle,
            'MD'                       => $msMarried,
            'WD'                       => $msWidowed,
            'D'                        => $msDivorced,

            // Nationality
            'NATIONALITY'              => $nationality,

            // Passport Details
            'PASSPORT_NUMBER'          => $passportNumber,
            'PASSPORT _ NUMBER'        => $passportNumber,
            'PASSPORT_NO'              => $passportNumber,
            'PASSPORT_ISSUING_OFFICES' => $placeOfIssue,
            'PASSPORT_ISSUING_OFFICE'  => $placeOfIssue,
            'PLACE_ISSUE'              => $placeOfIssue,
            'PLACE ISSUE'              => $placeOfIssue,
            'PLACE_OF_ISSUE'           => $placeOfIssue,
            'ISSUING'                  => $issuingAuthority,
            'DATE_ISSUE'               => $dateIssue,
            'DATE ISSUE'               => $dateIssue,
            'DATE_EXPIRY'              => $dateExpiry,
            'DATE EXPIRY'              => $dateExpiry,

            // Port & Arrival
            'PORT'                     => $portOfEntry,
            'PORT_OF_ENTRY'            => $portOfEntry,
            'DATE_ARRIVAL'             => $dateArrival,
            'ARRIVAL_DATE'             => $dateArrival,

            // Address & Contact
            'ADDRESS'                  => $address,
            'CURRENT_ADDRESS'          => $address,
            'RESIDENTIAL_ADDRESS'      => $address,
            'CONTACT_N'                => $contactNumber,
            'CONTACT_NO'               => $contactNumber,
            'MOBILE_NO'                => $contactNumber,
            'PHONE'                    => $contactNumber,
        ];
    }
}
