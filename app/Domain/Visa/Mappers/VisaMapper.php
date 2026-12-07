<?php

namespace App\Domain\Visa\Mappers;

use App\Domain\Visa\DTOs\GenerateVisaDTO;
use App\Http\Requests\v1\Visa\BulkGenerateVisaRequest;
use App\Http\Requests\v1\Visa\GenerateVisaRequest;

class VisaMapper
{
    public static function fromGenerateVisaRequest(GenerateVisaRequest $request): GenerateVisaDTO
    {
        return new GenerateVisaDTO(
            coeNumber:             $request->validated('coe_number'),
            purposeOfVisit:        $request->validated('purpose_of_visit') ?? 'Technical Intern Training',
            lengthOfStay:          $request->validated('length_of_stay') ?? '12 months',
            arrivalDate:           $request->validated('arrival_date'),
            portOfEntry:           $request->validated('port_of_entry') ?? 'Narita',
            airlineName:           $request->validated('airline_name') ?? 'Philippine Airlines',
            hotelName:             $request->validated('hotel_name'),
            hotelTel:              $request->validated('hotel_tel'),
            hotelAddress:          $request->validated('hotel_address'),
            guarantorName:         $request->validated('guarantor_name'),
            guarantorTel:          $request->validated('guarantor_tel'),
            guarantorAddress:      $request->validated('guarantor_address'),
            guarantorDob:          $request->validated('guarantor_dob'),
            guarantorSex:          $request->validated('guarantor_sex'),
            guarantorRelationship: $request->validated('guarantor_relationship'),
            guarantorProfession:   $request->validated('guarantor_profession'),
            guarantorNationality:  $request->validated('guarantor_nationality'),
            crimeConvicted:        (bool) $request->validated('crime_convicted', false),
            imprisonedOneYear:     (bool) $request->validated('imprisoned_one_year', false),
            deportedFromJapan:     (bool) $request->validated('deported_from_japan', false),
            drugViolation:         (bool) $request->validated('drug_violation', false),
            prostitutionEngaged:   (bool) $request->validated('prostitution_engaged', false),
            humanTrafficking:      (bool) $request->validated('human_trafficking', false),
            crimeDetails:          $request->validated('crime_details'),
            applicationDate:       $request->validated('application_date') ?? now()->format('d/m/Y'),
            generatedBy:           $request->user()?->id,
        );
    }

    public static function fromBulkGenerateVisaRequest(BulkGenerateVisaRequest $request): GenerateVisaDTO
    {
        return new GenerateVisaDTO(
            coeNumber:             $request->validated('coe_number'),
            purposeOfVisit:        $request->validated('purpose_of_visit') ?? 'Technical Intern Training',
            lengthOfStay:          $request->validated('length_of_stay') ?? '12 months',
            arrivalDate:           $request->validated('arrival_date'),
            portOfEntry:           $request->validated('port_of_entry') ?? 'Narita',
            airlineName:           $request->validated('airline_name') ?? 'Philippine Airlines',
            hotelName:             $request->validated('hotel_name'),
            hotelTel:              $request->validated('hotel_tel'),
            hotelAddress:          $request->validated('hotel_address'),
            guarantorName:         $request->validated('guarantor_name'),
            guarantorTel:          $request->validated('guarantor_tel'),
            guarantorAddress:      $request->validated('guarantor_address'),
            guarantorDob:          $request->validated('guarantor_dob'),
            guarantorSex:          $request->validated('guarantor_sex'),
            guarantorRelationship: $request->validated('guarantor_relationship'),
            guarantorProfession:   $request->validated('guarantor_profession'),
            guarantorNationality:  $request->validated('guarantor_nationality'),
            crimeConvicted:        (bool) $request->validated('crime_convicted', false),
            imprisonedOneYear:     (bool) $request->validated('imprisoned_one_year', false),
            deportedFromJapan:     (bool) $request->validated('deported_from_japan', false),
            drugViolation:         (bool) $request->validated('drug_violation', false),
            prostitutionEngaged:   (bool) $request->validated('prostitution_engaged', false),
            humanTrafficking:      (bool) $request->validated('human_trafficking', false),
            crimeDetails:          $request->validated('crime_details'),
            applicationDate:       $request->validated('application_date') ?? now()->format('d/m/Y'),
            generatedBy:           $request->user()?->id,
        );
    }
}