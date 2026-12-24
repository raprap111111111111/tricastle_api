<?php

namespace App\Http\Controllers\v1;

use App\Domain\Applicant\Actions\AssignApplicantAction;
use App\Domain\Applicant\Actions\BulkFinalListAction;
use App\Domain\Applicant\Actions\CreateApplicantAction;
use App\Domain\Applicant\Actions\DeleteApplicantAction;
use App\Domain\Applicant\Actions\ExportInsuranceFormAction;
use App\Domain\Applicant\Actions\GetApplicantAction;
use App\Domain\Applicant\Actions\ListApplicantsAction;
use App\Domain\Applicant\Actions\TransferApplicantAction;
use App\Domain\Applicant\Actions\UpdateApplicantAction;
use App\Domain\Applicant\Actions\UpdateApplicantRemarksAction;
use App\Domain\Applicant\Actions\UpdateApplicantStatusAction;
use App\Domain\Applicant\Mappers\ApplicantMapper;
use App\Domain\Applicant\Services\DuplicateDetectionService;
use App\Enums\ApplicantStatus;
use App\Domain\Applicant\Actions\AcceptSelfRegisteredApplicantAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\v1\Applicant\BulkFinalListRequest;
use App\Http\Requests\v1\Applicant\ExportInsuranceRequest;
use App\Http\Requests\v1\Applicant\GetAllApplicantRequest;
use App\Http\Requests\v1\Applicant\RejectApplicantRequest;
use App\Http\Requests\v1\Applicant\StoreApplicantRequest;
use App\Http\Requests\v1\Applicant\UpdateApplicantRemarksRequest;
use App\Http\Requests\v1\Applicant\UpdateApplicantRequest;
use App\Http\Requests\v1\Applicant\UpdateApplicantStatusRequest;
use App\Http\Resources\v1\ApplicantResource;
use App\Models\Applicant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Domain\Applicant\Actions\ExportAisWordAction;



class ApplicantController extends Controller
{
    public function __construct(
        private readonly DuplicateDetectionService   $duplicateService,
        private readonly ListApplicantsAction        $listAction,
        private readonly GetApplicantAction          $getAction,
        private readonly CreateApplicantAction       $createAction,
        private readonly UpdateApplicantAction       $updateAction,
        private readonly DeleteApplicantAction       $deleteAction,
        private readonly AssignApplicantAction       $assignAction,
        private readonly TransferApplicantAction     $transferAction,
        private readonly UpdateApplicantStatusAction $updateStatusAction,
        private readonly ExportInsuranceFormAction   $exportInsuranceAction,
    ) {}

    // ═══════════════════════════════════════════════════════
    // CRUD
    // ═══════════════════════════════════════════════════════

    public function index(GetAllApplicantRequest $request): JsonResponse
    {
        $result = $this->listAction->execute(
            $request->validated(),
            ApplicantResource::class
        );

        return $this->responseSuccess($result, 'Applicants retrieved successfully');
    }

    public function show(Applicant $applicant): JsonResponse
    {
        $applicant->load([
            'assignedStaff',
            'reviewer',
            'creator',
            'lifestyle',
            'educations',
            'employments',
            'tattoos',
            'family',
            'guarantors',
            'japanContacts',
            'applicantBatches.batch',
            'applicantBatches.processedBy',
            'currentDocuments.documentType',
            'portalAccount',
        ]);

        return $this->responseSuccess(
            new ApplicantResource($applicant),
            'Applicant retrieved successfully'
        );
    }

    public function store(StoreApplicantRequest $request): JsonResponse
    {
        $applicant = $this->createAction->execute(
            ApplicantMapper::fromCreateRequest($request)
        );

        return $this->responseSuccess(
            new ApplicantResource($applicant),
            'Applicant created successfully',
            JsonResponse::HTTP_CREATED
        );
    }

    public function update(UpdateApplicantRequest $request, Applicant $applicant): JsonResponse
    {
        $updated = $this->updateAction->execute(
            $applicant,
            ApplicantMapper::fromUpdateRequest($request)
        );

        return $this->responseSuccess(
            new ApplicantResource($updated),
            'Applicant updated successfully'
        );
    }

    public function destroy(Applicant $applicant): JsonResponse
    {
        $this->deleteAction->execute($applicant);

        return $this->responseSuccess(null, 'Applicant deleted successfully');
    }

