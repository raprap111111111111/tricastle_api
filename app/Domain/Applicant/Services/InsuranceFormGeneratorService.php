<?php

namespace App\Domain\Applicant\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\TemplateProcessor;
use RuntimeException;
use Throwable;
use ZipArchive;

class InsuranceFormGeneratorService
{
    private function disk(): string
    {
        $default = config('filesystems.default', 'public');
        return $default === 'local' ? 'public' : $default;
    }

    private function clean(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $str = (string) $value;
        if (! mb_check_encoding($str, 'UTF-8')) {
            $str = mb_convert_encoding($str, 'UTF-8', 'UTF-8');
        }
        return trim(str_replace(["\xe2\x80\x93", "\xe2\x80\x94", '–', '—'], '-', $str));
    }

    private function resolveTemplatePath(): string
    {
        $possiblePaths = [
            resource_path('templates/MIGRANT_INSURANCE_PAX.docx'),
            resource_path('templates/migrant_insurance_pax.docx'),
            resource_path('Templates/MIGRANT_INSURANCE_PAX.docx'),
        ];

        foreach ($possiblePaths as $path) {
            if (file_exists($path) && filesize($path) > 0) {
                return $path;
            }
        }

        throw new RuntimeException("Migrant Insurance template not found at: " . resource_path('templates/MIGRANT_INSURANCE_PAX.docx'));
    }

    private function repairXmlRunSplitting(string $docxFilePath): void
    {
        if (! class_exists(ZipArchive::class)) {
            return;
        }

        $zip = new ZipArchive();
        if ($zip->open($docxFilePath) !== true) {
            return;
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $filename = $zip->getNameIndex($i);
            if (! str_starts_with((string) $filename, 'word/') || ! str_ends_with((string) $filename, '.xml')) {
                continue;
            }

            $xml = $zip->getFromIndex($i);
            if ($xml === false) {
                continue;
            }

            $repairedXml = preg_replace_callback('/\{\{(?:[^}]|<[^>]+>)*\}\}/s', function ($matches) {
                return strip_tags($matches[0]);
            }, $xml);

            if (is_string($repairedXml)) {
                $repairedXml = str_replace(['{{{{', '}}}}'], ['{{', '}}'], $repairedXml);
            }

            if (is_string($repairedXml) && $repairedXml !== $xml) {
                $zip->addFromString($filename, $repairedXml);
            }
        }

        $zip->close();
    }

    private function generateDownloadUrl(string $fileName): string
    {
        $diskName = $this->disk();

        /** @var \Illuminate\Filesystem\FilesystemAdapter $disk */
        $disk = Storage::disk($diskName);

        if (method_exists($disk, 'temporaryUrl')) {
            try {
                return $disk->temporaryUrl($fileName, now()->addMinutes(60));
            } catch (Throwable $e) {
                // Local fallback
            }
        }

        return url(Storage::url($fileName));
    }

