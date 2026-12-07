<?php

namespace App\Http\Controllers\v1;

use App\Domain\Visa\Actions\GenerateVisaApplicationAction;
use App\Domain\Visa\Mappers\VisaMapper;
use App\Domain\Visa\Services\VisaGeneratorService;
use App\Http\Controllers\Controller;
use App\Http\Requests\v1\Visa\BulkGenerateVisaRequest;
use App\Http\Requests\v1\Visa\GenerateVisaRequest;
use App\Models\Applicant;
use App\Models\ApplicantInternship;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use RuntimeException;
use ZipArchive;

class VisaApplicationController extends Controller
{
    public function __construct(
        private readonly GenerateVisaApplicationAction $action,
        private readonly VisaGeneratorService $visaGenerator,
    ) {}

    /**
     * Generate directly via Applicant ID
     * Endpoint: GET|POST /api/v1/applicants/{applicant}/visa-word
     */
    public function generateByApplicant(GenerateVisaRequest $request, int $applicant): BinaryFileResponse|JsonResponse
    {
        // 1. Verify Applicant exists
        $applicantModel = Applicant::find($applicant);
        if (! $applicantModel) {
            return response()->json([
                'success' => false,
                'message' => "Applicant with ID [{$applicant}] not found.",
            ], 404);
        }

        // 2. Fetch latest internship with relations
        $internshipModel = ApplicantInternship::with([
            'applicant.passportIssuingOffice',
            'receivingCompany',
            'acceptingCompany',
            'dispatchingCompany',
        ])
            ->where('applicant_id', $applicant)
            ->latest('id')
            ->first();

        // 3. Fallback: If no internship exists, create a virtual instance or return informative error
        if (! $internshipModel) {
            // If the applicant exists but has no internship assigned yet
            $internshipModel = new ApplicantInternship(['applicant_id' => $applicant]);
            $internshipModel->setRelation('applicant', $applicantModel);
        }

        $dto = VisaMapper::fromGenerateVisaRequest($request);
        $document = $this->action->execute($internshipModel, $dto);

        return $this->downloadDocument($document->file_path);
    }

    /**
     * Generate via Internship ID (or fallback to Applicant ID)
     * Endpoint: GET|POST /api/v1/internships/{internship}/visa
     */
    public function generate(GenerateVisaRequest $request, int $internship): BinaryFileResponse|JsonResponse
    {
        $internshipModel = ApplicantInternship::with([
            'applicant.passportIssuingOffice',
            'receivingCompany',
            'acceptingCompany',
            'dispatchingCompany',
        ])
            ->where(function ($query) use ($internship) {
                $query->where('id', $internship)
                      ->orWhere('applicant_id', $internship);
            })
            ->latest('id')
            ->first();

        if (! $internshipModel) {
            return response()->json([
                'success' => false,
                'message' => "Internship or Applicant with ID [{$internship}] not found.",
            ], 404);
        }

        $dto = VisaMapper::fromGenerateVisaRequest($request);
        $document = $this->action->execute($internshipModel, $dto);

        return $this->downloadDocument($document->file_path);
    }

    /**
     * Bulk Generate Visa Applications
     * Endpoint: POST /api/v1/visa-applications/bulk-generate
     */
    public function bulkGenerate(BulkGenerateVisaRequest $request): BinaryFileResponse|JsonResponse
{
    $applicantIds = $request->validated('applicant_ids', []);
    $internshipIds = $request->validated('internship_ids', []);

    if ($applicantIds === [] && $internshipIds === []) {
        return response()->json([
            'success' => false,
            'message' => 'Select at least one applicant.',
        ], 422);
    }

    if ($applicantIds === []) {
        $applicantIds = ApplicantInternship::whereIn('id', $internshipIds)
            ->pluck('applicant_id')
            ->all();
    }

    $applicants = Applicant::with('passportIssuingOffice')
        ->whereIn('id', array_unique($applicantIds))
        ->get();

    if ($applicants->isEmpty()) {
        return response()->json([
            'success' => false,
            'message' => 'No selected applicants were found.',
        ], 422);
    }

    $dto = VisaMapper::fromBulkGenerateVisaRequest($request);

    $default = config('filesystems.default', 'public');
    $disk = $default === 'local' ? 'public' : $default;

    $files = [];
    $usedNames = [];

    foreach ($applicants as $applicant) {
        $internship = ApplicantInternship::with([
            'applicant.passportIssuingOffice',
            'receivingCompany',
            'acceptingCompany',
            'dispatchingCompany',
        ])
            ->where('applicant_id', $applicant->id)
            ->latest('id')
            ->first();

        // Match the existing generateByApplicant() fallback.
        if (! $internship) {
            $internship = new ApplicantInternship([
                'applicant_id' => $applicant->id,
            ]);
            $internship->setRelation('applicant', $applicant);
        }

        $document = $this->action->execute($internship, $dto);
        $path = Storage::disk($disk)->path($document->file_path);

        if (! is_file($path)) {
            throw new RuntimeException("Generated visa file not found: {$document->file_path}");
        }

        $last = trim(preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicant->last_name ?? '')), '_');
        $first = trim(preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicant->first_name ?? '')), '_');

        $baseName = trim("{$last}_{$first}", '_') ?: "APPLICANT_{$applicant->id}";
        $name = "{$baseName}_VISA.docx";

        // Prevent two applicants with the same name overwriting each other in the ZIP.
        if (isset($usedNames[$name])) {
            $name = "{$baseName}_{$applicant->id}_VISA.docx";
        }
        $usedNames[$name] = true;

        $files[] = ['path' => $path, 'name' => $name];
    }

    if (count($files) === 1) {
        return response()->download($files[0]['path'], $files[0]['name'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ]);
    }

    $zipPath = tempnam(sys_get_temp_dir(), 'visa_batch_');

    if ($zipPath === false) {
        throw new RuntimeException('Could not create a temporary ZIP file.');
    }

    $zip = new ZipArchive();

    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($zipPath);
        throw new RuntimeException('Could not open the visa ZIP file.');
    }

    foreach ($files as $file) {
        if (! $zip->addFile($file['path'], $file['name'])) {
            $zip->close();
            @unlink($zipPath);
            throw new RuntimeException("Could not add {$file['name']} to the ZIP file.");
        }
    }

    if (! $zip->close()) {
        @unlink($zipPath);
        throw new RuntimeException('Could not finish the visa ZIP file.');
    }

    return response()->download(
        $zipPath,
        'JAPAN_VISA_FORMS_' . now()->format('Ymd_His') . '.zip',
        [
            'Content-Type' => 'application/zip',
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ],
    )->deleteFileAfterSend(true);
}

    /**
     * Stream the generated .docx file for download
     */
    private function downloadDocument(string $filePath): BinaryFileResponse
    {
        $default = config('filesystems.default', 'public');
        $disk    = $default === 'local' ? 'public' : $default;

        $absolutePath = Storage::disk($disk)->path($filePath);

        if (! file_exists($absolutePath)) {
            // Fallback for direct storage/app path
            $absolutePath = storage_path('app/public/' . $filePath);
        }

        return response()->download($absolutePath, basename($filePath), [
            'Content-Type'                  => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ]);
    }
}