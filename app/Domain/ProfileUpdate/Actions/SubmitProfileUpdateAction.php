<?php

namespace App\Domain\ProfileUpdate\Actions;

use App\Models\ApplicantProfileUpdate;
use App\Domain\ProfileUpdate\DTOs\SubmitProfileUpdateDTO;
use Illuminate\Validation\ValidationException;

class SubmitProfileUpdateAction
{
    public function execute(SubmitProfileUpdateDTO $dto): ApplicantProfileUpdate
    {
        $hasPending = ApplicantProfileUpdate::where('applicant_id', $dto->applicantId)
            ->where('status', 'pending')
            ->exists();

        if ($hasPending) {
            throw ValidationException::withMessages([
                'general' => 'You already have a pending profile update under review by staff.',
            ]);
        }

        // Recursively convert empty strings to null, preserving booleans, 0, and arrays
        $normalize = function ($data) use (&$normalize) {
            if (!is_array($data)) {
                return $data === '' ? null : $data;
            }
            $cleaned = [];
            foreach ($data as $key => $val) {
                $cleaned[$key] = $normalize($val);
            }
            return $cleaned;
        };

        $cleanedPayload = $normalize($dto->payload);

        return ApplicantProfileUpdate::create([
            'applicant_id'     => $dto->applicantId,
            'proposed_payload' => $cleanedPayload,
            'status'           => 'pending',
        ]);
    }
}