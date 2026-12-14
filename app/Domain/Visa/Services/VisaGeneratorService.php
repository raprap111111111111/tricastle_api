<?php

declare(strict_types=1);

namespace App\Domain\Visa\Services;

use App\Domain\Visa\DTOs\GenerateVisaDTO;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\ApplicantInternship;
use App\Models\DocumentType;
use App\Models\InternshipDocument;
use DOMDocument;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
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
            'visa_app.docx',
            'japan_visa.docx',
            'visa_application_template.docx',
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
            'VISA_APP',
            'VISA',
            'VISA_APPLICATION',
            'JAPAN_VISA',
            'VISA_FORM',
        ])
            ->orWhere('name', 'LIKE', '%Visa%')
            ->first();

        if ($docType) {
            return (int) $docType->id;
        }

        try {
            $created = DocumentType::firstOrCreate(
                ['code' => 'VISA_APP'],
                [
                    'name'        => 'Japan Visa Application Form',
                    'category'    => 'visa',
                    'description' => 'Official Japan Visa Application Form',
                    'is_active'   => true,
                    'is_required' => false,
                ]
            );
            return (int) $created->id;
        } catch (Throwable) {
            return (int) (DocumentType::value('id') ?? 1);
        }
    }

    private function normKey(string $key): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $key));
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
            'S'                     => 'MSSINGLE',
            'MD'                    => 'MSMARRIED',
            'WD'                    => 'MSWIDOWED',
            'D'                     => 'MSDIVORCED',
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
            'PASSPORTNUMBER'        => 'PASSPORTNUMBER',
            'PLACEISSUE'            => 'PLACEISSUE',
            'PLACEOFISSUE'          => 'PLACEISSUE',
            'PASSPORTISSUINGOFFICE' => 'PLACEISSUE',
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
            'RESIDENTIALADDRESS'    => 'ADDRESS',
            'PRESENTADDRESS'        => 'ADDRESS',
            'PERMANENTADDRESS'      => 'ADDRESS',
        ];

        foreach ($aliases as $alias => $target) {
            if (! array_key_exists($alias, $map) && array_key_exists($target, $map)) {
                $map[$alias] = $map[$target];
            }
        }

        return $map;
    }

    private function makeXmlTagTolerantPattern(string ...$tokens): string
    {
        $patterns = [];
        foreach ($tokens as $token) {
            $chars     = preg_split('//u', $token, -1, PREG_SPLIT_NO_EMPTY);
            $lastIndex = count($chars) - 1;
            $escaped   = '';
            foreach ($chars as $i => $ch) {
                $escaped .= preg_quote($ch, '/');
                if ($i < $lastIndex) {
                    $escaped .= '(?:\s*|<[^>]+>)*';
                }
            }
            $patterns[] = $escaped;
        }

        return '/(?:' . implode('|', $patterns) . ')/iu';
    }

    private function injectCheckboxImages(ZipArchive $zip): void
    {
        $checkedPath = resource_path('templates/pictures/X_box.png');
        if (! file_exists($checkedPath)) {
            $checkedPath = resource_path('templates/pictures/x_box.png');
        }

        $uncheckedPath = resource_path('templates/pictures/box.png');

        if (! file_exists($checkedPath) || ! file_exists($uncheckedPath)) {
            Log::warning('[VISA] Checkbox PNG files missing in: ' . resource_path('templates/pictures'));
            return;
        }

        $checkedBytes   = file_get_contents($checkedPath);
        $uncheckedBytes = file_get_contents($uncheckedPath);

        // 1. Add PNG binaries to word/media/
        $zip->addFromString('word/media/X_box.png', $checkedBytes);
        $zip->addFromString('word/media/box.png', $uncheckedBytes);

        // 2. Register relationships in word/_rels/document.xml.rels
        $relsXml = $zip->getFromName('word/_rels/document.xml.rels');
        if ($relsXml !== false) {
            if (! str_contains($relsXml, 'Id="rIdBoxChecked"')) {
                $relChecked = '<Relationship Id="rIdBoxChecked" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/X_box.png"/>';
                $relsXml    = str_replace('</Relationships>', $relChecked . '</Relationships>', $relsXml);
            }
            if (! str_contains($relsXml, 'Id="rIdBoxUnchecked"')) {
                $relUnchecked = '<Relationship Id="rIdBoxUnchecked" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/box.png"/>';
                $relsXml      = str_replace('</Relationships>', $relUnchecked . '</Relationships>', $relsXml);
            }
            $zip->addFromString('word/_rels/document.xml.rels', $relsXml);
        }

        // 3. Register PNG in [Content_Types].xml
        $contentTypes = $zip->getFromName('[Content_Types].xml');
        if ($contentTypes !== false && ! str_contains($contentTypes, 'Extension="png"')) {
            $pngType      = '<Default Extension="png" ContentType="image/png"/>';
            $contentTypes = str_replace('</Types>', $pngType . '</Types>', $contentTypes);
            $zip->addFromString('[Content_Types].xml', $contentTypes);
        }
    }

    /**
     * Strict inline 0.155 inch (141,732 EMUs) image box to prevent line stretching.
     */
    private function makeBoxImageXml(bool $isChecked): string
    {
        static $imgSeq = 2000;
        $imgSeq++;
        $rId     = $isChecked ? 'rIdBoxChecked' : 'rIdBoxUnchecked';
        $docPrId = $imgSeq;

        $cx = 141732;
        $cy = 141732;

        return '</w:t></w:r>'
            . '<w:r>'
            . '<w:rPr><w:noProof/><w:spacing w:val="0"/></w:rPr>'
            . '<w:drawing>'
            . '<wp:inline distT="0" distB="0" distL="0" distR="0" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing">'
            . '<wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
            . '<wp:effectExtent l="0" t="0" r="0" b="0"/>'
            . '<wp:docPr id="' . $docPrId . '" name="Box_' . $docPrId . '"/>'
            . '<wp:cNvGraphicFramePr>'
            . '<a:graphicFrameLocks xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" noChangeAspect="1"/>'
            . '</wp:cNvGraphicFramePr>'
            . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            . '<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:nvPicPr>'
            . '<pic:cNvPr id="' . $docPrId . '" name="Checkbox' . $docPrId . '.png"/>'
            . '<pic:cNvPicPr/>'
            . '</pic:nvPicPr>'
            . '<pic:blipFill xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<a:blip r:embed="' . $rId . '"/>'
            . '<a:stretch><a:fillRect/></a:stretch>'
            . '</pic:blipFill>'
            . '<pic:spPr>'
            . '<a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>'
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>'
            . '</pic:spPr>'
            . '</pic:pic>'
            . '</a:graphicData>'
            . '</a:graphic>'
            . '</wp:inline>'
            . '</w:drawing>'
            . '</w:r>'
            . '<w:r><w:t xml:space="preserve"> ';
    }

    private function cleanOrphanCommas(string $xml): string
    {
        $tagGap = '(?:\s*|<[^>]+>)*';

        for ($i = 0; $i < 5; $i++) {
            $cleaned = preg_replace('/(Place\s+of\s+birth' . $tagGap . ')\s*,\s*/iu', '$1 ', $xml);
            if ($cleaned === null || $cleaned === $xml) {
                break;
            }
            $xml = $cleaned;
        }

        for ($i = 0; $i < 5; $i++) {
            $cleaned = preg_replace('/(,\s*' . $tagGap . ')\s*,\s*/u', '$1', $xml);
            if ($cleaned === null || $cleaned === $xml) {
                break;
            }
            $xml = $cleaned;
        }

        return $xml;
    }

    private function processDocumentXml(string $xml, array $map): string
    {
        // 1. Ensure all text runs preserve whitespace
        $xml = preg_replace('/<w:t(?=[\s>])(?![^>]*xml:space=)/i', '<w:t xml:space="preserve"', $xml) ?? $xml;

        // 2. Strict Layout Normalization: Remove letter spacing, scaling, and distortions
        $xml = preg_replace('/<w:spacing\s+w:val="[^"]*"\s*\/>/i', '', $xml) ?? $xml;
        $xml = preg_replace('/<w:w\s+w:val="[^"]*"\s*\/>/i', '', $xml) ?? $xml;
        $xml = preg_replace('/<w:proofErr\b[^>]*\/>/i', '', $xml) ?? $xml;
        $xml = preg_replace('/<w:noProof\b[^>]*\/>/i', '', $xml) ?? $xml;
        $xml = preg_replace('/<w:smartTag\b[^>]*>(.*?)<\/w:smartTag>/is', '$1', $xml) ?? $xml;
        $xml = preg_replace('/<w:vertAlign\s+w:val="(?:subscript|superscript)"\s*\/>/i', '', $xml) ?? $xml;

        // 3. Compact paragraph spacing to prevent 2nd page spills
        $xml = preg_replace('/<w:spacing\b([^>]*?)\bw:after="[0-9]+"/i', '<w:spacing$1 w:after="0"', $xml) ?? $xml;
        $xml = preg_replace('/<w:spacing\b([^>]*?)\bw:before="[0-9]+"/i', '<w:spacing$1 w:before="0"', $xml) ?? $xml;

        // 4. Auto-heal any template typos from manual editing
        $xml = preg_replace('/([a-zA-Z:])\{m\}/iu', '$1 {m}', $xml) ?? $xml;
        $xml = preg_replace('/\{m(?=Widowed)/iu', '{md} ', $xml) ?? $xml;
        $xml = preg_replace('/\{w(?=\s*Divorced)/iu', '{wd} ', $xml) ?? $xml;
        $xml = preg_replace('/\{D(?=[\s<]|$)/u', '{D} ', $xml) ?? $xml;

        // 5. Resolve components (Strictly trimmed without rogue padding)
        $city     = trim($map['CITY'] ?? $map['PBIRTHDATE'] ?? '');
        $province = trim($map['PROVINCE'] ?? $map['PPROVINCE'] ?? '');
        $country  = trim($map['COUNTRY'] ?? $map['PCOUNTRY'] ?? 'Philippines');

        $birthDateVal   = trim($map['BIRTHDATE'] ?? '');
        $dateIssueVal   = trim($map['DATEISSUE'] ?? '');
        $dateExpiryVal  = trim($map['DATEEXPIRY'] ?? '');
        $dateArrivalVal = trim($map['DATEARRIVAL'] ?? '');
        $addressVal     = trim($map['ADDRESS'] ?? '');

        // 6. Replace text placeholders
        $replacements = [
            // Surname
            $this->makeXmlTagTolerantPattern(
                '{{L_NAME}}',
                '{{L _ N A M E}}',
                '{{L _ NAME}}',
                '{{ L _ N A M E }}',
                '${L_NAME}',
                '{{SURNAME}}',
                '{{LAST_NAME}}',
                '{{LASTNAME}}',
                '{ { L _ N A M E } }',
                '{ { L_NAME } }',
                '[L_NAME]',
                '[SURNAME]'
            ) => ' ' . ($map['LNAME'] ?? ''),

            // Given & Middle Names
            $this->makeXmlTagTolerantPattern(
                '{{M_NAME}}',
                '{{M NAME}}',
                '{{ M NAME }}',
                '{{M _ N A M E}}',
                '{{M _ NAME}}',
                '{{ M_NAME }}',
                '${M_NAME}',
                '{{GIVEN_NAME}}',
                '{{GIVEN_NAMES}}',
                '{{FIRST_NAME}}',
                '{ { M _ N A M E } }',
                '{ { M_NAME } }',
                '[M_NAME]',
                '[M NAME]'
            ) => ' ' . ($map['MNAME'] ?? ''),

            // Date of birth
            $this->makeXmlTagTolerantPattern(
                '{{BIRTHDATE}}',
                '{{ BIRTHDATE }}',
                '{{BIRTH_DATE}}',
                '{{ BIRTH_DATE }}',
                '{{DATE_OF_BIRTH}}',
                '{{ DATE_OF_BIRTH }}',
                '{{DOB}}',
                '{{ DOB }}',
                '{{DATEOFBIRTH}}',
                '${DOB}',
                '${BIRTHDATE}',
                '{{B_DATE}}',
                '{{ B_DATE }}',
                '{{BDAY}}',
                '{{ BDAY }}',
                '{{B_DAY}}',
                '{ { B I R T H D A T E } }',
                '{ { B I R T H _ D A T E } }',
                '[BIRTHDATE]',
                '[DOB]',
                '{BIRTHDATE}'
            ) => $birthDateVal !== '' ? (' ' . $birthDateVal) : '',

            // Place of birth components
            $this->makeXmlTagTolerantPattern(
                '{{CITY}}',
                '{{P_CITY}}',
                '{{ CITY }}',
                '{{ P_CITY }}',
                '{ { C I T Y } }',
                '{ { P _ C I T Y } }',
                '{{POB_CITY}}',
                '[CITY]'
            ) => $city !== '' ? (' ' . $city) : '',

            $this->makeXmlTagTolerantPattern(
                '{{PROVINCE}}',
                '{{P_PROVINCE}}',
                '{{ PROVINCE }}',
                '{{ P_PROVINCE }}',
                '{ { P R O V I N C E } }',
                '{{ P R O V I N C E }}',
                '[PROVINCE]'
            ) => $province !== '' ? (' ' . $province) : '',

            $this->makeXmlTagTolerantPattern(
                '{{COUNTRY}}',
                '{{P_COUNTRY}}',
                '{{ COUNTRY }}',
                '{{ P_COUNTRY }}',
                '{ { C O U N T R Y } }',
                '[COUNTRY]'
            ) => ' ' . ($country ?: 'Philippines'),

            // Gender tokens
            $this->makeXmlTagTolerantPattern(
                '[m]',
                '[M]',
                '{m}',
                '{M}',
                '[ m ]',
                '[ M ]',
                '{ m }',
                '{ M }',
                '${m}',
                '${ m }',
                '$m',
                '$M',
                '{{m}}',
                '{{M}}',
                '{{SEX_M}}',
                '{{ SEX_M }}',
                '{{SEXM}}',
                '[SEX_M]',
                '[SEX M]'
            ) => '___BOX_SEXM___',

            $this->makeXmlTagTolerantPattern(
                '[f]',
                '[F]',
                '{f}',
                '{F}',
                '[ f ]',
                '[ F ]',
                '{ f }',
                '{ F }',
                '${f}',
                '${ f }',
                '$f',
                '$F',
                '{{f}}',
                '{{F}}',
                '{{SEX_F}}',
                '{{ SEX_F }}',
                '{{SEXF}}',
                '[SEX_F]',
                '[SEX F]'
            ) => '___BOX_SEXF___',

            // Marital status tokens
            $this->makeXmlTagTolerantPattern(
                '[s]',
                '[S]',
                '{s}',
                '{S}',
                '[ s ]',
                '[ S ]',
                '{ s }',
                '{ S }',
                '{{MS_SINGLE}}',
                '{{ MS_SINGLE }}',
                '{{MSSINGLE}}',
                '[SINGLE]'
            ) => '___BOX_MSSINGLE___',

            $this->makeXmlTagTolerantPattern(
                '[md]',
                '[MD]',
                '{md}',
                '{MD}',
                '[ md ]',
                '[ MD ]',
                '{ md }',
                '{ MD }',
                '{{MS_MARRIED}}',
                '{{ MS_MARRIED }}',
                '{{MSMARRIED}}',
                '[MARRIED]'
            ) => '___BOX_MSMARRIED___',

            $this->makeXmlTagTolerantPattern(
                '[wd]',
                '[WD]',
                '{wd}',
                '{WD}',
                '[ wd ]',
                '[ WD ]',
                '{ wd }',
                '{ WD }',
                '{{MS_WIDOWED}}',
                '{{ MS_WIDOWED }}',
                '{{MSWIDOWED}}',
                '[WIDOWED]'
            ) => '___BOX_MSWIDOWED___',

            $this->makeXmlTagTolerantPattern(
                '[D]',
                '[d]',
                '{D}',
                '{d}',
                '[ D ]',
                '[ d ]',
                '{ D }',
                '{ d }',
                '{{MS_DIVORCED}}',
                '{{ MS_DIVORCED }}',
                '{{MSDIVORCED}}',
                '[DIVORCED]'
            ) => '___BOX_MSDIVORCED___',

            // Nationality
            $this->makeXmlTagTolerantPattern(
                '{{NATIONALITY}}',
                '{{ NATIONALITY }}',
                '{{CITIZENSHIP}}',
                '${NATIONALITY}',
                '{ { N A T I O N A L I T Y } }',
                '[NATIONALITY]'
            ) => ' ' . ($map['NATIONALITY'] ?? 'Filipino'),

            // Passport Number
            $this->makeXmlTagTolerantPattern(
                '{{PASSPORT_NUMBER}}',
                '{{ PASSPORT_NUMBER }}',
                '{{PASSPORT NUMBER}}',
                '{{ PASSPORT NUMBER }}',
                '{{PASSPORT _ NUMBER}}',
                '{{PASSPORT_NO}}',
                '${PASSPORT_NUMBER}',
                '{ { P A S S P O R T _ N U M B E R } }',
                '[PASSPORT_NUMBER]',
                '[PASSPORT NUMBER]',
                '[PASSPORT_NO]'
            ) => ' ' . ($map['PASSPORTNUMBER'] ?? ''),

            // Passport Place of Issue
            $this->makeXmlTagTolerantPattern(
                '{{PLACE_ISSUE}}',
                '{{ PLACE_ISSUE }}',
                '{{PLACE ISSUE}}',
                '{{ PLACE ISSUE }}',
                '{{PLACE_OF_ISSUE}}',
                '{{ PLACE_OF_ISSUE }}',
                '[PLACE_ISSUE]',
                '[PLACE ISSUE]',
                '{ { P L A C E _ I S S U E } }',
                '{ { P L A C E   I S S U E } }'
            ) => ' ' . ($map['PLACEISSUE'] ?? 'Bacolod'),

            // Strip trailing issuing office tag after hardcoded "DFA"
            $this->makeXmlTagTolerantPattern(
                '{{PASSPORT_ISSUING_OFFICES}}',
                '{{ PASSPORT_ISSUING_OFFICES }}',
                '{{PASSPORT ISSUING OFFICES}}',
                '{{ PASSPORT ISSUING OFFICES }}',
                '{{PASSPORT_ISSUING_OFFICE}}',
                '{{ PASSPORT ISSUING OFFICE }}',
                '${PASSPORT_ISSUING_OFFICE}',
                '{ { P A S S P O R T _ I S S U I N G _ O F F I C E S } }',
                '[PASSPORT_ISSUING_OFFICES]',
                '[PASSPORT ISSUING OFFICES]'
            ) => '',

            // Standalone Issuing Authority placeholder
            $this->makeXmlTagTolerantPattern(
                '{{ISSUING}}',
                '{{ ISSUING }}',
                '{{ISSUING_AUTHORITY}}',
                '${ISSUING}',
                '[ISSUING]'
            ) => ' ' . ($map['ISSUING'] ?? 'DFA'),

            // Dates
            $this->makeXmlTagTolerantPattern(
                '{{DATE_ISSUE}}',
                '{{ DATE_ISSUE }}',
                '{{DATE ISSUE}}',
                '{{ DATE ISSUE }}',
                '{{DATE_OF_ISSUE}}',
                '{{PASSPORT_ISSUE_DATE}}',
                '${DATE_ISSUE}',
                '[DATE_ISSUE]'
            ) => $dateIssueVal !== '' ? (' ' . $dateIssueVal) : '',

            $this->makeXmlTagTolerantPattern(
                '{{DATE_EXPIRY}}',
                '{{ DATE_EXPIRY }}',
                '{{DATE EXPIRY}}',
                '{{ DATE EXPIRY }}',
                '{{DATE_OF_EXPIRY}}',
                '{{PASSPORT_EXPIRY_DATE}}',
                '${DATE_EXPIRY}',
                '[DATE_EXPIRY]'
            ) => $dateExpiryVal !== '' ? (' ' . $dateExpiryVal) : '',

            // Port & Arrival
            $this->makeXmlTagTolerantPattern(
                '{{PORT}}',
                '{{ PORT }}',
                '{{PORT_OF_ENTRY}}',
                '{port}',
                '{{port}}',
                '{PORT}',
                '${PORT}',
                '[PORT]'
            ) => ' ' . ($map['PORT'] ?? 'Narita'),

            $this->makeXmlTagTolerantPattern(
                '{{DATE_ARRIVAL}}',
                '{{ DATE_ARRIVAL }}',
                '{{DATE ARRIVAL}}',
                '{{ DATE ARRIVAL }}',
                '{{ARRIVAL_DATE}}',
                '{port_date}',
                '{{port_date}}',
                '{DATE_ARRIVAL}',
                '${DATE_ARRIVAL}',
                '[DATE_ARRIVAL]'
            ) => $dateArrivalVal !== '' ? (' ' . $dateArrivalVal) : '',

            // Address
            $this->makeXmlTagTolerantPattern(
                '{{ADDRESS}}',
                '{{ ADDRESS }}',
                '{{CURRENT_ADDRESS}}',
                '{ { A D D R E S S } }',
                '{{PRESENT_ADDRESS}}'
            ) => $addressVal !== '' ? (' ' . $addressVal) : '',

            // Contact Number
            $this->makeXmlTagTolerantPattern(
                '{{CONTACT_N}}',
                '{{ CONTACT_N }}',
                '{{CONTACT_NO}}',
                '{{MOBILE_NO}}',
                '{{MOBILE}}',
                '{{PHONE}}',
                '${CONTACT_N}',
                '[CONTACT_N]'
            ) => ' ' . ($map['CONTACTN'] ?? ''),
        ];

        foreach ($replacements as $pattern => $val) {
            $escapedVal = htmlspecialchars((string) $val, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $xml        = preg_replace_callback($pattern, static fn() => $escapedVal, $xml) ?? $xml;
        }

        // 7. Checkbox checked states
        $isMaleChecked   = in_array(trim((string)($map['SEXM'] ?? '')), ['☒', 'X', 'x', '1', 'true'], true);
        $isFemaleChecked = in_array(trim((string)($map['SEXF'] ?? '')), ['☒', 'X', 'x', '1', 'true'], true);

        $isSingleChecked   = in_array(trim((string)($map['MSSINGLE'] ?? '')), ['☒', 'X', 'x', '1', 'true'], true);
        $isMarriedChecked  = in_array(trim((string)($map['MSMARRIED'] ?? '')), ['☒', 'X', 'x', '1', 'true'], true);
        $isWidowedChecked  = in_array(trim((string)($map['MSWIDOWED'] ?? '')), ['☒', 'X', 'x', '1', 'true'], true);
        $isDivorcedChecked = in_array(trim((string)($map['MSDIVORCED'] ?? '')), ['☒', 'X', 'x', '1', 'true'], true);

        if (! $isSingleChecked && ! $isMarriedChecked && ! $isWidowedChecked && ! $isDivorcedChecked) {
            $isSingleChecked = true;
        }

        // 8. Inject strictly sized DrawingML checkboxes
        $xml = str_replace(
            [
                '___BOX_SEXM___',
                '___BOX_SEXF___',
                '___BOX_MSSINGLE___',
                '___BOX_MSMARRIED___',
                '___BOX_MSWIDOWED___',
                '___BOX_MSDIVORCED___',
            ],
            [
                $this->makeBoxImageXml($isMaleChecked),
                $this->makeBoxImageXml($isFemaleChecked),
                $this->makeBoxImageXml($isSingleChecked),
                $this->makeBoxImageXml($isMarriedChecked),
                $this->makeBoxImageXml($isWidowedChecked),
                $this->makeBoxImageXml($isDivorcedChecked),
            ],
            $xml
        );

        // 9. Clean up orphan commas caused by empty birthplace city/province across runs
        return $this->cleanOrphanCommas($xml);
    }

    private function fillTemplate(string $docxPath, array $payload): void
    {
        $map = $this->buildMap($payload);

        $zip = new ZipArchive();
        if ($zip->open($docxPath) !== true) {
            throw new RuntimeException("Cannot open DOCX archive: {$docxPath}");
        }

        $this->injectCheckboxImages($zip);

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

            libxml_use_internal_errors(true);
            $dom = new DOMDocument();
            if (! $dom->loadXML($newXml)) {
                Log::warning('[VISA] Document XML validation warning in ' . $name . '. Reverting to safe XML.');
                libxml_clear_errors();
                continue;
            }
            libxml_clear_errors();

            if ($newXml !== $xml) {
                $zip->addFromString($name, $newXml);
            }
        }

        $zip->close();
    }

    public function generate(Applicant|ApplicantInternship|int $target, ?GenerateVisaDTO $dto = null): ApplicantDocument|InternshipDocument
    {
        if ($target instanceof Applicant) {
            $applicant  = $target;
            $internship = $applicant->internships()->latest('id')->first();
        } elseif ($target instanceof ApplicantInternship) {
            $internship = $target;
            $applicant  = $internship->applicant ?? Applicant::find($internship->applicant_id);
        } else {
            $applicant  = Applicant::findOrFail($target);
            $internship = $applicant->internships()->latest('id')->first();
        }

        if (! $applicant) {
            throw new RuntimeException('Applicant not found for Visa generation.');
        }

        $payload      = $this->resolver->resolve($applicant, $dto);
        $templatePath = $this->resolveTemplatePath();

        $workFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'visa_' . uniqid('', true) . '.docx';

        if (! @copy($templatePath, $workFile)) {
            throw new RuntimeException("Failed to initialize temporary template copy: {$workFile}");
        }

        try {
            $this->fillTemplate($workFile, $payload);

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

            // Ensure destination directory exists before writing
            Storage::disk($this->disk())->makeDirectory(dirname($storagePath));
            Storage::disk($this->disk())->put($storagePath, $fileContents);

            $applicantDoc = $this->syncToApplicantDocument($applicant->id, $storagePath, $displayFileName, $dto?->generatedBy);

            if ($internship && $internship->exists && ! empty($internship->id)) {
                $count     = InternshipDocument::where('document_type', 'visa_application')->count() + 1;
                $internDoc = InternshipDocument::create([
                    'applicant_internship_id' => $internship->id,
                    'document_type'           => 'visa_application',
                    'document_no'             => sprintf('VISA-%s-%05d', now()->format('Y'), $count),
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
            if (file_exists($workFile)) {
                @unlink($workFile);
            }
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
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Convert a .docx file to .pdf using LibreOffice.
     * Container-hardened with /tmp execution to bypass permission locks.
     */
    public function convertToPdf(string $docxPath): string
    {
        if (! file_exists($docxPath)) {
            throw new RuntimeException("Source DOCX file not found for conversion: [{$docxPath}]");
        }

        $candidates = match (PHP_OS_FAMILY) {
            'Windows' => [
                'C:\Program Files\LibreOffice\program\soffice.exe',
                'C:\Program Files (x86)\LibreOffice\program\soffice.exe',
            ],
            'Darwin' => [
                '/Applications/LibreOffice.app/Contents/MacOS/soffice',
                'soffice',
                'libreoffice',
            ],
            default => [
                '/usr/bin/libreoffice',
                '/usr/bin/soffice',
                'libreoffice',
                'soffice',
            ],
        };

        $binary = null;
        foreach ($candidates as $candidate) {
            if (file_exists($candidate) || $this->commandExists($candidate)) {
                $binary = $candidate;
                break;
            }
        }

        if (! $binary) {
            throw new RuntimeException("LibreOffice binary not found on this system.");
        }

        $tempOutputDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lo_pdf_' . uniqid('', true);
        if (! is_dir($tempOutputDir)) {
            mkdir($tempOutputDir, 0777, true);
        }

        $userProfileDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lo_profile_' . uniqid('', true);

        $command = [
            $binary,
            '--headless',
            "-env:UserInstallation=file://{$userProfileDir}",
            '--convert-to',
            'pdf',
            '--outdir',
            $tempOutputDir,
            $docxPath,
        ];

        try {
            if (PHP_OS_FAMILY === 'Windows') {
                $cmdLine = "\"{$binary}\" --headless \"-env:UserInstallation=file://{$userProfileDir}\" --convert-to pdf --outdir " . escapeshellarg($tempOutputDir) . " " . escapeshellarg($docxPath);
                exec($cmdLine, $output, $returnVar);
                if ($returnVar !== 0) {
                    throw new RuntimeException("LibreOffice conversion error: " . implode("\n", $output));
                }
            } else {
                $process = new Process($command);
                $process->setTimeout(90);
                $process->run();

                if (! $process->isSuccessful()) {
                    throw new ProcessFailedException($process);
                }
            }

            $generatedTempPdf = $tempOutputDir . DIRECTORY_SEPARATOR . pathinfo($docxPath, PATHINFO_FILENAME) . '.pdf';

            if (! file_exists($generatedTempPdf)) {
                throw new RuntimeException("PDF output was not generated at [{$generatedTempPdf}].");
            }

            $finalPdfPath = preg_replace('/\.docx$/i', '.pdf', $docxPath);
            copy($generatedTempPdf, $finalPdfPath);

            return $finalPdfPath;
        } finally {
            if (is_dir($tempOutputDir)) {
                @array_map('unlink', glob("{$tempOutputDir}/*") ?: []);
                @rmdir($tempOutputDir);
            }
            if (is_dir($userProfileDir)) {
                $this->recursiveRmdir($userProfileDir);
            }
        }
    }

    private function commandExists(string $command): bool
    {
        $test = PHP_OS_FAMILY === 'Windows' ? "where $command" : "which $command";
        return ! empty(shell_exec($test));
    }

    private function recursiveRmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $files = array_diff(scandir($dir) ?: [], ['.', '..']);
        foreach ($files as $file) {
            $path = "{$dir}/{$file}";
            is_dir($path) ? $this->recursiveRmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
