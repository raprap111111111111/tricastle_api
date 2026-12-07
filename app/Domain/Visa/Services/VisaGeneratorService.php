<?php

namespace App\Domain\Visa\Services;

use App\Domain\Visa\DTOs\GenerateVisaDTO;
use App\Models\ApplicantDocument;
use App\Models\ApplicantInternship;
use App\Models\DocumentType;
use App\Models\InternshipDocument;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

class VisaGeneratorService
{
    public function __construct(
        private readonly VisaResolverService $resolver,
    ) {}

    private function disk(): string
    {
        $default = config('filesystems.default', 'public');
        return $default === 'local' ? 'public' : $default;
    }

    private function resolveTemplatePath(): string
    {
        $candidates = [
            resource_path('templates/VISA_APP.docx'),
            resource_path('templates/VISA_APPLICATION_TEMPLATE.docx'),
            resource_path('templates/visa_app.docx'),
            resource_path('templates/Visa_App.docx'),
            storage_path('app/templates/VISA_APP.docx'),
            storage_path('app/templates/visa_app.docx'),
        ];

        foreach ($candidates as $path) {
            if (file_exists($path) && filesize($path) > 0) {
                return $path;
            }
        }

        throw new RuntimeException('Visa template not found. Please ensure VISA_APP.docx exists in resources/templates/.');
    }

    private function resolveVisaDocumentTypeId(): int
    {
        $docType = DocumentType::whereIn('code', [
            'VISA_APP', 'VISA', 'VISA_APPLICATION', 'JAPAN_VISA', 'VISA_FORM'
        ])
        ->orWhere('name', 'LIKE', '%Visa%')
        ->first();

        if ($docType) {
            return $docType->id;
        }

        try {
            $created = DocumentType::create([
                'code'        => 'VISA_APP',
                'name'        => 'Japan Visa Application Form',
                'category'    => 'visa',
                'description' => 'Official Japan Visa Application Form',
                'is_active'   => true,
                'is_required' => false,
            ]);
            return $created->id;
        } catch (Throwable) {
            return (int) (DocumentType::value('id') ?? 1);
        }
    }

