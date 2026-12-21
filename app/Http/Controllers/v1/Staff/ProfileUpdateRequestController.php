<?php

namespace App\Http\Controllers\v1\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\v1\ProfileUpdate\GetAllProfileUpdateRequest;
use App\Domain\ProfileUpdate\Repositories\ProfileUpdateRepository;
use App\Domain\ProfileUpdate\Actions\ApproveProfileUpdateAction;
use App\Domain\ProfileUpdate\Actions\DeclineProfileUpdateAction;
use App\Http\Resources\v1\ApplicantProfileUpdateResource;
use App\Models\ApplicantProfileUpdate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileUpdateRequestController extends Controller
{
    public function index(GetAllProfileUpdateRequest $request, ProfileUpdateRepository $repository): JsonResponse
    {
        $result = $repository->getPaginatedByStatus(
            $request->validated(),
            ApplicantProfileUpdateResource::class
        );

        return response()->json($result);
    }

    /**
     * GET /api/v1/profile-update-requests/{profileUpdate}
     * Allows staff to view a single request including current and proposed guarantors.
     */
    public function show(ApplicantProfileUpdate $profileUpdate): JsonResponse
    {
        $profileUpdate->load([
            'applicant:id,first_name,middle_name,last_name,applicant_code,city,province,mobile,passport_number,status',
            'applicant.guarantors',
            'applicant.family',
            'reviewer:id,first_name,middle_name,last_name',
        ]);

        return response()->json([
            'data' => new ApplicantProfileUpdateResource($profileUpdate),
        ]);
    }

    /**
     * POST /api/v1/profile-update-requests/{profileUpdate}/approve
     */
    public function approve(
        Request $request,
        ApplicantProfileUpdate $profileUpdate,
        ApproveProfileUpdateAction $action
    ): JsonResponse {
        if ($profileUpdate->status !== 'pending') {
            return response()->json(['message' => 'Only pending requests can be approved.'], 422);
        }

        $action->execute($profileUpdate, $request->user()->id);

        // Reload applicant with newly merged guarantors and reviewer
        $profileUpdate->load([
            'applicant:id,first_name,middle_name,last_name,applicant_code,city,province,mobile,passport_number,status',
            'applicant.guarantors',
            'reviewer:id,first_name,middle_name,last_name',
        ]);

        return response()->json([
            'message' => 'Profile update approved and merged into applicant record.',
            'data'    => new ApplicantProfileUpdateResource($profileUpdate),
        ]);
    }

    /**
     * POST /api/v1/profile-update-requests/{profileUpdate}/decline
     */
    public function decline(
        Request $request,
        ApplicantProfileUpdate $profileUpdate,
        DeclineProfileUpdateAction $action
    ): JsonResponse {
        $request->validate(['decline_reason' => 'required|string|max:500']);

        if ($profileUpdate->status !== 'pending') {
            return response()->json(['message' => 'Only pending requests can be declined.'], 422);
        }

        $action->execute($profileUpdate, $request->decline_reason, $request->user()->id);

        $profileUpdate->load([
            'applicant:id,first_name,middle_name,last_name,applicant_code,city,province,mobile,passport_number,status',
            'applicant.guarantors',
            'reviewer:id,first_name,middle_name,last_name',
        ]);

        return response()->json([
            'message' => 'Profile update request declined.',
            'data'    => new ApplicantProfileUpdateResource($profileUpdate),
        ]);
    }
}