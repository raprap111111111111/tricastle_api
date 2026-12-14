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
use App\Models\ApplicantDocument;
use App\Models\ApplicantInternship;
use App\Models\InternshipDocument;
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
            $document = $this->visaGenerator->generate($applicantModel, $dto);

            $last         = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicantModel->last_name ?? '')), '_');
            $first        = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicantModel->first_name ?? '')), '_');
            $fileName     = trim("{$last}_{$first}", '_') ?: "APPLICANT_{$applicantModel->id}";
            $format       = strtolower((string) $request->input('format', 'docx'));
            $ext          = $format === 'pdf' ? 'pdf' : 'docx';
            $downloadName = "{$fileName}_VISA.{$ext}";

            return $this->downloadDocument($document, $downloadName, $format);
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
            $document = $this->visaGenerator->generate($internshipModel, $dto);

            $applicant    = $internshipModel->applicant;
            $last         = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicant?->last_name ?? '')), '_');
            $first        = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicant?->first_name ?? '')), '_');
            $fileName     = trim("{$last}_{$first}", '_') ?: ('APPLICANT_' . ($applicant?->id ?? 'DOC'));
            $format       = strtolower((string) $request->input('format', 'docx'));
            $ext          = $format === 'pdf' ? 'pdf' : 'docx';
            $downloadName = "{$fileName}_VISA.{$ext}";

            return $this->downloadDocument($document, $downloadName, $format);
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
     * Bulk Generate Visa Applications with ZIP archiving.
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

                $document = $this->visaGenerator->generate($internship, $dto);

                $last     = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicant->last_name ?? '')), '_');
                $first    = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper($applicant->first_name ?? '')), '_');
                $baseName = trim("{$last}_{$first}", '_') ?: "APPLICANT_{$applicant->id}";
                $name     = "{$baseName}_VISA.docx";

                if (isset($usedNames[$name])) {
                    $name = "{$baseName}_{$applicant->id}_VISA.docx";
                }
                $usedNames[$name] = true;

                $files[] = [
                    'document'  => $document,
                    'file_name' => $name,
                ];
            }

            // Single applicant: download directly
            if (count($files) === 1) {
                return $this->downloadDocument($files[0]['document'], $files[0]['file_name']);
            }

            // Multiple applicants: create ZIP package
            $zipPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'visa_batch_' . uniqid('', true) . '.zip';
            $zip     = new ZipArchive();

            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not initialize temporary visa ZIP archive.');
            }

            foreach ($files as $file) {
                $doc = $file['document'];
                $contents = ! empty($doc->file_contents)
                    ? $doc->file_contents
                    : Storage::disk($disk)->get($doc->file_path);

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
     * Download or stream generated file safely with self-healing file resolution
     * and optional PDF conversion.
     */
    private function downloadDocument(
        ApplicantDocument|InternshipDocument|string $documentOrPath,
        ?string $downloadName = null,
        string $format = 'docx'
    ): Response {
        $filePath = is_string($documentOrPath) ? $documentOrPath : (string) ($documentOrPath->file_path ?? '');
        $name     = $downloadName ?: basename($filePath);
        $disk     = config('filesystems.default') === 'local' ? 'public' : config('filesystems.default', 'public');

        // 1. Search candidate paths on disk
        $candidates = [
            $filePath,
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
        } catch (Throwable) {
            // Ignore disk resolution exceptions
        }

        $localPath = null;
        foreach ($candidates as $candidate) {
            if ($candidate && is_file($candidate) && file_exists($candidate) && filesize($candidate) > 0) {
                $localPath = $candidate;
                break;
            }
        }

        // 2. Self-Healing: If file is missing on disk, write it from memory/storage
        if (! $localPath) {
            $contents = null;
            if (is_object($documentOrPath) && ! empty($documentOrPath->file_contents)) {
                $contents = $documentOrPath->file_contents;
            } elseif (Storage::disk($disk)->exists($filePath)) {
                $contents = Storage::disk($disk)->get($filePath);
            } elseif (Storage::disk('public')->exists($filePath)) {
                $contents = Storage::disk('public')->get($filePath);
            }

            if ($contents) {
                $targetPath = storage_path('app/public/' . ltrim($filePath, '/'));
                @mkdir(dirname($targetPath), 0777, true);
                @file_put_contents($targetPath, $contents);
                if (file_exists($targetPath)) {
                    $localPath = $targetPath;
                }
            }
        }

        // 3. Fallback: Write directly to sys_get_temp_dir
        if (! $localPath && is_object($documentOrPath) && ! empty($documentOrPath->file_contents)) {
            $tempPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'visa_doc_' . uniqid('', true) . '.docx';
            file_put_contents($tempPath, $documentOrPath->file_contents);
            $localPath = $tempPath;
        }

        if (! $localPath || ! file_exists($localPath)) {
            Log::error("[VISA CONTROLLER] File not found. Checked: " . implode(', ', array_filter($candidates)));
            throw new RuntimeException("Generated visa document was not found at path: [{$filePath}]");
        }

        // 4. PDF conversion
        if ($format === 'pdf') {
            $pdfPath = $this->visaGenerator->convertToPdf($localPath);

            return response()->download($pdfPath, $name, [
                'Content-Type'                  => 'application/pdf',
                'Access-Control-Expose-Headers' => 'Content-Disposition',
            ])->deleteFileAfterSend(true);
        }

        // 5. DOCX download
        return response()->download($localPath, $name, [
            'Content-Type'                  => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ]);
    }
}
