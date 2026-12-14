<?php

namespace App\Domain\Internship\DTOs;

final readonly class CreateInternshipDTO
{
    public function __construct(
        public int     $applicantId,
        public ?int    $batchId = null,
        public ?int    $internshipProgramId = null,
        public string  $programType = 'titp',
        public ?int    $dispatchingCompanyId = null,
        public ?int    $acceptingCompanyId = null,
        public ?int    $receivingCompanyId = null,
        public ?string $jobDescription = null,
        public ?string $portOfEntry = null,
        public ?string $arrivalDate = null,
        public ?string $placeOfInternship = null,
        public ?string $municipality = null,
        public ?string $agreementDate = null,
        public ?string $contractStart = null,
        public ?string $contractEnd = null,
        public ?int    $contractYears = null,
        public ?int    $stipendAmount = null,
        public ?int    $mealAllowanceAmount = null,
        public ?string $workDays = null,
        public ?string $dayOff = null,
        public ?string $timeStart = null,
        public ?string $timeEnd = null,
        public ?string $lunchBreak = null,
        // 🎯 PASSPORT PROPERTIES ADDED HERE:
        public ?string $passportNumber = null,
        public ?int    $passportIssuingOfficeId = null,
        public ?string $passportIssueDate = null,
        public ?string $passportExpiry = null,
        public ?array  $guarantors = null,
        public ?int    $createdBy = null,
    ) {}
}