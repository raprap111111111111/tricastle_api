<?php

namespace App\Domain\Portal\DTOs;

readonly class VerifyClaimDTO
{
    public string $firstName;
    public string $lastName;
    public string $dateOfBirth;
    public ?string $middleName;
    public ?string $batchNumber;

    public function __construct(
        string $firstName,
        string $lastName,
        string $dateOfBirth,
        ?string $middleName = null,
        ?string $batchNumber = null,
        ?string $email = null,
        ?string $password = null
    ) {
        $this->firstName   = trim($firstName);
        $this->lastName    = trim($lastName);
        $this->dateOfBirth = trim($dateOfBirth);
        $this->middleName  = $middleName ? trim($middleName) : null;
        $this->batchNumber = ($batchNumber !== null && $batchNumber !== '') ? preg_replace('/\D/', '', $batchNumber) : null;
    }
}