    // ═══════════════════════════════════════════════════════
    // Status Transitions
    // ═══════════════════════════════════════════════════════
    public function updateStatus(
        UpdateApplicantStatusRequest $request,
        Applicant $applicant,
    ): JsonResponse {
        $updated = $this->updateStatusAction->execute(
            $applicant,
            ApplicantMapper::fromUpdateStatusRequest($request)
        );

        return $this->responseSuccess(
            new ApplicantResource($updated),
            "Applicant status updated to {$updated->status->label()}"
        );
    }
    /**
     * Move applicant to final list.
     * PATCH /applicants/{id}/move-to-final-list
     */
    public function moveToFinalList(Request $request, Applicant $applicant): JsonResponse
    {
        $updated = $this->updateStatusAction->execute(
            $applicant,
            ApplicantMapper::forMoveToFinalList($request->user()?->id)
        );

        return $this->responseSuccess(
            new ApplicantResource($updated),
            'Applicant moved to final list successfully'
        );
    }

    /**
     * Reject applicant with reason.
     * PATCH /applicants/{id}/reject
     */
    public function reject(RejectApplicantRequest $request, Applicant $applicant): JsonResponse
    {
        $updated = $this->updateStatusAction->execute(
            $applicant,
            ApplicantMapper::fromRejectRequest($request)
        );

        return $this->responseSuccess(
            new ApplicantResource($updated),
            'Applicant rejected successfully'
        );
    }

    // ═══════════════════════════════════════════════════════
    // Staff Assignment
    // ═══════════════════════════════════════════════════════

