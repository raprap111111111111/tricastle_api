<?php

namespace App\Http\Controllers\v1\Portal;

use App\Domain\Applicant\Services\DuplicateDetectionService;
use App\Domain\Portal\Actions\PublicRegisterApplicantAction;
use App\Domain\Portal\DTOs\PublicRegisterApplicantDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\v1\Portal\PublicRegisterApplicantRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PublicApplicantRegistrationController extends Controller
{
    public function __construct(
        private readonly DuplicateDetectionService $duplicateService,
    ) {}

    /**
     * 🟢 Public Duplicate Checker (Unauthenticated & Privacy-Safe)
     * POST /api/v1/public/check-duplicates
     */
        public function checkDuplicates(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email'           => ['nullable', 'email'],
            'first_name'      => ['nullable', 'string', 'max:100'],
            'middle_name'     => ['nullable', 'string', 'max:100'],
            'last_name'       => ['nullable', 'string', 'max:100'],
            'date_of_birth'   => ['nullable', 'date'],
            'passport_number' => ['nullable', 'string', 'max:50'],
        ]);

        // Fast-path: single email check during keystroke debounce
        if (!empty($validated['email']) && empty($validated['first_name']) && empty($validated['passport_number'])) {
            $exists = \App\Models\Applicant::where('email', strtolower(trim($validated['email'])))->exists();

            return response()->json([
                'success'        => true,
                'has_duplicates' => $exists,
                'has_blockers'   => $exists,
                'has_warnings'   => false,
                'duplicates'     => $exists ? [[
                    'type'     => 'email',
                    'severity' => 'block',
                    'message'  => 'This email address is already registered in our system.',
                ]] : [],
            ]);
        }

        $rawDuplicates = $this->duplicateService->check(
            data: $validated,
            batchId: null,
            excludeId: null,
        );

        $sanitizedDuplicates = array_map(function ($dup) {
            return [
                'type'     => $dup['type'],
                'severity' => $dup['severity'],
                'message'  => match ($dup['type']) {
                    'email'           => 'This email address is already registered in our system.',
                    'passport'        => 'This passport number is already registered in our system.',
                    'similar_person'  => 'An applicant with the same name and birthdate already exists.',
                    default           => 'A duplicate record was found.',
                },
            ];
        }, $rawDuplicates);

        return response()->json([
            'success'        => true,
            'has_duplicates' => count($sanitizedDuplicates) > 0,
            'has_blockers'   => $this->duplicateService->hasBlockers($rawDuplicates),
            'has_warnings'   => count($this->duplicateService->getWarnings($rawDuplicates)) > 0,
            'duplicates'     => $sanitizedDuplicates,
        ]);
    }

    public function store(
        PublicRegisterApplicantRequest $request,
        PublicRegisterApplicantAction $action
    ): JsonResponse {
        $email = $request->input('email') ? strtolower(trim($request->input('email'))) : null;
        $passport = $request->input('passport_number') ? strtoupper(trim($request->input('passport_number'))) : null;

        if ($email && \App\Models\Applicant::where('email', $email)->exists()) {
            throw ValidationException::withMessages([
                'email' => ['This email address is already registered.'],
            ]);
        }

        if ($passport && \App\Models\Applicant::where('passport_number', $passport)->exists()) {
            throw ValidationException::withMessages([
                'passport_number' => ['This passport number is already registered.'],
            ]);
        }

        $dto    = PublicRegisterApplicantDTO::fromRequest($request);
        $result = $action->execute($dto);

        $applicant = $result['applicant'];
        $account   = $result['account'];

        $applicant->load([
            'educations',
            'employments',
            'lifestyle',
            'tattoos',
            'currentDocuments.documentType',
        ]);

        return response()->json([
            'success'   => true,
            'message'   => 'Registration successful. Your application is pending staff validation.',
            'applicant' => $applicant,
            'account'   => [
                'id'    => $account->id,
                'email' => $account->email,
            ],
        ], 201);
    }
}