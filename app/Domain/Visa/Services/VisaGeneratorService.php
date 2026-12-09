<?php

namespace App\Domain\Visa\Services;

use App\Domain\Visa\DTOs\GenerateVisaDTO;
use App\Models\Applicant;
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

    /**
     * Case-insensitive template path locator across potential directories.
     */
    public function resolveTemplatePath(): string
    {
        $directories = [
            resource_path('templates'),
            resource_path('Templates'),
            app_path('Domain/Visa/Templates'),
            storage_path('app/templates'),
            storage_path('templates'),
            base_path('templates'),
            public_path('templates'),
        ];

        $targetNames = [
            'VISA_APP.docx',
            'visa_app.docx',
            'visa_application_template.docx',
            'japan_visa.docx',
            'visa_form.docx',
        ];

        foreach ($directories as $dir) {
            if (! is_dir($dir)) {
                continue;
            }

            $files = scandir($dir) ?: [];
            foreach ($files as $file) {
                if ($file === '.' || $file === '..') {
                    continue;
                }

                $lower = strtolower($file);
                if (in_array($lower, $targetNames, true) || str_contains($lower, 'visa')) {
                    $fullPath = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $file;
                    if (is_file($fullPath) && filesize($fullPath) > 0) {
                        return $fullPath;
                    }
                }
            }
        }

        $fallbacks = [
            resource_path('templates/VISA_APP.docx'),
            resource_path('templates/visa_app.docx'),
            storage_path('app/templates/VISA_APP.docx'),
        ];

        foreach ($fallbacks as $path) {
            if (file_exists($path) && filesize($path) > 0) {
                return $path;
            }
        }

        Log::critical('[VISA] Template file VISA_APP.docx not found. Checked: ' . implode(', ', $directories));
        throw new RuntimeException('Visa template file not found on server (VISA_APP.docx).');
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
            'ISSUINGAUTHORITY'      => 'ISSUING',
            'PORTENTRY'             => 'PORT',
            'PORTOFENTRY'           => 'PORT',
            'ARRIVALDATE'           => 'DATEARRIVAL',
            'DATEOFARRIVAL'         => 'DATEARRIVAL',
            'CONTACTNO'             => 'CONTACTN',
            'CONTACTNUMBER'         => 'CONTACTN',
            'MOBILENO'              => 'CONTACTN',
            'CURRENTADDRESS'        => 'ADDRESS',
        ];

        foreach ($aliases as $alias => $target) {
            if (! array_key_exists($alias, $map) && array_key_exists($target, $map)) {
                $map[$alias] = $map[$target];
            }
        }

        return $map;
    }

    private function processDocumentXml(string $xml, array $map): string
    {
        // 1. Merge XML runs that split macro placeholders (e.g. {{ ... }} or ${ ... })
        // This removes the <w:t> boundaries inserted by Word between placeholder characters.
        for ($i = 0; $i < 3; $i++) {
            $xml = preg_replace_callback(
                '/(?:\{|\$)(?:[^{}]|<\/?w:[^>]+>)+?\}/su',
                function ($m) {
                    return preg_replace('/<\/w:t\s*>.*?<w:t(?:\s+[^>]*)?>/su', '', $m[0]);
                },
                $xml
            ) ?? $xml;
        }

        // 2. Fix Checkbox Font Size (normalize tiny subscript font to standard 10.5pt)
        $xml = preg_replace_callback(
            '/<w:r\b[^>]*>(?:(?!<\/w:r>).)*?(?:\$?\s*\{\s*[mf]\s*\}|\{\{\s*SEX_[MF]\s*\}\}|\$?\s*\{\s*ms_[smwd]\s*\})(?:(?!<\/w:r>).)*?<\/w:r>/su',
            function ($m) {
                $run = $m[0];
                $run = preg_replace('/<w:vertAlign\s+w:val="(?:subscript|superscript)"\s*\/>/i', '', $run);
                $run = preg_replace('/<w:sz\s+w:val="[0-9]+"\s*\/>/i', '<w:sz w:val="21"/>', $run);
                $run = preg_replace('/<w:szCs\s+w:val="[0-9]+"\s*\/>/i', '<w:szCs w:val="21"/>', $run);
                return $run;
            },
            $xml
        ) ?? $xml;

        // 3. Birthplace handling
        $city     = $map['CITY'] ?? $map['PBIRTHDATE'] ?? '';
        $province = $map['PROVINCE'] ?? $map['PPROVINCE'] ?? '';
        $country  = $map['COUNTRY'] ?? $map['PCOUNTRY'] ?? 'PHILIPPINES';

        $xml = preg_replace_callback(
            '/\{\{\s*P_BIRTHDATE\s*\}\}\s*,\s*_{2,}\s*,\s*Philippines/iu',
            fn() => htmlspecialchars("{$city} , {$province} , {$country}", ENT_XML1 | ENT_QUOTES, 'UTF-8'),
            $xml
        ) ?? $xml;

        $xml = preg_replace_callback('/\{\{\s*(?:CITY|P_CITY)\s*\}\}\s*(?:_{2,})?/iu', fn() => htmlspecialchars($city, ENT_XML1 | ENT_QUOTES, 'UTF-8'), $xml) ?? $xml;
        $xml = preg_replace_callback('/\{\{\s*(?:PROVINCE|P_PROVINCE)\s*\}\}\s*(?:_{2,})?/iu', fn() => htmlspecialchars($province, ENT_XML1 | ENT_QUOTES, 'UTF-8'), $xml) ?? $xml;
        $xml = preg_replace_callback('/\{\{\s*(?:COUNTRY|P_COUNTRY)\s*\}?\}/iu', fn() => htmlspecialchars($country, ENT_XML1 | ENT_QUOTES, 'UTF-8'), $xml) ?? $xml;

        // 4. Safe substitutions using callbacks (prevents regex backreference injection)
        $replacements = [
            // Surname
            '/\{\{\s*L\s*_?\s*N\s*A\s*M\s*E\s*\}\}|\$\{\s*L_NAME\s*\}|\{\{\s*SURNAME\s*\}\}/i'
                => $map['LNAME'] ?? '',

            // Given / Middle Name
            '/\{\{\s*M\s*_?\s*N\s*A\s*M\s*E\s*\}\}|\$\{\s*M_NAME\s*\}|\{\{\s*GIVEN_NAMES?\s*\}\}/i'
                => $map['MNAME'] ?? '',

            // Date of birth (handles both {{BIRTHDATE} and {{BIRTHDATE}})
            '/\{\{\s*(?:BIRTHDATE|DOB|DATE_OF_BIRTH)\s*\}?\}/i'
                => $map['BIRTHDATE'] ?? '',

            // Passport Number
            '/\{\{\s*PASSPORT\s*_?\s*NO(?:_?NUMBER)?\s*\}?\}|\$\{\s*PASSPORT_NUMBER\s*\}|\{\{\s*PASSPORT\s+NUMBER\s*\}?\}|\{\s*\{\s*P\s*A\s*S\s*S\s*P\s*O\s*R\s*T\s*_?\s*N\s*U\s*M\s*B\s*E\s*R\s*\}\s*\}|\{\{\s*PASSPORT_NUMBER\s*\}?\}/i'
                => $map['PASSPORTNUMBER'] ?? '',

            // Passport Place of Issue
            '/\{\{\s*(?:PASSPORT_ISSUING_OFFICES?|PLACE_OF_ISSUE)\s*\}?\}/i'
                => $map['PASSPORTISSUINGOFFICES'] ?? '',

            // Issuing Authority (DFA)
            '/\{\{\s*(?:ISSUING|ISSUING_AUTHORITY)\s*\}?\}/i'
                => $map['ISSUING'] ?? 'DFA',

            // Dates of Issue & Expiry
            '/\{\{\s*(?:DATE\s+ISSUE|DATE_ISSUE|PASSPORT_ISSUE_DATE)\s*\}?\}/i'
                => $map['DATEISSUE'] ?? '',
            '/\{\{\s*(?:DATE\s+EXPIRY|DATE_EXPIRY|PASSPORT_EXPIRY_DATE)\s*\}?\}/i'
                => $map['DATEEXPIRY'] ?? '',

            // Nationality
            '/\{\{\s*(?:NATIONALITY|CITIZENSHIP)\s*\}?\}/i'
                => $map['NATIONALITY'] ?? 'FILIPINO',

            // Gender / Sex Checkboxes
            '/\$?\s*\{\s*m\s*\}|\{\{\s*m\s*\}\}|\{\{\s*SEX_M\s*\}\}/i'
                => $map['SEXM'] ?? $map['M'] ?? '☐',
            '/\$?\s*\{\s*f\s*\}|\{\{\s*f\s*\}\}|\{\{\s*SEX_F\s*\}\}/i'
                => $map['SEXF'] ?? $map['F'] ?? '☐',

            // Marital Status Checkboxes
            '/(?:\$|s)?\s*\{\s*ms_s\s*\}|\{\{\s*MS_SINGLE\s*\}\}/i'
                => $map['MSSINGLE'] ?? '☐',
            '/(?:\$|s)?\s*\{\s*ms_m\s*\}|\{\{\s*MS_MARRIED\s*\}\}/i'
                => $map['MSMARRIED'] ?? '☐',
            '/(?:\$|s)?\s*\{\s*ms_w\s*\}|\{\{\s*MS_WIDOWED\s*\}\}/i'
                => $map['MSWIDOWED'] ?? '☐',
            '/(?:\$|s)?\s*\{\s*ms_d\s*\}|\{\{\s*MS_DIVORCED\s*\}\}/i'
                => $map['MSDIVORCED'] ?? '☐',

            // Port of Entry (Default: Narita)
            '/\{\{\s*(?:PORT|PORT_OF_ENTRY|PORT_ENTRY)\s*\}?\}/i'
                => $map['PORT'] ?? 'Narita',

            // Date of Arrival in Japan (Nullable)
            '/\{\{\s*(?:DATE_ARRIVAL|ARRIVAL_DATE|DATE_OF_ARRIVAL)\s*\}?\}/i'
                => $map['DATEARRIVAL'] ?? '',

            // Residential Address
            '/\{\{\s*(?:ADDRESS|CURRENT_ADDRESS|RESIDENTIAL_ADDRESS)\s*\}?\}/i'
                => $map['ADDRESS'] ?? '',

            // Mobile / Contact Number
            '/\{\{\s*(?:CONTACT_N|CONTACT_NO|MOBILE_NO|MOBILE|PHONE|CONTACT_NUMBER)\s*\}?\}/i'
                => $map['CONTACTN'] ?? '',
        ];

        foreach ($replacements as $pattern => $val) {
            $escapedVal = htmlspecialchars((string) $val, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $xml = preg_replace_callback($pattern, fn() => $escapedVal, $xml) ?? $xml;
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

    /**
     * Generate document from Applicant, ApplicantInternship, or ID.
     */
    public function generate(Applicant|ApplicantInternship|int $target, ?GenerateVisaDTO $dto = null): ApplicantDocument|InternshipDocument
    {
        if ($target instanceof Applicant) {
            $applicant = $target;
            $internship = $applicant->internships()->latest('id')->first();
        } elseif ($target instanceof ApplicantInternship) {
            $internship = $target;
            $applicant = $internship->applicant ?? Applicant::find($internship->applicant_id);
        } else {
            $applicant = Applicant::findOrFail($target);
            $internship = $applicant->internships()->latest('id')->first();
        }

        if (! $applicant) {
            throw new RuntimeException('Applicant not found for Visa generation.');
        }

        $payload = $this->resolver->resolve($applicant, $dto);
        $templatePath = $this->resolveTemplatePath();

        $workFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'visa_' . uniqid('', true) . '.docx';

        if (! @copy($templatePath, $workFile)) {
            throw new RuntimeException("Failed to initialize temporary template copy: {$workFile}");
        }

        try {
            $this->fillTemplate($workFile, $payload);

            // Format Title: LASTNAME_FIRSTNAME_VISA.docx
            $lastName  = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '_', (string) ($applicant->last_name ?? ''))));
            $firstName = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '_', (string) ($applicant->first_name ?? ''))));
            $nameTitle = trim("{$lastName}_{$firstName}", '_') ?: ('APPLICANT_' . $applicant->id);

            $displayFileName = sprintf('%s_VISA.docx', $nameTitle);

            $storagePath = sprintf(
                'internships/%s/%s_%s.docx',
                now()->format('Y/m'),
                $nameTitle,
                now()->format('Ymd_His')
            );

            $fileContents = file_get_contents($workFile);
            if ($fileContents === false) {
                throw new RuntimeException('Failed to read generated Word document binary.');
            }

            Storage::disk($this->disk())->put($storagePath, $fileContents);

            $applicantDoc = $this->syncToApplicantDocument($applicant->id, $storagePath, $displayFileName, $dto?->generatedBy);

            if ($internship && $internship->exists && ! empty($internship->id)) {
                $internDoc = InternshipDocument::create([
                    'applicant_internship_id' => $internship->id,
                    'document_type'           => 'visa_application',
                    'document_no'             => sprintf('VISA-%s-%05d', now()->format('Y'), InternshipDocument::where('document_type', 'visa_application')->count() + 1),
                    'file_path'               => $storagePath,
                    'status'                  => 'generated',
                    'generated_by'            => $dto?->generatedBy,
                    'snapshot'                => $payload,
                ]);

                $internDoc->file_contents = $fileContents;
                $internDoc->file_name     = $displayFileName;
                return $internDoc;
            }

            $doc = $applicantDoc ?? new ApplicantDocument([
                'applicant_id'     => $applicant->id,
                'document_type_id' => $this->resolveVisaDocumentTypeId(),
                'file_path'        => $storagePath,
                'file_name'        => $displayFileName,
            ]);

            $doc->file_contents = $fileContents;
            $doc->file_name     = $displayFileName;
            return $doc;
        } catch (Throwable $e) {
            Log::error('[VISA] Generation failed: ' . $e->getMessage(), [
                'applicant_id' => $applicant->id,
                'trace'        => $e->getTraceAsString(),
            ]);
            throw new RuntimeException('Visa DOCX generation failed: ' . $e->getMessage(), 0, $e);
        } finally {
            @unlink($workFile);
        }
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