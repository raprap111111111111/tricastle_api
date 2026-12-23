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
        // 1. Collect and sanitize all name tokens & date of birth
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

        // 2. Fetch candidates matching DOB AND Name tokens
        $query = Applicant::query()
            ->withoutGlobalScopes()
            ->with(['applicantBatches.batch'])
            ->withCount('applicantBatches')
            // Prioritize records that actually HAVE a batch, and newest IDs first
            ->orderByDesc('applicant_batches_count')
            ->orderByDesc('id');

        // Match Date of Birth
        $query->where(function ($q) use ($dobInput) {
            $q->whereDate('date_of_birth', $dobInput)
              ->orWhere('date_of_birth', 'LIKE', "{$dobInput}%");
        });

        // Match Names
        $query->where(function ($q) use ($nameTokens) {
            foreach ($nameTokens as $token) {
                if (strlen($token) >= 2) {
                    $q->orWhereRaw("LOWER(last_name) LIKE ?", ["%{$token}%"])
                      ->orWhereRaw("LOWER(first_name) LIKE ?", ["%{$token}%"])
                      ->orWhereRaw("LOWER(middle_name) LIKE ?", ["%{$token}%"]);
                }
            }
        });

        // 🎯 If Batch Number is provided, filter out applicants that don't belong to this batch
        if (!empty($dto->batchNumber)) {
            $targetBatch = (string) $dto->batchNumber;
            $query->whereHas('applicantBatches.batch', function ($bq) use ($targetBatch) {
                $bq->whereRaw("REGEXP_REPLACE(batch_number, '[^0-9]', '') = ?", [$targetBatch])
                   ->orWhereRaw("REGEXP_REPLACE(name, '[^0-9]', '') = ?", [$targetBatch]);
            });
        }

        $candidates = $query->get();

        if ($candidates->isEmpty()) {
            return null;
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

            // Verify Batch Number in PHP (double safety check)
            if (!empty($dto->batchNumber)) {
                $targetBatchNumber = (string) $dto->batchNumber;

                $batchMatches = $applicant->applicantBatches->contains(function ($ab) use ($targetBatchNumber) {
                    $batch = $ab->batch;
                    if (!$batch) {
                        return false;
                    }

                    $dbBatchNum = preg_replace('/\D/', '', (string) ($batch->batch_number ?? $batch->batch_no ?? ''));
                    if ($dbBatchNum !== '' && $dbBatchNum === $targetBatchNumber) {
                        return true;
                    }

                    $digitsFromName = preg_replace('/\D/', '', (string) ($batch->name ?? $batch->batch_name ?? ''));
                    return $digitsFromName !== '' && $digitsFromName === $targetBatchNumber;
                });

                if (!$batchMatches) {
                    continue; // Skip orphan or non-matching records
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
                break; // Found the best matching record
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