    public function assign(Request $request, Applicant $applicant): JsonResponse
    {
        $request->validate([
            'staff_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $updated = $this->assignAction->execute(
            $applicant,
            $request->input('staff_id')
        );

        return $this->responseSuccess(
            new ApplicantResource($updated),
            'Applicant assigned successfully'
        );
    }

    public function transfer(Request $request, Applicant $applicant): JsonResponse
    {
        $request->validate([
            'to_staff_id' => ['required', 'integer', 'exists:users,id'],
            'reason'      => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->transferAction->execute(
            $applicant,
            $request->input('to_staff_id'),
            $request->input('reason')
        );

        return $this->responseSuccess(
            new ApplicantResource($updated),
            'Applicant transferred successfully'
        );
    }

    // ═══════════════════════════════════════════════════════
    // Duplicate Detection
    // ═══════════════════════════════════════════════════════

    public function checkDuplicates(Request $request): JsonResponse
    {
        $request->validate([
            'email'           => ['nullable', 'email'],
            'first_name'      => ['nullable', 'string'],
            'middle_name'     => ['nullable', 'string'],
            'last_name'       => ['nullable', 'string'],
            'date_of_birth'   => ['nullable', 'date'],
            'passport_number' => ['nullable', 'string'],
            'batch_id'        => ['nullable', 'integer', 'exists:batches,id'],
            'exclude_id'      => ['nullable', 'integer'],
        ]);

        $duplicates = $this->duplicateService->check(
            data: $request->only([
                'email',
                'first_name',
                'middle_name',
                'last_name',
                'date_of_birth',
                'passport_number',
            ]),
            batchId: $request->input('batch_id'),
            excludeId: $request->input('exclude_id'),
        );

        return $this->responseSuccess([
            'has_duplicates' => count($duplicates) > 0,
            'has_blockers'   => $this->duplicateService->hasBlockers($duplicates),
            'has_warnings'   => count($this->duplicateService->getWarnings($duplicates)) > 0,
            'duplicates'     => $duplicates,
        ], count($duplicates) > 0 ? 'Duplicates found' : 'No duplicates found');
    }

    /**
     * Export selected applicants into Migrant Worker Insurance DOCX.
     * POST /api/v1/applicants/export-insurance
     */

    public function exportInsurance(ExportInsuranceRequest $request): JsonResponse
    {
        $applicantsPayload = $request->input('applicants') ?? $request->input('applicant_ids');

        $result = $this->exportInsuranceAction->execute(
            $applicantsPayload,
            $request->input('departure_date')
        );

        return $this->responseSuccess(
            $result,
            'Migrant Insurance document generated successfully'
        );
    }
    public function updateRemarks(
        UpdateApplicantRemarksRequest $request,
        Applicant $applicant,
        UpdateApplicantRemarksAction $action,
    ): ApplicantResource {
        $updatedApplicant = $action->execute(
            $applicant,
            $request->validated('remarks')
        );

        return new ApplicantResource($updatedApplicant);
    }

    public function bulkFinalList(
        BulkFinalListRequest $request,
        BulkFinalListAction $action,
    ): JsonResponse {
        $updatedCount = $action->execute(
            ids: $request->validated('ids'),
            reviewedBy: $request->user()?->id,
        );

        return $this->responseSuccess(
            ['updated_count' => $updatedCount],
            "{$updatedCount} applicant(s) moved to Final List"
        );
    }



    /**
     * Export selected applicant into AIS Word DOCX form.
     * GET /api/v1/applicants/{applicant}/ais-word
     */
    public function exportAisWord(Applicant $applicant, ExportAisWordAction $action)
    {
        return $action->execute($applicant);
    }

    /*accept self-registered applicant and activate portal account*/
    public function acceptSelfRegistered(
        Request $request,
        Applicant $applicant,
        AcceptSelfRegisteredApplicantAction $action
    ): JsonResponse {
        if ($applicant->status !== ApplicantStatus::SelfRegistered) {
            return response()->json([
                'success' => false,
                'message' => 'This applicant is not in self-registered status.',
            ], 422);
        }

        $staffUserId = $request->user()?->id ?? auth()->id();
        $updatedApplicant = $action->execute($applicant, $staffUserId);

        return $this->responseSuccess(
            new ApplicantResource($updatedApplicant),
            "Applicant {$updatedApplicant->applicant_code} accepted successfully. Portal account is now active."
        );
    }

    // ═══════════════════════════════════════════════════════
// Portal Account Management (Admin)
// ═══════════════════════════════════════════════════════

    /**
     * GET /api/v1/applicants/{applicant}/portal-account
     * View an applicant's portal account details.
     */
    public function portalAccount(Applicant $applicant): JsonResponse
    {
        $account = \App\Models\ApplicantPortalAccount::withTrashed()
            ->where('applicant_id', $applicant->id)
            ->first();

        return $this->responseSuccess([
            'applicant' => [
                'id'         => $applicant->id,
                'name'       => $applicant->full_name,
                'code'       => $applicant->applicant_code,
                'email'      => $applicant->email,
            ],
            'has_account' => $account !== null,
            'account' => $account ? [
                'id'            => $account->id,
                'email'         => $account->email,
                'status'        => $account->status,
                'is_trashed'    => $account->trashed(),
                'last_login_at' => $account->last_login_at?->toDateTimeString(),
                'created_at'    => $account->created_at?->toDateTimeString(),
            ] : null,
        ], 'Portal account retrieved successfully');
    }

    /**
     * POST /api/v1/applicants/{applicant}/reset-portal-password
     * Admin sets/updates the applicant's portal email + password.
     * If no password is provided, a random one is generated.
     */
    /**
     * POST /api/v1/applicants/{applicant}/reset-portal-password
     * Admin sets/updates the applicant's portal email + password.
     * If no password is provided, a random one is generated.
     */
    public function resetPortalPassword(Request $request, Applicant $applicant): JsonResponse
    {
        // Sanitize input: treat empty string password as null so auto-generation works
        $passwordInput = $request->filled('password') ? trim((string) $request->input('password')) : null;

        $request->validate([
            'email'    => ['nullable', 'email', 'max:255'],
            'password' => ['nullable', 'string', 'min:8'],
        ]);

        $newEmail = strtolower(trim($request->input('email') ?? $applicant->email));
        $newPassword = $passwordInput ?: \Illuminate\Support\Str::password(12, true, true, false);

        // 1. Clean up / transfer any existing account holding this email for OTHER applicant IDs
        // to prevent SQL 1062 unique constraint collision
        \App\Models\ApplicantPortalAccount::withTrashed()
            ->where('email', $newEmail)
            ->where('applicant_id', '!=', $applicant->id)
            ->forceDelete();

        // 2. Find or create the portal account for THIS applicant
        $account = \App\Models\ApplicantPortalAccount::withTrashed()
            ->where('applicant_id', $applicant->id)
            ->first();

        if (!$account) {
            $account = new \App\Models\ApplicantPortalAccount();
            $account->applicant_id = $applicant->id;
        }

        if ($account->trashed()) {
            $account->restore();
        }

        $account->email = $newEmail;
        $account->password = $newPassword; // Cast automatically hashes this
        $account->status = 'active';
        $account->save();

        // 3. Revoke any previous access tokens
        $account->tokens()->delete();

        // 4. Sync real email to applicant record if applicant email is missing or placeholder
        $isPlaceholder = empty($applicant->email)
            || str_contains($applicant->email, 'tricastle')
            || str_contains($applicant->email, 'legacy')
            || str_contains($applicant->email, 'dummy');

        if ($isPlaceholder) {
            $applicant->update(['email' => $newEmail]);
        }

        return $this->responseSuccess([
            'account' => [
                'email'         => $account->email,
                'temp_password' => $newPassword,
                'status'        => $account->status,
            ],
        ], 'Portal account credentials updated successfully');
    }
}
