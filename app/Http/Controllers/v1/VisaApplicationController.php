<?php

declare(strict_types=1);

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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use RuntimeException;
use Throwable;
use ZipArchive;

class VisaApplicationController extends Controller
{
    public function __construct(
        private readonly GenerateVisaApplicationAction $action,
        private readonly VisaGeneratorService $visaGenerator,
    ) {}

    /**
     * Generate directly via Applicant ID.
     * Endpoint: GET|POST /api/v1/applicants/{applicant}/visa-word
     */
    public function generateByApplicant(GenerateVisaRequest $request, int $applicant): Response|JsonResponse
    {
        try {
            $applicantModel = Applicant::with(['passportIssuingOffice', 'internships'])->find($applicant);

            if (! $applicantModel) {
                return response()->json([
                    'success' => false,
                    'message' => "Applicant with ID [{$applicant}] not found.",
                ], 404);
            }

            $dto      = VisaMapper::fromGenerateVisaRequest($request);
            $document = $this->action->execute($applicantModel, $dto);

            $last         = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicantModel->last_name ?? '')), '_');
            $first        = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicantModel->first_name ?? '')), '_');
            $fileName     = trim("{$last}_{$first}", '_') ?: "APPLICANT_{$applicantModel->id}";
            $format       = strtolower((string) $request->input('format', 'docx'));
            $ext          = $format === 'pdf' ? 'pdf' : 'docx';
            $downloadName = "{$fileName}_VISA.{$ext}";

            return $this->downloadDocument($document->file_path, $downloadName, $format);
        } catch (Throwable $e) {
            Log::error('[VISA CONTROLLER] generateByApplicant failed: ' . $e->getMessage(), [
                'applicant_id' => $applicant,
                'trace'        => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to generate visa application: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Generate via Internship ID (or fallback to Applicant ID).
     * Endpoint: GET|POST /api/v1/internships/{internship}/visa
     */
    public function generate(GenerateVisaRequest $request, int $internship): Response|JsonResponse
    {
        try {
            $internshipModel = ApplicantInternship::with([
                'applicant.passportIssuingOffice',
                'receivingCompany',
                'acceptingCompany',
                'dispatchingCompany',
            ])
                ->where(static function ($query) use ($internship) {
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

            $dto      = VisaMapper::fromGenerateVisaRequest($request);
            $document = $this->action->execute($internshipModel, $dto);

            $applicant    = $internshipModel->applicant;
            $last         = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicant?->last_name ?? '')), '_');
            $first        = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicant?->first_name ?? '')), '_');
            $fileName     = trim("{$last}_{$first}", '_') ?: ('APPLICANT_' . ($applicant?->id ?? 'DOC'));
            $format       = strtolower((string) $request->input('format', 'docx'));
            $ext          = $format === 'pdf' ? 'pdf' : 'docx';
            $downloadName = "{$fileName}_VISA.{$ext}";

            return $this->downloadDocument($document->file_path, $downloadName, $format);
        } catch (Throwable $e) {
            Log::error('[VISA CONTROLLER] generate failed: ' . $e->getMessage(), [
                'internship_id' => $internship,
                'trace'         => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to generate visa application: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Bulk Generate Visa Applications with ZIP archiving and DoS protection.
     * Endpoint: POST /api/v1/visa-applications/bulk-generate
     */
    public function bulkGenerate(BulkGenerateVisaRequest $request): Response|JsonResponse
    {
        $zipPath = null;

        try {
            $applicantIds  = $request->validated('applicant_ids', []);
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

            $uniqueIds = array_values(array_unique(array_filter($applicantIds)));

            if (count($uniqueIds) > 100) {
                return response()->json([
                    'success' => false,
                    'message' => 'Bulk download limit is 100 applicants at a time.',
                ], 422);
            }

            // Eager-load relations to prevent N+1 queries during bulk generation
            $applicants = Applicant::with([
                'passportIssuingOffice',
                'internships' => static fn($q) => $q->latest('id'),
                'internships.receivingCompany',
                'internships.acceptingCompany',
                'internships.dispatchingCompany',
            ])
                ->whereIn('id', $uniqueIds)
                ->get();

            if ($applicants->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No selected applicants were found.',
                ], 422);
            }

            $dto       = VisaMapper::fromBulkGenerateVisaRequest($request);
            $default   = config('filesystems.default', 'public');
            $disk      = $default === 'local' ? 'public' : $default;
            $files     = [];
            $usedNames = [];

            foreach ($applicants as $applicant) {
                $internship = $applicant->internships->first();

                if (! $internship) {
                    $internship = new ApplicantInternship(['applicant_id' => $applicant->id]);
                    $internship->setRelation('applicant', $applicant);
                }

                $document = $this->action->execute($internship, $dto);

                $last     = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicant->last_name ?? '')), '_');
                $first    = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicant->first_name ?? '')), '_');
                $baseName = trim("{$last}_{$first}", '_') ?: "APPLICANT_{$applicant->id}";
                $name     = "{$baseName}_VISA.docx";

                if (isset($usedNames[$name])) {
                    $name = "{$baseName}_{$applicant->id}_VISA.docx";
                }
                $usedNames[$name] = true;

                $files[] = [
                    'storage_path' => $document->file_path,
                    'file_name'    => $name,
                ];
            }

            // Single applicant: download Word file directly
            if (count($files) === 1) {
                return $this->downloadDocument($files[0]['storage_path'], $files[0]['file_name']);
            }

            // Multiple applicants: create ZIP package
            $zipPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'visa_batch_' . uniqid('', true) . '.zip';
            $zip     = new ZipArchive();

            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not initialize temporary visa ZIP archive.');
            }

            foreach ($files as $file) {
                $contents = Storage::disk($disk)->get($file['storage_path']);
                if ($contents !== null) {
                    $zip->addFromString($file['file_name'], $contents);
                }
            }

            $zip->close();

            return response()->download(
                $zipPath,
                'JAPAN_VISA_FORMS_' . now()->format('Ymd_His') . '.zip',
                [
                    'Content-Type'                  => 'application/zip',
                    'Access-Control-Expose-Headers' => 'Content-Disposition',
                ]
            )->deleteFileAfterSend(true);
        } catch (Throwable $e) {
            if ($zipPath && file_exists($zipPath)) {
                @unlink($zipPath);
            }

            Log::error('[VISA CONTROLLER] bulkGenerate failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Bulk visa generation failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Download or stream generated file safely across Local, S3, or R2 disks,
     * with optional PDF conversion.
     */
    /**
     * Download or stream generated file safely across Local, S3, R2, or absolute paths,
     * with optional PDF conversion.
     */
    private function downloadDocument(string $filePath, ?string $downloadName = null, string $format = 'docx'): Response
    {
        $default = config('filesystems.default', 'public');
        $disk    = $default === 'local' ? 'public' : $default;
        $name    = $downloadName ?: basename($filePath);

        // Check all possible paths where the file could be saved
        $candidates = [
            $filePath, // Direct absolute path
            storage_path('app/public/' . ltrim($filePath, '/')),
            storage_path('app/private/' . ltrim($filePath, '/')),
            storage_path('app/' . ltrim($filePath, '/')),
            public_path('storage/' . ltrim($filePath, '/')),
        ];

        try {
            if (Storage::disk($disk)->exists($filePath)) {
                $candidates[] = Storage::disk($disk)->path($filePath);
            }
            if (Storage::disk('public')->exists($filePath)) {
                $candidates[] = Storage::disk('public')->path($filePath);
            }
            if (Storage::disk('local')->exists($filePath)) {
                $candidates[] = Storage::disk('local')->path($filePath);
            }
        } catch (Throwable) {
            // Ignore disk resolution failures and fallback to candidates
        }

        $localPath = null;
        foreach ($candidates as $candidate) {
            if ($candidate && file_exists($candidate) && is_file($candidate)) {
                $localPath = $candidate;
                break;
            }
        }

        if (! $localPath) {
            Log::error("[VISA CONTROLLER] File not found. Checked locations: " . implode(', ', array_filter($candidates)));
            throw new RuntimeException("Generated visa document was not found at path: [{$filePath}]");
        }

        // If PDF format is requested, convert .docx to .pdf
        if ($format === 'pdf') {
            $pdfPath = $this->visaGenerator->convertToPdf($localPath);

            return response()->download($pdfPath, $name, [
                'Content-Type'                  => 'application/pdf',
                'Access-Control-Expose-Headers' => 'Content-Disposition',
            ])->deleteFileAfterSend(true);
        }

        // Default: docx
        return response()->download($localPath, $name, [
            'Content-Type'                  => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ]);
    }
}
