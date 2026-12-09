<?php

namespace App\Domain\Visa\Actions;

use App\Domain\Visa\DTOs\GenerateVisaDTO;
use App\Domain\Visa\Services\VisaGeneratorService;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\ApplicantInternship;
use App\Models\InternshipDocument;

class GenerateVisaApplicationAction
{
    public function __construct(
        private readonly VisaGeneratorService $generator
    ) {}

    /**
     * Execute the Japan Visa Application generation
     */
    public function execute(
        Applicant|ApplicantInternship|int $target,
        ?GenerateVisaDTO $dto = null
    ): InternshipDocument|ApplicantDocument {
        return $this->generator->generate($target, $dto);
    }
}