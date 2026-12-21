<?php

namespace App\Http\Controllers\v1\Portal;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Http\Requests\v1\Portal\SubmitProfileUpdateRequest;
use App\Domain\ProfileUpdate\DTOs\SubmitProfileUpdateDTO;
use App\Domain\ProfileUpdate\Actions\SubmitProfileUpdateAction;
use App\Domain\ProfileUpdate\Actions\GetPortalMeAction;
use App\Models\ApplicantPortalAccount;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PortalProfileController extends Controller
{
    public function me(Request $request, GetPortalMeAction $action): JsonResponse
    {
        $account = $request->user();

        if (!$account || !($account instanceof ApplicantPortalAccount)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $action->execute($account);

        return response()->json($data);
    }

    public function submitUpdate(SubmitProfileUpdateRequest $request, SubmitProfileUpdateAction $action): JsonResponse
    {
        $account = $request->user();

        if (!$account || !($account instanceof ApplicantPortalAccount) || !$account->applicant_id) {
            return response()->json(['message' => 'Unauthenticated or missing applicant profile.'], 401);
        }

        try {
            $dto = new SubmitProfileUpdateDTO(
                applicantId: (int) $account->applicant_id,
                payload: $request->validated()
            );

            $update = $action->execute($dto);

            return response()->json([
                'success' => true,
                'message' => 'Update submitted successfully and is under staff review.',
                'update'  => $update,
            ], 201);

        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Profile Update Submission Failed', [
                'applicant_id' => $account->applicant_id,
                'error'        => $e->getMessage(),
                'trace'        => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'An error occurred while submitting your profile update: ' . $e->getMessage(),
            ], 500);
        }
    }
}