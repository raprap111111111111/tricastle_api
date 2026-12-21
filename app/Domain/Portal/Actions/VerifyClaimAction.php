<?php

namespace App\Domain\Portal\Actions;

use App\Domain\Portal\DTOs\VerifyClaimDTO;
use App\Models\Applicant;
use App\Models\ApplicantPortalAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class VerifyClaimAction
{
    public function execute(VerifyClaimDTO $dto): ?array
    {
        // 1. Collect all name inputs & date of birth
        $inputs = array_filter([
            $dto->firstName ?? '',
            $dto->middleName ?? '',
            $dto->lastName ?? '',
            $dto->dateOfBirth ?? '',
        ]);

        $dobInput = null;
        $nameTokens = [];

        foreach ($inputs as $input) {
            $str = trim((string) $input);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str) || preg_match('/^\d{4}\/\d{2}\/\d{2}$/', $str)) {
                $dobInput = str_replace('/', '-', $str);
            } else if ($str !== '') {
                $words = preg_split('/\s+/', strtolower($str));
                foreach ($words as $w) {
                    $clean = preg_replace('/[^a-z0-9]/', '', $w);
                    if ($clean !== '') {
                        $nameTokens[] = $clean;
                    }
                }
            }
        }

        if (!$dobInput && !empty($dto->dateOfBirth)) {
            try {
                $dobInput = Carbon::parse($dto->dateOfBirth)->format('Y-m-d');
            } catch (\Throwable $e) {
                $dobInput = substr((string) $dto->dateOfBirth, 0, 10);
            }
        }

        if (empty($nameTokens) || empty($dobInput)) {
            return null;
        }

        // 2. Fetch candidates matching DOB or Name tokens
        $query = Applicant::query()
            ->withoutGlobalScopes()
            ->with(['applicantBatches.batch']);

        $query->where(function ($q) use ($dobInput, $nameTokens) {
            $q->whereDate('date_of_birth', $dobInput)
                ->orWhere('date_of_birth', 'LIKE', "{$dobInput}%");

            foreach ($nameTokens as $token) {
                if (strlen($token) >= 3) {
                    $q->orWhereRaw("LOWER(last_name) LIKE ?", ["%{$token}%"])
                        ->orWhereRaw("LOWER(first_name) LIKE ?", ["%{$token}%"]);
                }
            }
        });

        $candidates = $query->get();

        if ($candidates->isEmpty()) {
            $candidates = Applicant::query()
                ->withoutGlobalScopes()
                ->with(['applicantBatches.batch'])
                ->get();
        }

        // 3. Score candidates by matching DOB, Batch Number, and Name tokens
        $matchedApplicant = null;

        foreach ($candidates as $applicant) {
            // Check DOB
            $dbDob = null;
            if ($applicant->date_of_birth) {
                try {
                    $dbDob = Carbon::parse($applicant->date_of_birth)->format('Y-m-d');
                } catch (\Throwable $e) {
                    $dbDob = substr((string) $applicant->date_of_birth, 0, 10);
                }
            }

            if ($dbDob !== $dobInput) {
                continue;
            }

            // Check Batch Number strictly if provided by user
            if (!empty($dto->batchNumber)) {
                $targetBatchNumber = (string) $dto->batchNumber;

                $batchMatches = $applicant->applicantBatches->contains(function ($ab) use ($targetBatchNumber) {
                    $batch = $ab->batch;
                    if (!$batch) {
                        return false;
                    }

                    // Direct match on batch_number / batch_no column
                    $dbBatchNum = preg_replace('/\D/', '', (string) ($batch->batch_number ?? $batch->batch_no ?? ''));
                    if ($dbBatchNum !== '' && $dbBatchNum === $targetBatchNumber) {
                        return true;
                    }

                    // Extract numbers from batch name (e.g. "Batch 47" -> "47")
                    $digitsFromName = preg_replace('/\D/', '', (string) ($batch->name ?? $batch->batch_name ?? ''));
                    return $digitsFromName !== '' && $digitsFromName === $targetBatchNumber;
                });

                if (!$batchMatches) {
                    continue; // Skip candidate if batch number does not match
                }
            }

            // Combine all DB names into one master string
            $dbFullName = Str::of(
                ($applicant->first_name ?? '') . ' ' .
                ($applicant->middle_name ?? '') . ' ' .
                ($applicant->last_name ?? '')
            )
                ->lower()
                ->replaceMatches('/[^a-z0-9]/', '')
                ->toString();

            // Check if EVERY token typed by user exists in dbFullName
            $allTokensMatch = true;
            foreach ($nameTokens as $token) {
                if (!str_contains($dbFullName, $token)) {
                    $allTokensMatch = false;
                    break;
                }
            }

            if ($allTokensMatch) {
                $matchedApplicant = $applicant;
                break;
            }
        }

        if (!$matchedApplicant) {
            return null;
        }

        $hasAccount = ApplicantPortalAccount::where('applicant_id', $matchedApplicant->id)
            ->whereNotNull('password')
            ->where('password', '!=', '')
            ->exists();

        return [
            'applicant_id' => $matchedApplicant->id,
            'has_account'  => $hasAccount,
        ];
    }
}