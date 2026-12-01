<?php

namespace App\Http\Controllers\Api\v1;

use App\Domain\Applicant\Actions\UpdateApplicantFamilyAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\v1\Applicant\UpdateApplicantFamilyRequest;
use App\Http\Resources\v1\ApplicantFamilyResource;
use App\Models\Applicant;
use Illuminate\Http\JsonResponse;

class ApplicantFamilyController extends Controller
{
    public function show(Applicant $applicant): JsonResponse
    {
        $this->authorize('applicant.view');

        $family = $applicant->family ?? $applicant->family()->create();

        return response()->json([
            'data' => new ApplicantFamilyResource($family),
        ]);
    }

    public function update(
        UpdateApplicantFamilyRequest $request,
        Applicant $applicant,
        UpdateApplicantFamilyAction $action
    ): JsonResponse {
        $family = $action->execute($applicant, $request->validated());

        return response()->json([
            'message' => 'Applicant family details updated successfully.',
            'data'    => new ApplicantFamilyResource($family),
        ]);
    }
}