<?php

namespace App\Domain\Visa\DTOs;

final readonly class GenerateVisaDTO
{
    public function __construct(
        public ?string $coeNumber = null,
        public ?string $purposeOfVisit = null,
        public ?string $lengthOfStay = null,
        public ?string $arrivalDate = null,
        public ?string $portOfEntry = null,
        public ?string $airlineName = null,
        public ?string $hotelName = null,
        public ?string $hotelTel = null,
        public ?string $hotelAddress = null,

        // Guarantor in Japan overrides
        public ?string $guarantorName = null,
        public ?string $guarantorTel = null,
        public ?string $guarantorAddress = null,
        public ?string $guarantorDob = null,
        public ?string $guarantorSex = null,
        public ?string $guarantorRelationship = null,
        public ?string $guarantorProfession = null,
        public ?string $guarantorNationality = null,

        // Background Check Questions (1 to 6)
        public bool    $crimeConvicted = false,
        public bool    $imprisonedOneYear = false,
        public bool    $deportedFromJapan = false,
        public bool    $drugViolation = false,
        public bool    $prostitutionEngaged = false,
        public bool    $humanTrafficking = false,
        public ?string $crimeDetails = null,

        public ?string $applicationDate = null,
        public ?int    $generatedBy = null,
    ) {}
}