    private function normKey(string $k): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $k));
    }

    private function buildMap(array $payload): array
    {
        $map = [];
        foreach ($payload as $k => $v) {
            $map[$this->normKey((string) $k)] = (string) $v;
        }

        $aliases = [
            'M'                     => 'SEXM',
            'F'                     => 'SEXF',
            'MSS'                   => 'MSSINGLE',
            'MSM'                   => 'MSMARRIED',
            'MSW'                   => 'MSWIDOWED',
            'MSD'                   => 'MSDIVORCED',
            'PBIRTHDATE'            => 'CITY',
            'PCITY'                 => 'CITY',
            'PPROVINCE'             => 'PROVINCE',
            'PCOUNTRY'              => 'COUNTRY',
            'SURNAME'               => 'LNAME',
            'DOB'                   => 'BIRTHDATE',
            'DATEOFBIRTH'           => 'BIRTHDATE',
            'PASSPORTNO'            => 'PASSPORTNUMBER',
            'PASSPORTISSUINGOFFICE' => 'PASSPORTISSUINGOFFICES',
            'DATEISSUE'             => 'DATEISSUE',
            'DATEEXPIRY'            => 'DATEEXPIRY',
        ];

        foreach ($aliases as $alias => $target) {
            if (! array_key_exists($alias, $map) && array_key_exists($target, $map)) {
                $map[$alias] = $map[$target];
            }
        }

        return $map;
    }

    /**
     * Process Word XML directly: repairs split runs, normalizes font sizes,
     * strips excess underscores to prevent wrapping, and injects payload values.
     */
    private function processDocumentXml(string $xml, array $map): string
    {
        // 1. Repair split XML tags inside macro delimiters like {{L_NAME}} or s{m}
        $xml = preg_replace_callback(
            '/(?<![A-Za-z0-9])(?:\{\{|\$\{|\{\s*\{|[s\$]\s*\{)(?:[^{}]+|<[^>]+>)*?(?:\}\}|\})/su',
            fn ($m) => strip_tags($m[0]),
            $xml
        ) ?? $xml;

        // 2. Fix Checkbox Font Size:
        // If s{m} or s{f} has a tiny font size (e.g. 5pt/subscript), adjust run size to normal 10.5pt (w:val="21")
        $xml = preg_replace_callback(
            '/<w:r\b[^>]*>(?:(?!<\/w:r>).)*?(?:[s\$]\s*\{\s*[mf]\s*\}|\{\{\s*SEX_[MF]\s*\}\})(?:(?!<\/w:r>).)*?<\/w:r>/su',
            function ($m) {
                $run = $m[0];
                $run = preg_replace('/<w:vertAlign\s+w:val="(?:subscript|superscript)"\s*\/>/i', '', $run);
                $run = preg_replace('/<w:sz\s+w:val="[0-9]+"\s*\/>/i', '<w:sz w:val="21"/>', $run);
                $run = preg_replace('/<w:szCs\s+w:val="[0-9]+"\s*\/>/i', '<w:szCs w:val="21"/>', $run);
                return $run;
            },
            $xml
        ) ?? $xml;

        // 3. Place of Birth: collapse trailing underscores so CITY, PROVINCE, PHILIPPINES never overflow
        $city     = $map['CITY'] ?? $map['PBIRTHDATE'] ?? '';
        $province = $map['PROVINCE'] ?? $map['PPROVINCE'] ?? '';
        $country  = $map['COUNTRY'] ?? $map['PCOUNTRY'] ?? 'PHILIPPINES';

        // Match template pattern: {{P_BIRTHDATE}} , ______ , Philippines
        $xml = preg_replace(
            '/\{\{\s*P_BIRTHDATE\s*\}\}\s*,\s*_{2,}\s*,\s*Philippines/iu',
            htmlspecialchars("{$city} , {$province} , {$country}", ENT_XML1 | ENT_QUOTES, 'UTF-8'),
            $xml
        );

        // Match separate {{CITY}} and {{PROVINCE}} with trailing underscores
        $xml = preg_replace(
            '/\{\{\s*(?:CITY|P_CITY)\s*\}\}\s*(?:_{2,})?/iu',
            htmlspecialchars($city, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
            $xml
        );

        $xml = preg_replace(
            '/\{\{\s*(?:PROVINCE|P_PROVINCE)\s*\}\}\s*(?:_{2,})?/iu',
            htmlspecialchars($province, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
            $xml
        );

        $xml = preg_replace(
            '/\{\{\s*(?:COUNTRY|P_COUNTRY)\s*\}\}/iu',
            htmlspecialchars($country, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
            $xml
        );

        // 4. Exact dictionary substitutions for all other fields
        $replacements = [
            // Surname
            '/\{\s*\{\s*L\s*_?\s*N\s*A\s*M\s*E\s*\}\s*\}|\{\{\s*L_NAME\s*\}\}|\$\{\s*L_NAME\s*\}|\{\{\s*SURNAME\s*\}\}/i'
                => $map['LNAME'] ?? '',

            // Given & Middle Names
            '/\{\s*\{\s*M\s*_?\s*N\s*A\s*M\s*E\s*\}\s*\}|\{\{\s*M_NAME\s*\}\}|\$\{\s*M_NAME\s*\}|\{\{\s*GIVEN_NAMES?\s*\}\}/i'
                => $map['MNAME'] ?? '',

            // Date of Birth
            '/\{\{\s*(?:BIRTHDATE|DOB|DATE_OF_BIRTH)\s*\}\}/i'
                => $map['BIRTHDATE'] ?? '',

            // Passport Number
            '/\{\s*\{\s*P\s*A\s*S\s*S\s*P\s*O\s*R\s*T\s*_?\s*N\s*U\s*M\s*B\s*E\s*R\s*\}\s*\}|\{\{\s*PASSPORT_NO(?:_?NUMBER)?\s*\}\}|\$\{\s*PASSPORT_NUMBER\s*\}/i'
                => $map['PASSPORTNUMBER'] ?? '',

            // Passport Issuing Office & Authority
            '/\{\{\s*(?:PASSPORT_ISSUING_OFFICES?|PLACE_OF_ISSUE)\s*\}\}/i'
                => $map['PASSPORTISSUINGOFFICES'] ?? '',
            '/\{\{\s*(?:ISSUING|ISSUING_AUTHORITY)\s*\}\}/i'
                => $map['ISSUING'] ?? '',

            // Passport Issue and Expiry Dates
            '/\{\{\s*(?:DATE\s+ISSUE|DATE_ISSUE|PASSPORT_ISSUE_DATE)\s*\}\}/i'
                => $map['DATEISSUE'] ?? '',
            '/\{\{\s*(?:DATE\s+EXPIRY|DATE_EXPIRY|PASSPORT_EXPIRY_DATE)\s*\}\}/i'
                => $map['DATEEXPIRY'] ?? '',

            // Nationality
            '/\{\{\s*(?:NATIONALITY|CITIZENSHIP)\s*\}\}/i'
                => $map['NATIONALITY'] ?? '',

            // Sex Checkboxes: Male s { m }, Female s { f }
            '/(?:s|\$|\{\{)\s*\{\s*m\s*\}|\{\{\s*SEX_M\s*\}\}/i'
                => $map['SEXM'] ?? '',
            '/(?:s|\$|\{\{)\s*\{\s*f\s*\}|\{\{\s*SEX_F\s*\}\}/i'
                => $map['SEXF'] ?? '',

            // Marital Status Checkboxes
            '/(?:\$|s|\{\{)\s*\{\s*ms_s\s*\}|\{\{\s*MS_SINGLE\s*\}\}/i'
                => $map['MSSINGLE'] ?? '',
            '/(?:\$|s|\{\{)\s*\{\s*ms_m\s*\}|\{\{\s*MS_MARRIED\s*\}\}/i'
                => $map['MSMARRIED'] ?? '',
            '/(?:\$|s|\{\{)\s*\{\s*ms_w\s*\}|\{\{\s*MS_WIDOWED\s*\}\}/i'
                => $map['MSWIDOWED'] ?? '',
            '/(?:\$|s|\{\{)\s*\{\s*ms_d\s*\}|\{\{\s*MS_DIVORCED\s*\}\}/i'
                => $map['MSDIVORCED'] ?? '',
        ];

        foreach ($replacements as $pattern => $val) {
            $escapedVal = htmlspecialchars((string) $val, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $xml = preg_replace($pattern, $escapedVal, $xml) ?? $xml;
        }

        return $xml;
    }

    private function fillTemplate(string $docxPath, array $payload): void
    {
        $map = $this->buildMap($payload);

        $zip = new ZipArchive();
        if ($zip->open($docxPath) !== true) {
            throw new RuntimeException("Cannot open DOCX archive: {$docxPath}");
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (! preg_match('#^word/(document|header\d*|footer\d*)\.xml$#', $name)) {
                continue;
            }

            $xml = $zip->getFromIndex($i);
            if ($xml === false) {
                continue;
            }

            $newXml = $this->processDocumentXml($xml, $map);

            if ($newXml !== $xml) {
                $zip->addFromString($name, $newXml);
            }
        }
        $zip->close();
    }

    public function generate(ApplicantInternship $internship, ?GenerateVisaDTO $dto = null): InternshipDocument|ApplicantDocument
    {
        $payload = $this->resolver->resolve($internship, $dto);

        $templatePath = $this->resolveTemplatePath();
        $workFile = sys_get_temp_dir() . '/visa_work_' . uniqid('', true) . '.docx';

        if (! @copy($templatePath, $workFile)) {
            throw new RuntimeException("Failed to copy template: {$workFile}");
        }

        try {
            $this->fillTemplate($workFile, $payload);

            // ── FORMAT TITLE: LAST NAME + FIRST NAME ─────────────────
            $applicant = $internship->applicant;
            $lastName  = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '_', (string) ($applicant?->last_name ?? ''))));
            $firstName = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '_', (string) ($applicant?->first_name ?? ''))));
            $nameTitle = trim("{$lastName}_{$firstName}", '_') ?: ('APPLICANT_' . ($applicant?->id ?? 'UNKNOWN'));

            $displayFileName = sprintf('%s_VISA.docx', $nameTitle);

            // Storage path
            $storagePath = sprintf(
                'internships/%s/%s_%s.docx',
                now()->format('Y/m'),
                $nameTitle,
                now()->format('Ymd_His')
            );

            Storage::disk($this->disk())->put($storagePath, file_get_contents($workFile));
        } catch (Throwable $e) {
            Log::error('[VISA] Generation failed: ' . $e->getMessage());
            throw new RuntimeException('Visa DOCX generation failed: ' . $e->getMessage(), 0, $e);
        } finally {
            @unlink($workFile);
        }

        $applicantId = $internship->applicant_id ?? $applicant?->id;

        // 1. If internship document exists
        if ($internship->exists && ! empty($internship->id)) {
            $document = InternshipDocument::create([
                'applicant_internship_id' => $internship->id,
                'document_type'           => 'visa_application',
                'document_no'             => sprintf('VISA-%s-%05d', now()->format('Y'), InternshipDocument::where('document_type', 'visa_application')->count() + 1),
                'file_path'               => $storagePath,
                'status'                  => 'generated',
                'generated_by'            => $dto?->generatedBy,
                'snapshot'                => $payload,
            ]);

            $this->syncToApplicantDocument($applicantId, $storagePath, $displayFileName, $dto?->generatedBy);

            return $document;
        }

        // 2. Standalone applicant fallback
        $doc = $this->syncToApplicantDocument($applicantId, $storagePath, $displayFileName, $dto?->generatedBy);

        return $doc ?? new ApplicantDocument([
            'applicant_id'     => $applicantId,
            'document_type_id' => $this->resolveVisaDocumentTypeId(),
            'file_path'        => $storagePath,
            'file_name'        => $displayFileName,
        ]);
    }

    private function syncToApplicantDocument(?int $applicantId, string $filePath, string $displayName, ?int $generatedBy): ?ApplicantDocument
    {
        if (! $applicantId) {
            return null;
        }

        try {
            return ApplicantDocument::create([
                'applicant_id'       => $applicantId,
                'document_type_id'   => $this->resolveVisaDocumentTypeId(),
                'file_path'          => $filePath,
                'file_name'          => $displayName,
                'file_type'          => 'docx',
                'mime_type'          => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'status'             => 'verified',
                'priority'           => 'normal',
                'version'            => 1,
                'is_current_version' => true,
                'document_date'      => now()->toDateString(),
                'uploaded_by'        => $generatedBy,
                'notes'              => 'Auto-generated Japan Visa Application Form',
            ]);
        } catch (Throwable $e) {
            Log::error('[VISA] Failed to sync to ApplicantDocument: ' . $e->getMessage());
            return null;
        }
    }
}