    public function generate(Collection $applicants, string $departureDate, array $frontendData = []): array
    {
        $templatePath = $this->resolveTemplatePath();

        $workFile = sys_get_temp_dir() . '/insurance_work_' . uniqid('', true) . '.docx';
        $outFile  = sys_get_temp_dir() . '/insurance_out_' . uniqid('', true) . '.docx';

        if (! @copy($templatePath, $workFile)) {
            throw new RuntimeException("Failed to copy template to working file: {$workFile}");
        }

        $this->repairXmlRunSplitting($workFile);

        try {
            Settings::setOutputEscapingEnabled(true);

            $templateProcessor = new TemplateProcessor($workFile);
            $templateProcessor->setMacroChars('{{', '}}');

            $paxCount = $applicants->count();

            $templateProcessor->setValues([
                'Pax'            => (string) $paxCount,
                'PAX'            => (string) $paxCount,
                'pax'            => (string) $paxCount,
                'PAX_COUNT'      => (string) $paxCount,
                'pax_count'      => (string) $paxCount,
                'PAX_TEXT'       => "{$paxCount}PAX",
                'PAX_TEXT_SPACE' => "{$paxCount} PAX",
                'DEPARTURE_DATE' => strtoupper($this->clean($departureDate)),
            ]);

            $tableData = [];
            $frontendCollection = collect($frontendData);

            foreach ($applicants->values() as $index => $applicant) {
                if (! $applicant) {
                    continue;
                }

                $override = $frontendCollection->firstWhere('id', $applicant->id) ?? [];

                $internships       = $applicant->internships ?? collect();
                $currentInternship = $internships instanceof Collection
                    ? ($internships->firstWhere('is_current', true) ?? $internships->first())
                    : null;

                $firstBatch          = $applicant->batches?->first();
                $firstApplicantBatch = $applicant->applicantBatches?->first();

                $dbCompany = $currentInternship?->receivingCompany?->name
                    ?? $currentInternship?->acceptingCompany?->name
                    ?? $firstBatch?->receivingCompany?->name
                    ?? $firstBatch?->acceptingCompany?->name
                    ?? $firstBatch?->company?->name
                    ?? $firstApplicantBatch?->deployment_company
                    ?? $applicant->preferred_work_location
                    ?? 'N/A';

                // Safe DOB extraction
                if (! empty($override['date_of_birth'] ?? $override['dob'] ?? null)) {
                    $dob = $override['date_of_birth'] ?? $override['dob'];
                } elseif ($applicant->date_of_birth instanceof CarbonInterface) {
                    $dob = $applicant->date_of_birth->format('Y-m-d');
                } else {
                    $dob = (string) ($applicant->date_of_birth ?? 'N/A');
                }

                $passport = ! empty($override['passport_number'] ?? $override['passport'] ?? null)
                    ? $override['passport_number'] ?? $override['passport']
                    : ($applicant->passport_number ?? 'N/A');

                $trade = ! empty($override['occupation'] ?? $override['trade'] ?? null)
                    ? $override['occupation'] ?? $override['trade']
                    : ($applicant->trade_or_occupation ?? 'N/A');

                $company = ! empty($override['foreign_employer'] ?? $override['company'] ?? null)
                    ? $override['foreign_employer'] ?? $override['company']
                    : $dbCompany;

                $country = ! empty($override['country_destination'] ?? $override['country'] ?? null)
                    ? $override['country_destination'] ?? $override['country']
                    : 'JAPAN';

                $durationRaw = $override['contract_duration_months'] ?? $override['duration'] ?? '36';
                $durationStr = is_numeric($durationRaw)
                    ? "{$durationRaw} MONTHS"
                    : (str_contains(strtoupper((string) $durationRaw), 'MONTH')
                        ? (string) $durationRaw
                        : "{$durationRaw} MONTHS");

                // Clean first, THEN uppercase to prevent null crashes
                $tableData[] = [
                    'INDEX'    => (string) ($index + 1),
                    'NAME'     => strtoupper($this->clean($applicant->full_name ?? '')),
                    'DOB'      => strtoupper($this->clean($dob)),
                    'PASSPORT' => strtoupper($this->clean($passport)),
                    'TRADE'    => strtoupper($this->clean($trade)),
                    'COMPANY'  => strtoupper($this->clean($company)),
                    'COUNTRY'  => strtoupper($this->clean($country)),
                    'DURATION' => strtoupper($this->clean($durationStr)),
                ];
            }

            // Clone rows dynamically
            $templateProcessor->cloneRowAndSetValues('INDEX', $tableData);
            $templateProcessor->saveAs($outFile);

            // Save Export
            $fileName = sprintf(
                'exports/insurance/MIGRANT_INSURANCE_%sPAX_%s.docx',
                $paxCount,
                now()->format('Ymd_His')
            );

            Storage::disk($this->disk())->put($fileName, file_get_contents($outFile));
        } catch (Throwable $e) {
            Log::error('[INSURANCE] Word processor generation failed: ' . $e->getMessage(), [
                'error' => $e->getMessage(),
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
            ]);
            throw new RuntimeException('Migrant Insurance DOCX generation failed: ' . $e->getMessage(), 0, $e);
        } finally {
            @unlink($workFile);
            @unlink($outFile);
        }

        return [
            'file_name'    => basename($fileName),
            'pax_count'    => $paxCount,
            'download_url' => $this->generateDownloadUrl($fileName),
        ];
    }
}
