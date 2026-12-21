<?php

namespace Database\Seeders;

use App\Enums\ApplicantStatus;
use App\Enums\BatchStatus;
use App\Enums\InternshipProgramType;
use App\Enums\InternshipStatus;
use App\Models\Applicant;
use App\Models\ApplicantInternship;
use App\Models\Batch;
use App\Models\BatchGroup;
use App\Models\Company;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ImportBatch47ApplicantsSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            // ── 1. Find or create Batch 47 ──────────────────────────────────
            $batchQuery = Batch::query();
            if (in_array(\Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive(Batch::class))) {
                $batchQuery = $batchQuery->withTrashed();
            }

            $batch = $batchQuery->where('batch_number', '47')
                ->orWhere('id', 226)
                ->first();

            if ($batch) {
                if (method_exists($batch, 'trashed') && $batch->trashed()) {
                    $batch->restore();
                }
                $batch->update([
                    'name'            => 'Batch 47',
                    'country'         => 'Japan',
                    'status'          => BatchStatus::ONGOING,
                    'is_active'       => true,
                    'deployment_date' => null,
                    'description'     => 'TITP / SSW Trainees for Batch 47',
                ]);
            } else {
                $batch = Batch::create([
                    'batch_number'    => '47',
                    'name'            => 'Batch 47',
                    'country'         => 'Japan',
                    'status'          => BatchStatus::ONGOING,
                    'is_active'       => true,
                    'deployment_date' => null,
                    'description'     => 'TITP / SSW Trainees for Batch 47',
                ]);
            }

            $this->command?->info("Using Batch #{$batch->batch_number} (ID: {$batch->id})");

            // ── 2. Clean previous Batch 47 applicants & internships ─────────
            $oldApplicantIds = DB::table('applicant_batches')
                ->where('batch_id', $batch->id)
                ->pluck('applicant_id');

            if ($oldApplicantIds->isNotEmpty() && Schema::hasTable('applicant_internships')) {
                ApplicantInternship::whereIn('applicant_id', $oldApplicantIds)->forceDelete();
            }

            DB::table('applicant_batches')->where('batch_id', $batch->id)->delete();

            if ($oldApplicantIds->isNotEmpty()) {
                Applicant::withTrashed()
                    ->whereIn('id', $oldApplicantIds)
                    ->where('email', 'LIKE', '%@batch47.tricastle.ph')
                    ->forceDelete();
            }

            Applicant::withTrashed()
                ->where('email', 'LIKE', '%@batch47.tricastle.ph')
                ->forceDelete();

            // ── 3. Find or Create Batch Groups ──────────────────────────────
            $groupDefinitions = [
                'GROUP 1' => ['color' => '#2563EB', 'max_slots' => 48],
                'GROUP 2' => ['color' => '#16A34A', 'max_slots' => 55],
                'GROUP 3' => ['color' => '#D97706', 'max_slots' => 50],
            ];

            $groups = [];
            foreach ($groupDefinitions as $groupName => $config) {
                $groups[$groupName] = BatchGroup::updateOrCreate(
                    [
                        'batch_id' => $batch->id,
                        'name'     => $groupName,
                    ],
                    [
                        'color'     => $config['color'],
                        'max_slots' => $config['max_slots'],
                    ]
                );
            }

            $applicantColumns  = Schema::getColumnListing('applicants');
            $pivotColumns      = Schema::getColumnListing('applicant_batches');
            $internshipColumns = Schema::hasTable('applicant_internships') ? Schema::getColumnListing('applicant_internships') : [];

            // ── 4. Import all applicants ────────────────────────────────────
            $records       = $this->getBatch47Data();
            $importedCount = 0;
            $seenPassports = [];

            foreach ($records as $index => $row) {
                $passportNumber = trim($row['passport_number'] ?? '');
                $rawName        = trim($row['name'] ?? '');
                $groupKey       = strtoupper(trim($row['group'] ?? 'GROUP 1'));
                $targetGroup    = $groups[$groupKey] ?? $groups['GROUP 1'];
                $companyName    = !empty($row['company']) ? trim($row['company']) : 'PENDING ASSIGNMENT';
                $category       = !empty($row['category']) ? trim($row['category']) : 'Technical Intern Trainee';

                if (empty($rawName)) {
                    continue;
                }

                $parsedName       = $this->parseFilipinoName($rawName);
                $dateOfBirth      = $this->parseDate($row['date_of_birth'] ?? null);
                $dateOfIssue      = $this->parseDate($row['date_of_issue'] ?? null);
                $validUntil       = $this->parseDate($row['valid_until'] ?? null);
                $sanitizedFirst   = strtolower(preg_replace('/[^a-z0-9]/i', '', $parsedName['first_name']));
                $sanitizedLast    = strtolower(preg_replace('/[^a-z0-9]/i', '', $parsedName['last_name']));
                $uniqueNumber     = str_pad($index + 1, 3, '0', STR_PAD_LEFT);
                $placeholderEmail = "{$sanitizedFirst}.{$sanitizedLast}.{$uniqueNumber}@batch47.tricastle.ph";

                // Handle unique passport constraint safety
                $passportToInsert = $passportNumber ?: null;
                if ($passportToInsert) {
                    if (isset($seenPassports[$passportToInsert]) || Applicant::where('passport_number', $passportToInsert)->exists()) {
                        $this->command?->warn("Duplicate passport [{$passportToInsert}] detected for '{$rawName}'. Setting passport_number to NULL to prevent collision.");
                        $passportToInsert = null;
                    } else {
                        $seenPassports[$passportToInsert] = true;
                    }
                }

                                // A. Find existing Company (companies already exist in DB)
                $company = Company::where('name', $companyName)->first();

                // Try loose match if exact name fails
                if (!$company) {
                    $company = Company::where('name', 'like', $companyName . '%')->first()
                            ?? Company::where('name', 'like', '%' . $companyName . '%')->first();
                }

                // Only create if truly missing
                if (!$company) {
                    $companyCode = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $companyName));
                    if (strlen($companyCode) < 3) {
                        $companyCode = 'CMP' . strtoupper(substr(md5($companyName), 0, 6));
                    }
                    $companyCode = substr($companyCode, 0, 20);

                    $categoryId = DB::table('company_categories')->orderBy('id')->value('id') ?? 1;

                    $company = Company::create([
                        'name'        => $companyName,
                        'code'        => $companyCode,
                        'category_id' => $categoryId,
                        'country'     => 'Japan',
                        'is_active'   => true,
                    ]);

                    $this->command?->warn("Created missing company: {$companyName}");
                }

                // B. Create Applicant
                $rawApplicantData = [
                    'applicant_code'           => Applicant::generateUniqueCode(),
                    'first_name'               => $parsedName['first_name'],
                    'middle_name'              => $parsedName['middle_name'],
                    'last_name'                => $parsedName['last_name'],
                    'suffix'                   => $parsedName['suffix'],
                    'email'                    => $placeholderEmail,
                    'date_of_birth'            => $dateOfBirth,
                    'birthplace'               => trim($row['place_of_birth'] ?? ''),
                    'passport_number'          => $passportToInsert,
                    'passport_issue_date'      => $dateOfIssue,
                    'passport_expiry'          => $validUntil,
                    'passport_expiration_date' => $validUntil,
                    'applied_position'         => 'Technical Intern Trainee',
                    'trade_or_occupation'      => $category,
                    'skill_category'           => $category,
                    'status'                   => ApplicantStatus::FinalList,
                    'final_listed_at'          => now(),
                    'willing_to_be_deployed'   => true,
                    'japan_deployment_ready'   => true,
                ];

                $filteredApplicantData = array_intersect_key($rawApplicantData, array_flip($applicantColumns));
                $applicant = Applicant::create($filteredApplicantData);

                // C. Attach to Batch Pivot
                $rawPivotData = [
                    'batch_group_id'     => $targetGroup->id,
                    'status'             => 'accepted',
                    'deployment_company' => $companyName,
                    'created_at'         => now(),
                    'updated_at'         => now(),
                ];
                $filteredPivotData = array_intersect_key($rawPivotData, array_flip($pivotColumns));

                DB::table('applicant_batches')->updateOrInsert(
                    [
                        'applicant_id' => $applicant->id,
                        'batch_id'     => $batch->id,
                    ],
                    $filteredPivotData
                );

                // D. Create ApplicantInternship (Receiving Company Link)
                if (Schema::hasTable('applicant_internships')) {
                    $programType = InternshipProgramType::tryFrom('titp')
                        ?? InternshipProgramType::tryFrom('TITP')
                        ?? (InternshipProgramType::cases()[0] ?? null);

                    $rawInternshipData = [
                        'applicant_id'         => $applicant->id,
                        'batch_id'             => $batch->id,
                        'receiving_company_id' => $company->id,
                        'job_description'      => $category,
                        'program_type'         => $programType,
                        'status'               => InternshipStatus::Active,
                        'is_current'           => true,
                        'contract_years'       => 3,
                    ];
                    $filteredInternshipData = array_intersect_key($rawInternshipData, array_flip($internshipColumns));

                    ApplicantInternship::create($filteredInternshipData);
                }

                $importedCount++;
            }

            $this->command?->info("Successfully imported all {$importedCount} applicants into Batch #{$batch->batch_number} (ID: {$batch->id}).");
        });
    }

    private function parseFilipinoName(string $fullName): array
    {
        $parts = explode(',', $fullName);
        $lastName = trim($parts[0] ?? '');
        $restOfName = trim(implode(' ', array_slice($parts, 1)));

        $knownSuffixes = ['JR', 'SR', 'III', 'II', 'IV', 'V', 'VI'];
        $tokens = preg_split('/\s+/', $restOfName, -1, PREG_SPLIT_NO_EMPTY);
        $cleanTokens = [];
        $suffix = null;

        foreach ($tokens as $token) {
            $stripped = trim($token, " \t\n\r\0\x0B,.");
            $upper = mb_strtoupper($stripped, 'UTF-8');

            if (in_array($upper, $knownSuffixes, true)) {
                $suffix = in_array($upper, ['JR', 'SR'], true) ? $upper . '.' : $upper;
            } elseif ($upper === 'NMN' || $upper === 'NO MIDDLE NAME') {
                continue;
            } else {
                $cleanTokens[] = $token;
            }
        }

        $middleName = null;
        $firstName = '';

        if (count($cleanTokens) > 1) {
            $middleName = array_pop($cleanTokens);
            $firstName  = implode(' ', $cleanTokens);
        } elseif (count($cleanTokens) === 1) {
            $firstName  = $cleanTokens[0];
        }

        return [
            'first_name'  => mb_convert_case($firstName, MB_CASE_TITLE, 'UTF-8'),
            'middle_name' => $middleName ? mb_convert_case($middleName, MB_CASE_TITLE, 'UTF-8') : null,
            'last_name'   => mb_convert_case($lastName, MB_CASE_TITLE, 'UTF-8'),
            'suffix'      => $suffix,
        ];
    }

    private function parseDate(?string $dateStr): ?string
    {
        if (empty($dateStr)) {
            return null;
        }
        try {
            return Carbon::parse(trim($dateStr))->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function getBatch47Data(): array
    {
        return [
            // ── GROUP 1 (48 PAX) ──────────────────────────────────────────────
            ['name' => 'LACHICA, NICKO DESPI',                   'passport_number' => 'P6359319B', 'date_of_birth' => '25 JUN 1998', 'place_of_birth' => 'CADIZ CITY',                'date_of_issue' => '23 FEB 2021', 'valid_until' => '22 FEB 2031', 'group' => 'GROUP 1', 'company' => 'I.K.S.',                       'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'GEROGALIN, FRANZ BAÑEZ',                 'passport_number' => 'P0274440D', 'date_of_birth' => '26 NOV 2002', 'place_of_birth' => 'HINIGARAN NEG OCC',         'date_of_issue' => '13 AUG 2025', 'valid_until' => '12 AUG 2035', 'group' => 'GROUP 1', 'company' => 'ASANO KOGYO',                  'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'SIBAL, JON MARK AGUSTIN',                'passport_number' => 'P2575009D', 'date_of_birth' => '16 APR 1995', 'place_of_birth' => 'CAPAS TARLAC',               'date_of_issue' => '10 JUL 2026', 'valid_until' => '09 JUL 2036', 'group' => 'GROUP 1', 'company' => 'ARUTE',                        'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'ARTIGOSA, CLARENCE TUBAL',               'passport_number' => 'P2331312D', 'date_of_birth' => '03 JUL 2004', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 1', 'company' => 'INOUE GIKEN',                  'category' => 'Frame construction work'],
            ['name' => 'BENITO, JOENARD JR. LACSE',              'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 1', 'company' => 'INOUE GIKEN',                  'category' => 'Frame construction work'],
            ['name' => 'NOÑALA, FELIX DEO AMIT',                 'passport_number' => 'P0794701D', 'date_of_birth' => '27 AUG 1993', 'place_of_birth' => 'DON SALVADOR BENEDICTO',    'date_of_issue' => '29 OCT 2025', 'valid_until' => '28 OCT 2035', 'group' => 'GROUP 1', 'company' => 'IWAYA KOGYO',                  'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'DUBLAR, ALFREDO MANSEBA',                'passport_number' => 'P8026785A', 'date_of_birth' => '12 JAN 1995', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '21 JUL 2018', 'valid_until' => '20 JUL 2028', 'group' => 'GROUP 1', 'company' => 'OMINATO TEKKIN',               'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'GONZALES, JASPER RIVERA',                'passport_number' => 'P1595646D', 'date_of_birth' => '16 AUG 2002', 'place_of_birth' => 'PULUPANDAN NEG OCC',        'date_of_issue' => '26 FEB 2026', 'valid_until' => '25 FEB 2036', 'group' => 'GROUP 1', 'company' => 'KYOEI CORPORATION',            'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'SALDO, CARLO BODOSO',                    'passport_number' => 'P2437022D', 'date_of_birth' => '08 APR 1996', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '01 JUL 2026', 'valid_until' => '30 JUN 2036', 'group' => 'GROUP 1', 'company' => 'KYOEI CORPORATION',            'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'ACOSTA, CLOUIE NMN',                     'passport_number' => 'P3154551C', 'date_of_birth' => '28 FEB 2000', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '03 FEB 2023', 'valid_until' => '02 FEB 2033', 'group' => 'GROUP 1', 'company' => 'KURIKEN',                      'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'CARBOS, FERLAND JOHN ROSAL',             'passport_number' => 'P1833045D', 'date_of_birth' => '08 JAN 2000', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '11 APR 2026', 'valid_until' => '10 APR 2036', 'group' => 'GROUP 1', 'company' => 'GODAI KENSETSU',               'category' => 'Steel processing operation for structure'],
            ['name' => 'PERATER, JEMUEL TABLIGAN',               'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 1', 'company' => 'GODAI KENSETSU',               'category' => 'Steel processing operation for structure'],
            ['name' => 'REBELLON, MANRICO JIAN ORCUSE',          'passport_number' => 'P2395958D', 'date_of_birth' => '14 DEC 2002', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 1', 'company' => 'SAITO KOGYO LTD',              'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'CABUGSAC, JERIC PANGANDUYON',            'passport_number' => 'P2308857D', 'date_of_birth' => '03 FEB 2002', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '11 JUN 2026', 'valid_until' => '10 JUN 2036', 'group' => 'GROUP 1', 'company' => 'SANWA GIKO',                   'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'BARTE, JOHN MARK MADAMECILA',            'passport_number' => 'P1368571C', 'date_of_birth' => '26 NOV 2004', 'place_of_birth' => 'SAN CARLOS CITY NEG OCC',   'date_of_issue' => '17 APR 2022', 'valid_until' => '20 APR 2028', 'group' => 'GROUP 1', 'company' => 'SHIZUOKA STEEL',               'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'GEMORANION, JAN HENRICH VILLACASTIN',    'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 1', 'company' => 'SHIZUOKA STEEL',               'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'OLASA, JOHN CARLO MANAGUIT',             'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 1', 'company' => 'SHIZUOKA STEEL',               'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'GAYEM, JAPHETH TABLIGAN',                'passport_number' => 'P3130013C', 'date_of_birth' => '01 OCT 2000', 'place_of_birth' => 'ILOG NEG. OCC.',            'date_of_issue' => '02 FEB 2023', 'valid_until' => '01 FEB 2033', 'group' => 'GROUP 1', 'company' => 'SHIMADA TEKKIN',               'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'SEMILLANO, KIAN NMN',                    'passport_number' => 'P2451614D', 'date_of_birth' => '20 FEB 2004', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 1', 'company' => 'SHIMADA TEKKIN',               'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'MONTEMAYOR, REY JR. PEREZ',              'passport_number' => 'P1697945D', 'date_of_birth' => '05 APR 2001', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '17 MAR 2026', 'valid_until' => '16 MAR 2036', 'group' => 'GROUP 1', 'company' => 'SHINKA KOGYO',                 'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'TUBONGBANUA, SHAME TAQUISO',             'passport_number' => 'P9268064A', 'date_of_birth' => '25 MAR 1996', 'place_of_birth' => 'HIMAMAYLAN, NEG. OCC.',     'date_of_issue' => '23 OCT 2018', 'valid_until' => '22 OCT 2028', 'group' => 'GROUP 1', 'company' => 'SHINKA KOGYO',                 'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'CORTEZ, ALJUN EVANGELIO',                'passport_number' => 'P5091292C', 'date_of_birth' => '21 OCT 2000', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '25 AUG 2023', 'valid_until' => '24 AUG 2033', 'group' => 'GROUP 1', 'company' => 'ZENTETSU',                     'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'HELLERA, KEVIN FRED ZAMBARRANO',         'passport_number' => 'P2316612D', 'date_of_birth' => '11 FEB 2004', 'place_of_birth' => 'TALISAY CITY NEG OCC',      'date_of_issue' => '12 JUN 2026', 'valid_until' => '11 JUN 2036', 'group' => 'GROUP 1', 'company' => 'ZENTETSU',                     'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'ARMAMENTO, MARK ANTHONY DEQUITO',        'passport_number' => 'P2331314D', 'date_of_birth' => '23 FEB 2001', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 1', 'company' => 'TSUKASA KENTETSU',             'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'OYCO, BRYAN UNTALAN',                    'passport_number' => 'P2952280C', 'date_of_birth' => '05 APR 1993', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '16 JAN 2023', 'valid_until' => '15 JAN 2033', 'group' => 'GROUP 1', 'company' => 'TSUKASA KENTETSU',             'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'TINGSON, STEVE TYLER MARGIN',            'passport_number' => 'P1710335D', 'date_of_birth' => '26 SEP 1998', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '18 MAR 2026', 'valid_until' => '17 MAR 2036', 'group' => 'GROUP 1', 'company' => 'TY STEEL',                     'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'VILLANUEVA, ROMY COLANTRO',              'passport_number' => 'P8285842C', 'date_of_birth' => '10 FEB 1998', 'place_of_birth' => 'HINIGARAN NEG OCC',         'date_of_issue' => '16 MAR 2024', 'valid_until' => '15 MAR 2034', 'group' => 'GROUP 1', 'company' => 'TOZUKA GUMI',                  'category' => 'Scaffolding building work'],
            ['name' => 'LEDESMA, ADRIAN SALVADOR',               'passport_number' => 'P2541085D', 'date_of_birth' => '07 FEB 2002', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '08 JUL 2026', 'valid_until' => '07 JUL 2036', 'group' => 'GROUP 1', 'company' => 'NAKASHO TEKKIN KOGYO',        'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'CANDIDO, ANDRIAN PENIANO',               'passport_number' => 'P2110772C', 'date_of_birth' => '24 JUL 1997', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '21 OCT 2022', 'valid_until' => '20 OCT 2032', 'group' => 'GROUP 1', 'company' => 'NAKAMURA KENJI',              'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'MORALES, SHAWN MICHAEL SALVADOR',        'passport_number' => 'P2150370D', 'date_of_birth' => '06 NOV 2004', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '18 MAY 2026', 'valid_until' => '17 MAY 2036', 'group' => 'GROUP 1', 'company' => 'FUKUEI KOGYO',                 'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'VILLAROSA, KLENT ARISGAR',               'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 1', 'company' => 'FUKUEI KOGYO',                 'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'DEMERIN, CHOE CANJA',                    'passport_number' => 'P2471787D', 'date_of_birth' => '03 NOV 1990', 'place_of_birth' => 'PONTEVEDRA, NEG. OCC.',     'date_of_issue' => '03 JUL 2026', 'valid_until' => '02 JUL 2036', 'group' => 'GROUP 1', 'company' => 'FUJIMI KENSETSU',              'category' => 'Scaffolding building work'],
            ['name' => 'MONCINILLA, KENNETH VALENCIA',           'passport_number' => 'P2616374D', 'date_of_birth' => '28 JAN 2000', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '15 JUL 2026', 'valid_until' => '14 JUL 2036', 'group' => 'GROUP 1', 'company' => 'FUJI YOGYO',                   'category' => 'Tiling work'],
            ['name' => 'TINASA, RUBEN JR. VILLANUEVA',           'passport_number' => 'P2316646D', 'date_of_birth' => '27 OCT 1993', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '12 JUN 2026', 'valid_until' => '14 JUN 2036', 'group' => 'GROUP 1', 'company' => 'FUJI YOGYO',                   'category' => 'Tiling work'],
            ['name' => 'FERNANDO, JOHN CHRISTIAN FRANDO',        'passport_number' => 'P2673488D', 'date_of_birth' => '08 JUL 2005', 'place_of_birth' => 'BAGO CITY',                 'date_of_issue' => '21 JUL 2026', 'valid_until' => '20 JUL 2036', 'group' => 'GROUP 1', 'company' => 'FURUSHO TEKKIN KOGYO',         'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'ORIBE, KIM RAYE CATIEMPO',               'passport_number' => 'P2714103D', 'date_of_birth' => '24 APR 1999', 'place_of_birth' => 'BAGO CITY',                 'date_of_issue' => '27 JUL 2026', 'valid_until' => '26 JUL 2036', 'group' => 'GROUP 1', 'company' => 'FURUSHO TEKKIN KOGYO',         'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'ESTITA, JHON EFREN MONASCA',             'passport_number' => 'P2448840D', 'date_of_birth' => '18 JUL 1996', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '01 JUL 2026', 'valid_until' => '30 JUN 2036', 'group' => 'GROUP 1', 'company' => 'MITSUWA',                      'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'SALAZAR, CRIS DECOSTO',                  'passport_number' => 'P2444852D', 'date_of_birth' => '06 MAR 2000', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '01 JUL 2026', 'valid_until' => '30 JUN 2036', 'group' => 'GROUP 1', 'company' => 'MITSUWA',                      'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'PRIETOS, ALGEN BAGIO',                   'passport_number' => 'P0229672C', 'date_of_birth' => '23 MAR 2003', 'place_of_birth' => 'ESCALANTE CITY',            'date_of_issue' => '25 MAY 2022', 'valid_until' => '24 MAY 2032', 'group' => 'GROUP 1', 'company' => 'MIMURA TEKKIN',                'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'VIRAY, JOHN EARL ALLERA',                'passport_number' => 'P2201324D', 'date_of_birth' => '04 APR 2004', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '26 MAY 2026', 'valid_until' => '25 MAY 2036', 'group' => 'GROUP 1', 'company' => 'MIMURA TEKKIN',                'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'PABURADA, RODOLFO JR. TAPDASAN',         'passport_number' => 'P1600951C', 'date_of_birth' => '06 JAN 1991', 'place_of_birth' => 'ISABELA NEG OCC',           'date_of_issue' => '8 SEP 2022',  'valid_until' => '07 SEP 2032', 'group' => 'GROUP 1', 'company' => 'YUEI KOGYO',                   'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'YANSON, JERRY DUMALAY',                  'passport_number' => 'P2345930D', 'date_of_birth' => '23 SEP 2002', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '17 JUN 2026', 'valid_until' => '16 JUN 2036', 'group' => 'GROUP 1', 'company' => 'YUKI TEKKIN',                  'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'ZAMORAGA, SAMMY JOHN CANTANILLA',        'passport_number' => 'P6619090C', 'date_of_birth' => '18 NOV 1993', 'place_of_birth' => 'SIPALAY NEG. OCC.',         'date_of_issue' => '06 MAR 2024', 'valid_until' => '05 MAR 2034', 'group' => 'GROUP 1', 'company' => 'YUKI TEKKIN',                  'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'NARAL, ARNIEL LAYO',                     'passport_number' => 'P5494682C', 'date_of_birth' => '31 OCT 1994', 'place_of_birth' => 'SILAY CITY',                'date_of_issue' => '12 OCT 2023', 'valid_until' => '11 OCT 2033', 'group' => 'GROUP 1', 'company' => 'YUTAKA KENSETSU',              'category' => 'Scaffolding building work'],
            ['name' => 'BAUTISTA, MARK JIMBOY NOVENO',           'passport_number' => 'P2700070D', 'date_of_birth' => '24 OCT 2000', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '24 JUL 2026', 'valid_until' => '23 JUL 2036', 'group' => 'GROUP 1', 'company' => 'Y.S.P.',                       'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'CAGUAN, IAN SOBERANO',                   'passport_number' => 'P2393049D', 'date_of_birth' => '12 MAR 2001', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 1', 'company' => 'Y.S.P.',                       'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'LOPEZ, JOHN MIKE MENDOZA',               'passport_number' => 'P2683415D', 'date_of_birth' => '06 NOV 2002', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '22 JUL 2026', 'valid_until' => '21 JUL 2036', 'group' => 'GROUP 1', 'company' => 'Y.S.P.',                       'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'DE LA TORRE, RAUL PURILLO',              'passport_number' => 'P2450407D', 'date_of_birth' => '26 DEC 1998', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 1', 'company' => 'WATANABE KOGYO',               'category' => 'Assembling reinforced rod bar work'],

            // ── GROUP 2 (55 PAX) ──────────────────────────────────────────────
            ['name' => 'BARCEBAL, JEMUEL ISON',                  'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 2', 'company' => 'AKIYAMA KOMUTEN',              'category' => 'Frame construction work'],
            ['name' => 'SALILING, ALJOHN AVILES',                'passport_number' => 'P4925439C', 'date_of_birth' => '02 NOV 1995', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '07 AUG 2023', 'valid_until' => '06 AUG 2033', 'group' => 'GROUP 2', 'company' => 'ASOU GROUP',                   'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'CANONICATO, ANDREW VILLANUEVA',          'passport_number' => 'P2562451D', 'date_of_birth' => '10 JAN 1996', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '09 JUL 2026', 'valid_until' => '08 JUL 2036', 'group' => 'GROUP 2', 'company' => 'ITSUKI KOMUTEN',               'category' => 'Frame construction work'],
            ['name' => 'MAYOR, KHENT CASTELLANO',                'passport_number' => 'P2627360D', 'date_of_birth' => '25 FEB 1996', 'place_of_birth' => 'MANAPLA , NEG. OCC.',       'date_of_issue' => '15 JUL 2026', 'valid_until' => '14 JUL 2036', 'group' => 'GROUP 2', 'company' => 'ITSUKI KOMUTEN',               'category' => 'Frame construction work'],
            ['name' => 'YEE, JETHRO NMN',                        'passport_number' => 'P2505578D', 'date_of_birth' => '29 MAR 1993', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '06 JUL 2026', 'valid_until' => '05 JUL 2036', 'group' => 'GROUP 2', 'company' => 'ITSUKI KOMUTEN',               'category' => 'Frame construction work'],
            ['name' => 'GEROLDO, JOHN LUSTRICK CAÑETE',          'passport_number' => 'P2195396D', 'date_of_birth' => '18 JAN 1995', 'place_of_birth' => 'SAGAY NEG OCC',             'date_of_issue' => '25 MAY 2026', 'valid_until' => '24 MAY 2036', 'group' => 'GROUP 2', 'company' => 'IBATETSU KOGYO',               'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'JAMANDRE, JOEL JR. SOREÑO',              'passport_number' => 'P2307253D', 'date_of_birth' => '11 SEP 2001', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '11 JUN 2026', 'valid_until' => '10 JUN 2036', 'group' => 'GROUP 2', 'company' => 'IBATETSU KOGYO',               'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'MENDOZA, MICO INOCENCIO',                'passport_number' => 'P2505574D', 'date_of_birth' => '12 JUN 2001', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '06 JUL 2026', 'valid_until' => '05 JUL 2036', 'group' => 'GROUP 2', 'company' => 'IWATETSU',                     'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'SUMADIA, JAN FREDERICK DE LA TORRE',     'passport_number' => 'P2218818D', 'date_of_birth' => '15 JAN 2003', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '27 MAY 2026', 'valid_until' => '26 MAY 2036', 'group' => 'GROUP 2', 'company' => 'IWATETSU',                     'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'ARADO, JOHN REY SAJOT',                  'passport_number' => 'P2320251D', 'date_of_birth' => '06 FEB 2002', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '15 JUN 2026', 'valid_until' => '14 JUN 2036', 'group' => 'GROUP 2', 'company' => 'IWAMI TEKKIN KOSAKUSHO',       'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'CANDIDO, JOHN MARVIN PENIANO',           'passport_number' => 'P2451610D', 'date_of_birth' => '05 NOV 1995', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 2', 'company' => 'E.M. KENSETSU',                'category' => 'Frame construction work'],
            ['name' => 'GALFO, JOHN REY NMN',                    'passport_number' => 'P2671555D', 'date_of_birth' => '15 OCT 2003', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '21 JUL 2026', 'valid_until' => '20 JUL 2036', 'group' => 'GROUP 2', 'company' => 'E.M. KENSETSU',                'category' => 'Frame construction work'],
            ['name' => 'PIALAN, RENIE BOY PAQUERA',              'passport_number' => 'P1019970B', 'date_of_birth' => '27 DEC 1995', 'place_of_birth' => 'CASTELLANA NEG OCC',        'date_of_issue' => '12 MAR 2019', 'valid_until' => '11 MAR 2029', 'group' => 'GROUP 2', 'company' => 'ONO KOGYO',                    'category' => 'Frame construction work'],
            ['name' => 'AMARILA, CHRISTONY JR. ESPARES',         'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 2', 'company' => 'KOJINSHA',                      'category' => 'Board finishing construction work'],
            ['name' => 'AMALLA, MARK HERVIN VINZON',             'passport_number' => 'P1781451C', 'date_of_birth' => '02 MAY 2002', 'place_of_birth' => 'SIPALAY NEG. OCC.',         'date_of_issue' => '24 SEP 2022', 'valid_until' => '23 SEP 2032', 'group' => 'GROUP 2', 'company' => 'GOTO KOGYO',                   'category' => 'Board finishing construction work'],
            ['name' => 'MENDOZA, JOLYN ALIT',                    'passport_number' => 'P2700100D', 'date_of_birth' => '04 APR 2003', 'place_of_birth' => 'CANDONI, NEG. OCC.',        'date_of_issue' => '24 JUL 2026', 'valid_until' => '23 JUL 2036', 'group' => 'GROUP 2', 'company' => 'GOTO KOGYO',                   'category' => 'Board finishing construction work'],
            ['name' => 'RUFINO, ROGELIO JR. VILLAHERMOSA',       'passport_number' => 'P1325841D', 'date_of_birth' => '01 JUL 1996', 'place_of_birth' => 'LA CARLOTA CITY',           'date_of_issue' => '27 JAN 2026', 'valid_until' => '26 JAN 2036', 'group' => 'GROUP 2', 'company' => 'SAKAI TEKKEN',                 'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'CIBICO, ROMELL DELGADO',                 'passport_number' => 'P2102568D', 'date_of_birth' => '12 OCT 1992', 'place_of_birth' => 'SILAY CITY',                'date_of_issue' => '12 MAY 2026', 'valid_until' => '11 MAY 2036', 'group' => 'GROUP 2', 'company' => 'SHINOZAKI KOGYO',              'category' => 'Precast concrete manufacturing work'],
            ['name' => 'MEDALLA, KENNETH DEBARBA',               'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'SILAY CITY',                'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 2', 'company' => 'SHINOZAKI KOGYO',              'category' => 'Precast concrete manufacturing work'],
            ['name' => 'ABALONA, ANGELO ARREGLADO',              'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 2', 'company' => 'SYUKEN',                       'category' => 'Board finishing construction work'],
            ['name' => 'ENCARGES, MARTIN NMN',                   'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 2', 'company' => 'SYUKEN',                       'category' => 'Board finishing construction work'],
            ['name' => 'MALACAO, RODRIGO JR. MORTA',             'passport_number' => 'P2271956D', 'date_of_birth' => '03 OCT 1994', 'place_of_birth' => 'ILOG NEG OCC',              'date_of_issue' => '01 JUN 2026', 'valid_until' => '31 MAY 2036', 'group' => 'GROUP 2', 'company' => 'SYUKEN',                       'category' => 'Board finishing construction work'],
            ['name' => 'PEÑA, ALBERT JR. LINGAYA',               'passport_number' => 'P2171090D', 'date_of_birth' => '14 APR 2000', 'place_of_birth' => 'LAMBUNAO ILOILO',           'date_of_issue' => '20 MAY 2026', 'valid_until' => '19 MAY 2036', 'group' => 'GROUP 2', 'company' => 'SYUKEN',                       'category' => 'Board finishing construction work'],
            ['name' => 'SILLADOR, RHUMED OCCEÑOLA',              'passport_number' => 'P2319046D', 'date_of_birth' => '10 JUL 1994', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '15 JUN 2026', 'valid_until' => '14 JUN 2036', 'group' => 'GROUP 2', 'company' => 'SYUKEN',                       'category' => 'Board finishing construction work'],
            ['name' => 'CRUZ, JOSEPH NMN',                       'passport_number' => 'P1777138D', 'date_of_birth' => '01 SEP 1997', 'place_of_birth' => 'SAN CARLOS NEG OCC',        'date_of_issue' => '07 APR 2026', 'valid_until' => '06 APR 2036', 'group' => 'GROUP 2', 'company' => 'SUZUKI',                       'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'DIAZ, RIGOR TENORIO',                    'passport_number' => 'P2450509D', 'date_of_birth' => '11 MAR 1995', 'place_of_birth' => 'LA CASTILLANA, NEG. OCC',   'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 2', 'company' => 'SUZUTAKA',                     'category' => 'Frame construction work'],
            ['name' => 'PANES, KEVIN CASTILLO',                  'passport_number' => 'P2981963C', 'date_of_birth' => '21 MAR 1993', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '18 JAN 2023', 'valid_until' => '17 JAN 2033', 'group' => 'GROUP 2', 'company' => 'SUZUTAKA',                     'category' => 'Frame construction work'],
            ['name' => 'CELEZ, MICHAEL SANTILLAN',               'passport_number' => 'P2454192D', 'date_of_birth' => '24 APR 1999', 'place_of_birth' => 'CADIZ CITY',                'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 2', 'company' => 'TAKAYOSHI',                    'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'MAGTAHAS, KYLE PACIENTE',                'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'CADIZ CITY',                'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 2', 'company' => 'TAKAYOSHI',                    'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'AMARO, NOEL LUMIRAN',                    'passport_number' => 'P1859033D', 'date_of_birth' => '16 NOV 1992', 'place_of_birth' => 'SIPALAY CITY NEG OCC',      'date_of_issue' => '14 APR 2026', 'valid_until' => '13 APR 2036', 'group' => 'GROUP 2', 'company' => 'TSUKASA KOGYOSHO',             'category' => 'Welding'],
            ['name' => 'ALVAREZ, AIKENS CORDOVA',                'passport_number' => 'P2482661D', 'date_of_birth' => '30 APR 2001', 'place_of_birth' => 'BAGO CITY',                 'date_of_issue' => '04 JUL 2026', 'valid_until' => '03 JUL 2036', 'group' => 'GROUP 2', 'company' => 'NAGASHIMA GUMI',               'category' => 'Frame construction work'],
            ['name' => 'BUT-OY, MIKE VISTAR',                    'passport_number' => 'P2361408D', 'date_of_birth' => '29 OCT 1997', 'place_of_birth' => 'SAGAY CITY',                'date_of_issue' => '18 JUN 2026', 'valid_until' => '17 JUN 2036', 'group' => 'GROUP 2', 'company' => 'NAGASHIMA GUMI',               'category' => 'Frame construction work'],
            ['name' => 'BUGNA, DARRIEN SAMSON',                  'passport_number' => 'P2371134D', 'date_of_birth' => '15 OCT 1994', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '22 JUN 2026', 'valid_until' => '21 JUN 2036', 'group' => 'GROUP 2', 'company' => 'NISSHO KOMUTEN',               'category' => 'Frame construction work'],
            ['name' => 'HERRERA, FERDINAND BACONG',              'passport_number' => 'P2201841D', 'date_of_birth' => '27 FEB 2003', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '26 MAY 2026', 'valid_until' => '25 MAY 2036', 'group' => 'GROUP 2', 'company' => 'NISSHO KOMUTEN',               'category' => 'Frame construction work'],
            ['name' => 'JAVA, MARK IVAN SINGCOY',                'passport_number' => 'P8840398B', 'date_of_birth' => '31 JUL 2001', 'place_of_birth' => 'SILAY CITY',                'date_of_issue' => '03 FEB 2022', 'valid_until' => '02 FEB 2032', 'group' => 'GROUP 2', 'company' => 'NISSHO KOMUTEN',               'category' => 'Frame construction work'],
            ['name' => 'BAJAR, JINEL TADINA',                    'passport_number' => 'P1876840D', 'date_of_birth' => '21 JUN 1995', 'place_of_birth' => 'M PADILLA NEG OCC',         'date_of_issue' => '15 APR 2026', 'valid_until' => '14 APR 2036', 'group' => 'GROUP 2', 'company' => 'HATANAKA',                     'category' => 'Frame construction work'],
            ['name' => 'FERNANDEZ, LESTER DELA PAZ',             'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 2', 'company' => 'HANASHIMA KOGYO',              'category' => 'Welding'],
            ['name' => 'BAYLON, BOBBY VILLASES',                 'passport_number' => 'P2395801D', 'date_of_birth' => '05 DEC 2003', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 2', 'company' => 'MARUTETSU KASETSU',            'category' => 'Scaffolding building work'],
            ['name' => 'LIBRES, ELMER BELARDO',                  'passport_number' => 'P8917682C', 'date_of_birth' => '02 NOV 1991', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '03 FEB 2025', 'valid_until' => '02 FEB 2035', 'group' => 'GROUP 2', 'company' => 'MARUTETSU KASETSU',            'category' => 'Scaffolding building work'],
            ['name' => 'LIMA, RYAN CHRISTOPHER NUÑEZ',           'passport_number' => 'P2675899D', 'date_of_birth' => '27 NOV 1997', 'place_of_birth' => 'LA CARLOTA CITY',           'date_of_issue' => '21 JUL 2026', 'valid_until' => '20 JUL 2036', 'group' => 'GROUP 2', 'company' => 'MARUTETSU KASETSU',            'category' => 'Scaffolding building work'],
            ['name' => 'ALLES, LODER VENIEGAS',                  'passport_number' => 'P1550178D', 'date_of_birth' => '12 JUL 1991', 'place_of_birth' => 'PULUPANDAN NEG OCC',        'date_of_issue' => '20 FEB 2026', 'valid_until' => '19 FEB 2036', 'group' => 'GROUP 2', 'company' => 'MIZUHO',                       'category' => 'Board finishing construction work'],
            ['name' => 'ROPERO, JAY TUANDO',                     'passport_number' => 'P3880634B', 'date_of_birth' => '12 AUG 1991', 'place_of_birth' => 'MEYCAUAYAN BUL',            'date_of_issue' => '18 NOV 2019', 'valid_until' => '17 NOV 2029', 'group' => 'GROUP 2', 'company' => 'MIZUHO',                       'category' => 'Board finishing construction work'],
            ['name' => 'COLANGOY, JOHN PAUL GENTILIZO',          'passport_number' => 'P2320258D', 'date_of_birth' => '03 OCT 1996', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '15 JUN 2026', 'valid_until' => '14 JUN 2036', 'group' => 'GROUP 2', 'company' => 'MINE TEKKIN KOGYO',            'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'ROQUERO, JONIL GENABOGA',                'passport_number' => 'P0211743B', 'date_of_birth' => '12 FEB 1991', 'place_of_birth' => 'BAGO CITY',                 'date_of_issue' => '12 JAN 2019', 'valid_until' => '11 JAN 2029', 'group' => 'GROUP 2', 'company' => 'MINE TEKKIN KOGYO',            'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'GARCIA, REEN LAURENCE NMN',              'passport_number' => 'P5900758C', 'date_of_birth' => '09 NOV 2002', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '09 NOV 2023', 'valid_until' => '08 NOV 2033', 'group' => 'GROUP 2', 'company' => 'YASUMOTO KOGYO',               'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'SALDO, JAYVERSON PRADO',                 'passport_number' => 'P1516077D', 'date_of_birth' => '13 DEC 1996', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '17 FEB 2026', 'valid_until' => '16 FEB 2036', 'group' => 'GROUP 2', 'company' => 'YAMAO KENSETSU',               'category' => 'Scaffolding building work'],
            ['name' => 'ACUPAN, JAY SADIO',                      'passport_number' => 'P1712741D', 'date_of_birth' => '07 AUG 2000', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '19 MAR 2026', 'valid_until' => '18 MAR 2036', 'group' => 'GROUP 2', 'company' => 'YAMASHITA',                    'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'PRE-IRA, FRANZEN BAYLON',                'passport_number' => 'P2390748D', 'date_of_birth' => '04 DEC 2005', 'place_of_birth' => 'HIMAMAYLAN CITY',           'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 2', 'company' => 'YAMASHITA',                    'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'SANCHO, JORUS NMN',                      'passport_number' => 'P2331085D', 'date_of_birth' => '01 DEC 2001', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 2', 'company' => 'YAMASHITA',                    'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'GAJO, EDGAR JR. DOMINGO',                'passport_number' => 'P2764677D', 'date_of_birth' => '31 JUL 1994', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '03 AUG 2026', 'valid_until' => '02 AUG 2036', 'group' => 'GROUP 2', 'company' => 'YAMAMOTO SHOTEN',              'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'CAJULAO, MARK LOUIE EVANGELIO',          'passport_number' => 'P2338089D', 'date_of_birth' => '09 SEP 2001', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 2', 'company' => 'YAMAMOTO SHOTEN',              'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'POSTRADO, ZARY LICO',                    'passport_number' => 'P2505571D', 'date_of_birth' => '22 AUG 1997', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '06 JUL 2026', 'valid_until' => '05 JUL 2036', 'group' => 'GROUP 2', 'company' => 'YAMAMOTO SHOTEN',              'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'ANESCO, JOHN ALDRIN NMN',                'passport_number' => 'P1476088D', 'date_of_birth' => '28 DEC 1998', 'place_of_birth' => 'SILAY CITY',                'date_of_issue' => '13 FEB 2026', 'valid_until' => '12 FEB 2036', 'group' => 'GROUP 2', 'company' => 'YAMAMOTO TEKKIN KOGYO',        'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'MARIANO, JASPER ALLAS',                  'passport_number' => 'P2565030D', 'date_of_birth' => '25 MAY 2002', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '09 JUL 2026', 'valid_until' => '08 JUL 2036', 'group' => 'GROUP 2', 'company' => 'YAMAMOTO TEKKIN KOGYO',        'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'MORIN, BERNIE CARBA',                    'passport_number' => 'P9613051C', 'date_of_birth' => '01 JUN 2000', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '14 MAY 2025', 'valid_until' => '13 MAY 2035', 'group' => 'GROUP 2', 'company' => 'YAMAMOTO TEKKIN KOGYO',        'category' => 'Assembling reinforced rod bar work'],

            // ── GROUP 3 (50 PAX) ──────────────────────────────────────────────
            ['name' => 'BOCALING, ELVEN JOHN ROMA',              'passport_number' => 'P2299700C', 'date_of_birth' => '13 DEC 1995', 'place_of_birth' => 'VALLADOLID NEG OCC',        'date_of_issue' => '08 NOV 2022', 'valid_until' => '07 NOV 2032', 'group' => 'GROUP 3', 'company' => 'ARAI KOGYO',                    'category' => 'Precast concrete manufacturing work'],
            ['name' => 'DELOSA, JILAND SORIANO',                 'passport_number' => 'P2415688D', 'date_of_birth' => '28 JAN 2002', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '30 JUN 2026', 'valid_until' => '29 JUN 2036', 'group' => 'GROUP 3', 'company' => 'ARAI KOGYO',                    'category' => 'Precast concrete manufacturing work'],
            ['name' => 'TRINILLA, JOHN RODOLP CORDOVA',          'passport_number' => 'P2543484D', 'date_of_birth' => '23 SEP 2002', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '08 JUL 2026', 'valid_until' => '07 JUL 2036', 'group' => 'GROUP 3', 'company' => 'ARAI KOGYO',                    'category' => 'Precast concrete manufacturing work'],
            ['name' => 'JARCE, KEVIN FALCO',                     'passport_number' => 'P2143945D', 'date_of_birth' => '25 NOV 1995', 'place_of_birth' => 'ILOG NEG OCC',              'date_of_issue' => '18 MAY 2026', 'valid_until' => '17 MAY 2036', 'group' => 'GROUP 3', 'company' => 'ITAKURA KOMUTEN',              'category' => 'Frame construction work'],
            ['name' => 'MOJARES, ALJUN TANGUB',                  'passport_number' => 'P2285347D', 'date_of_birth' => '24 JAN 1997', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '09 JUN 2026', 'valid_until' => '08 JUN 2036', 'group' => 'GROUP 3', 'company' => 'ITAKURA KOMUTEN',              'category' => 'Frame construction work'],
            ['name' => 'MALIBONG, DAVE ADRIANE DAYOT',           'passport_number' => 'P0772351D', 'date_of_birth' => '31 JAN 2001', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '27 OCT 2025', 'valid_until' => '26 OCT 2035', 'group' => 'GROUP 3', 'company' => 'KAKO CENTER HOKUBU',           'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'PACHORO, JOEMAR TUASON',                 'passport_number' => 'P2505561D', 'date_of_birth' => '22 SEP 1993', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '06 JUL 2026', 'valid_until' => '05 JUL 2036', 'group' => 'GROUP 3', 'company' => 'KAKO CENTER HOKUBU',           'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'PAGUNSAN, EURRY REDAMA',                 'passport_number' => 'P2624513D', 'date_of_birth' => '20 MAY 2002', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '15 JUL 2026', 'valid_until' => '14 JUL 2036', 'group' => 'GROUP 3', 'company' => 'KAKO CENTER HOKUBU',           'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'LASTRADO, ALFIE',                        'passport_number' => 'P3623891C', 'date_of_birth' => '12 JUN 1999', 'place_of_birth' => 'BINALBAGAN NEG OCC',        'date_of_issue' => '20 MAR 2023', 'valid_until' => '19 MAR 2033', 'group' => 'GROUP 3', 'company' => 'KAZUSHIN',                     'category' => 'Steel processing operation for structure'],
            ['name' => 'RODRIGO, LOUIE BRYAN MONTEROYO',         'passport_number' => 'P2338115D', 'date_of_birth' => '23 JUN 2004', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 3', 'company' => 'KAZUSHIN',                     'category' => 'Steel processing operation for structure'],
            ['name' => 'AYUNGON, EDGAR ALAN ESTEBAN',            'passport_number' => 'P4953991C', 'date_of_birth' => '03 SEP 1990', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '10 AUG 2023', 'valid_until' => '09 AUG 2033', 'group' => 'GROUP 3', 'company' => 'KYOSHIN',                      'category' => 'Precast concrete manufacturing work'],
            ['name' => 'SINGUELAS, RENE JR. TUBAL',              'passport_number' => 'P2293212D', 'date_of_birth' => '13 NOV 1990', 'place_of_birth' => 'BAGO CITY',                 'date_of_issue' => '10 JUN 2026', 'valid_until' => '09 JUN 2036', 'group' => 'GROUP 3', 'company' => 'KYOSHIN',                      'category' => 'Precast concrete manufacturing work'],
            ['name' => 'DADO, RON ALBERT QUIATCHON',             'passport_number' => 'P8305376C', 'date_of_birth' => '24 MAY 2000', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '04 NOV 2024', 'valid_until' => '03 NOV 2034', 'group' => 'GROUP 3', 'company' => 'KURIHAMA TEKKIN',              'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'DAGOHOY, CHRISTOPHER FERNANDEZ',         'passport_number' => 'P2613951D', 'date_of_birth' => '05 JUL 2003', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '15 JUL 2026', 'valid_until' => '14 JUL 2036', 'group' => 'GROUP 3', 'company' => 'KURIHAMA TEKKIN',              'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'LUMAWAG, PETER MAHINAY',                 'passport_number' => 'P1668026D', 'date_of_birth' => '11 OCT 1997', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '11 MAR 2026', 'valid_until' => '10 MAR 2036', 'group' => 'GROUP 3', 'company' => 'KURIHAMA TEKKIN',              'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'TONDO, WILMIL ACOSTA',                   'passport_number' => 'P2562403D', 'date_of_birth' => '02 APR 2004', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '09 JUL 2026', 'valid_until' => '08 JUL 2036', 'group' => 'GROUP 3', 'company' => 'KURIHAMA TEKKIN',              'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'GANANCIAL, BENEDICK TICAR',              'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 3', 'company' => 'SATO KOGYO',                   'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'GUMAWA, ARLON ALOJADO',                  'passport_number' => 'P2515854D', 'date_of_birth' => '08 OCT 1996', 'place_of_birth' => 'LAUA-AN ANTIQUE',           'date_of_issue' => '07 JUL 2026', 'valid_until' => '06 JUL 2036', 'group' => 'GROUP 3', 'company' => 'SATO KOGYO',                   'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'ABAS, EPIFANIO GALVEZ',                  'passport_number' => 'P2237461D', 'date_of_birth' => '07 APR 2003', 'place_of_birth' => 'ILOG NEG OCC',              'date_of_issue' => '27 MAY 2026', 'valid_until' => '31 MAY 2036', 'group' => 'GROUP 3', 'company' => 'SHINODA GUMI',                 'category' => 'Frame construction work'],
            ['name' => 'ECHEMANE, JUNBERT RUALES',               'passport_number' => 'P1953936D', 'date_of_birth' => '12 MAR 1995', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '24 APR 2026', 'valid_until' => '23 APR 2036', 'group' => 'GROUP 3', 'company' => 'SHINODA GUMI',                 'category' => 'Frame construction work'],
            ['name' => 'SOLUTA, AL GIBSON CORROS',               'passport_number' => 'P1160861D', 'date_of_birth' => '23 AUG 2000', 'place_of_birth' => 'CASTELLANA NEG OCC',        'date_of_issue' => '05 JAN 2026', 'valid_until' => '04 JAN 2036', 'group' => 'GROUP 3', 'company' => 'SHINODA GUMI',                 'category' => 'Frame construction work'],
            ['name' => 'GUANSING, JONEL TONGCUA',                'passport_number' => 'P7433763B', 'date_of_birth' => '09 DEC 1991', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '19 AUG 2021', 'valid_until' => '18 AUG 2031', 'group' => 'GROUP 3', 'company' => 'SHIMURA KOGYO',                'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'MAQUILLA, ARIES PANALIGAN',              'passport_number' => 'P2281097D', 'date_of_birth' => '23 SEP 1991', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '08 JUN 2026', 'valid_until' => '07 JUN 2036', 'group' => 'GROUP 3', 'company' => 'SHIMURA KOGYO',                'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'FALCO, ARNOLD CALUGAS',                  'passport_number' => 'P2605294D', 'date_of_birth' => '20 OCT 1992', 'place_of_birth' => 'PANGANTUCAN BUKIDNON',      'date_of_issue' => '14 JUL 2026', 'valid_until' => '13 JUL 2036', 'group' => 'GROUP 3', 'company' => 'SHIYU KOMUTEN',                'category' => 'Frame construction work'],
            ['name' => 'MAQUILLA, JHONARD FALCO',                'passport_number' => 'P1509917D', 'date_of_birth' => '27 SEP 1989', 'place_of_birth' => 'MALAYBALAY BKN',            'date_of_issue' => '17 FEB 2026', 'valid_until' => '16 FEB 2036', 'group' => 'GROUP 3', 'company' => 'SHIYU KOMUTEN',                'category' => 'Frame construction work'],
            ['name' => 'SAMAÑON, HOLDEN MACIADO',                'passport_number' => 'P2397459D', 'date_of_birth' => '09 MAY 1989', 'place_of_birth' => 'MANAPLA NEG OCC',           'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 3', 'company' => 'SHIYU KOMUTEN',                'category' => 'Frame construction work'],
            ['name' => 'SUGUILON, SEAN TAGAMTAM',                'passport_number' => 'P2240096D', 'date_of_birth' => '22 NOV 1995', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '01 JUN 2026', 'valid_until' => '31 MAY 2036', 'group' => 'GROUP 3', 'company' => 'SHIYU KOMUTEN',                'category' => 'Frame construction work'],
            ['name' => 'EVANGELISTA, JOHN PAUL BALDIA',          'passport_number' => 'P0075252C', 'date_of_birth' => '17 APR 2000', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '14 MAY 2022', 'valid_until' => '13 MAY 2032', 'group' => 'GROUP 3', 'company' => 'SOWA KOGYO',                   'category' => 'Frame construction work'],
            ['name' => 'AVELINO, RUSTOM PAGUNSAN',               'passport_number' => 'P2494614D', 'date_of_birth' => '18 MAR 1996', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '06 JUL 2026', 'valid_until' => '05 JUL 2036', 'group' => 'GROUP 3', 'company' => 'TAMA TEKKIN',                  'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'MANGANA, ARIS FABUNA',                   'passport_number' => 'P2326808D', 'date_of_birth' => '13 FEB 1998', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 3', 'company' => 'TAMA TEKKIN',                  'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'SALDO, WAREN ILIGAN',                    'passport_number' => 'P2415619D', 'date_of_birth' => '17 SEP 2002', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '30 JUN 2026', 'valid_until' => '29 JUN 2036', 'group' => 'GROUP 3', 'company' => 'TAMA TEKKIN',                  'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'ASENITA, MARK ANTHONY ESPINEL',          'passport_number' => 'P5435529B', 'date_of_birth' => '01 NOV 1992', 'place_of_birth' => 'MANILA',                    'date_of_issue' => '26 AUG 2020', 'valid_until' => '25 AUG 2030', 'group' => 'GROUP 3', 'company' => 'T.FACTORY',                    'category' => 'Scaffolding building work'],
            ['name' => 'GANANCIAL, JOSE RONALD JR. SIAO',        'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 3', 'company' => 'T.FACTORY',                    'category' => 'Scaffolding building work'],
            ['name' => 'ARCILLAS, JAKE FRANCISCO',               'passport_number' => 'P2344202D', 'date_of_birth' => '19 DEC 1997', 'place_of_birth' => 'CASTELLANA NEG OCC',        'date_of_issue' => '17 JUN 2026', 'valid_until' => '16 JUN 2036', 'group' => 'GROUP 3', 'company' => 'TOEI KOGYO',                   'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'LACHICA, PRINCE CEDRIX TONDAG',          'passport_number' => 'P2454580D', 'date_of_birth' => '02 FEB 2004', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 3', 'company' => 'HAMABE TEKKIN KOGYO',          'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'TAGUAS, BENJIE PALMA',                   'passport_number' => 'P2337490D', 'date_of_birth' => '18 JUL 2000', 'place_of_birth' => 'CAUAYAN NEG. OCC.',         'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 3', 'company' => 'HAMABE TEKKIN KOGYO',          'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'RELLENTE, LEOMER JOHN LUMAWAG',          'passport_number' => 'P1524269D', 'date_of_birth' => '17 OCT 2000', 'place_of_birth' => 'DUEÑAS ILOILO',             'date_of_issue' => '18 FEB 2026', 'valid_until' => '17 FEB 2036', 'group' => 'GROUP 3', 'company' => 'HAND ARC',                     'category' => 'Board finishing construction work'],
            ['name' => 'SAGANG, DANNY',                          'passport_number' => 'P4998957C', 'date_of_birth' => '30 SEP 1997', 'place_of_birth' => 'SAGAY CITY',                'date_of_issue' => '15 AUG 2023', 'valid_until' => '14 AUG 2033', 'group' => 'GROUP 3', 'company' => 'HAND ARC',                     'category' => 'Board finishing construction work'],
            ['name' => 'SEBUYANA, FELIX PACTO',                  'passport_number' => 'P8269271C', 'date_of_birth' => '05 DEC 1995', 'place_of_birth' => 'PONTEVEDRA NEG OCC',        'date_of_issue' => '29 OCT 2024', 'valid_until' => '28 OCT 2034', 'group' => 'GROUP 3', 'company' => 'HAND ARC',                     'category' => 'Board finishing construction work'],
            ['name' => 'ABASOLA, FRANCE VILLA',                  'passport_number' => 'P2683632D', 'date_of_birth' => '02 MAR 2002', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '22 JUL 2026', 'valid_until' => '21 JUL 2036', 'group' => 'GROUP 3', 'company' => 'FORCE ONE',                    'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'BIONAT, JOHN PAUL DE LA TORRE',          'passport_number' => 'P2360190D', 'date_of_birth' => '07 FEB 2003', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '17 JUN 2026', 'valid_until' => '16 JUN 2036', 'group' => 'GROUP 3', 'company' => 'FORCE ONE',                    'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'TONDO, RANDALL PHILLIP JOHN ESTAPON',    'passport_number' => 'P2449892D', 'date_of_birth' => '10 OCT 2001', 'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 3', 'company' => 'FORCE ONE',                    'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'BAGASINA, PIOLO NAVARRO',                'passport_number' => null,        'date_of_birth' => null,          'place_of_birth' => 'BACOLOD CITY',              'date_of_issue' => null,          'valid_until' => null,          'group' => 'GROUP 3', 'company' => 'MAJITETSU',                    'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'TAYCO, CHRISTIAN KEN JAVELONA',          'passport_number' => 'P4605459C', 'date_of_birth' => '23 APR 2000', 'place_of_birth' => 'MURCIA NEG OCC',           'date_of_issue' => '05 JUL 2023', 'valid_until' => '04 JUL 2033', 'group' => 'GROUP 3', 'company' => 'MAJITETSU',                    'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'CALVEZ, RONEL VICENTE',                  'passport_number' => 'P2395877D', 'date_of_birth' => '08 APR 2001', 'place_of_birth' => 'ISABELA, NEG. OCC.',        'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 3', 'company' => 'MIKUNI',                       'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'PABILLORE, KERT JUDE SIANSON',           'passport_number' => 'P1833042D', 'date_of_birth' => '23 JUN 1994', 'place_of_birth' => 'ISABELA NEG OCC',           'date_of_issue' => '11 APR 2026', 'valid_until' => '10 APR 2036', 'group' => 'GROUP 3', 'company' => 'MIKUNI',                       'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'REGLA, MARVIN GARCIA',                   'passport_number' => 'P2397458D', 'date_of_birth' => '10 JAN 2004', 'place_of_birth' => 'ISABELA, NEG. OCC.',        'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 3', 'company' => 'MIKUNI',                       'category' => 'Assembling reinforced rod bar work'],
            ['name' => 'BELLOIJAN, RICKY ABELAY',                'passport_number' => 'P2724172D', 'date_of_birth' => '06 NOV 1999', 'place_of_birth' => 'SILAY',                     'date_of_issue' => '28 JUL 2026', 'valid_until' => '27 JUL 2036', 'group' => 'GROUP 3', 'company' => 'YAMASHITA KOGYO',              'category' => 'Board finishing construction work'],
            ['name' => 'JUNGCO, RICARDO JR. CADUT',              'passport_number' => 'P1710311D', 'date_of_birth' => '17 JUN 2001', 'place_of_birth' => 'M PADILLA NEG OCC',         'date_of_issue' => '18 MAR 2026', 'valid_until' => '17 MAR 2036', 'group' => 'GROUP 3', 'company' => 'YAMASHITA KOGYO',              'category' => 'Board finishing construction work'],
            ['name' => 'MANDOLADO, ROEL JR. FERNANDEZ',          'passport_number' => 'P4031999C', 'date_of_birth' => '13 APR 1999', 'place_of_birth' => 'MURCIA, NEG. OCC.',         'date_of_issue' => '03 MAY 2023', 'valid_until' => '02 MAY 2033', 'group' => 'GROUP 3', 'company' => 'YAMASHITA KOGYO',              'category' => 'Board finishing construction work'],
        ];
    }
}
