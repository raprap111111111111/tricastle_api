<?php

namespace App\Domain\ProfileUpdate\DTOs;

class SubmitProfileUpdateDTO
{
    public function __construct(
        public readonly int $applicantId,
        public readonly array $payload
    ) {}
}