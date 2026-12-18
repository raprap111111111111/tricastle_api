<?php

namespace Database\Seeders;

use App\Enums\ApplicantStatus;
use App\Enums\BatchStatus;
use App\Models\Applicant;
use App\Models\Batch;
use App\Models\BatchGroup;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ImportBatch47ApplicantsSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            // ── 1. Find existing Batch 47 (including soft-deleted) or create it ──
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

            // ── 2. Clean previous Batch 47 applicants and pivot records ──────────
            $oldApplicantIds = DB::table('applicant_batches')
                ->where('batch_id', $batch->id)
                ->pluck('applicant_id');

            DB::table('applicant_batches')->where('batch_id', $batch->id)->delete();

            if ($oldApplicantIds->isNotEmpty()) {
                Applicant::withTrashed()
                    ->whereIn('id', $oldApplicantIds)
                    ->where('email', 'LIKE', '%@batch47.tricastle.ph')
                    ->forceDelete();
            }

            // Also remove any dangling placeholder emails from previous runs
            Applicant::withTrashed()
                ->where('email', 'LIKE', '%@batch47.tricastle.ph')
                ->forceDelete();

            // ── 3. Find or Create Batch Groups ─────────────────────────────────
            $groupDefinitions = [
                'GROUP 1' => ['color' => '#2563EB', 'max_slots' => 60],
                'GROUP 2' => ['color' => '#16A34A', 'max_slots' => 60],
                'GROUP 3' => ['color' => '#D97706', 'max_slots' => 60],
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

            // ── 4. Import all 153 Applicants ───────────────────────────────────
            $records = $this->getBatch47Data();
            $importedCount = 0;

            foreach ($records as $index => $row) {
                $passportNumber = trim($row['passport_number'] ?? '');
                $rawName        = trim($row['name'] ?? '');
                $groupKey       = strtoupper(trim($row['group'] ?? 'GROUP 1'));
                $targetGroup    = $groups[$groupKey] ?? $groups['GROUP 1'];

                if (empty($rawName)) {
                    continue;
                }

                $parsedName  = $this->parseFilipinoName($rawName);
                $dateOfIssue = $this->parseDate($row['date_of_issue'] ?? null);
                $validUntil  = $this->parseDate($row['valid_until'] ?? null);

                $sanitizedFirst   = strtolower(preg_replace('/[^a-z0-9]/i', '', $parsedName['first_name']));
                $sanitizedLast    = strtolower(preg_replace('/[^a-z0-9]/i', '', $parsedName['last_name']));
                $uniqueNumber     = str_pad($index + 1, 3, '0', STR_PAD_LEFT);
                $placeholderEmail = "{$sanitizedFirst}.{$sanitizedLast}.{$uniqueNumber}@batch47.tricastle.ph";

                $applicant = Applicant::create([
                    'applicant_code'            => Applicant::generateUniqueCode(),
                    'first_name'                => $parsedName['first_name'],
                    'middle_name'               => $parsedName['middle_name'],
                    'last_name'                 => $parsedName['last_name'],
                    'suffix'                    => $parsedName['suffix'],
                    'email'                     => $placeholderEmail,
                    'birthplace'                => trim($row['place_of_birth'] ?? ''),
                    'passport_number'           => $passportNumber ?: null,
                    'passport_issue_date'       => $dateOfIssue,
                    'passport_expiry'           => $validUntil,
                    'passport_expiration_date'  => $validUntil,
                    'applied_position'          => 'Technical Intern Trainee',
                    'status'                    => ApplicantStatus::FinalList,
                    'final_listed_at'           => now(),
                    'willing_to_be_deployed'    => true,
                    'japan_deployment_ready'    => true,
                ]);

                DB::table('applicant_batches')->updateOrInsert(
                    [
                        'applicant_id' => $applicant->id,
                        'batch_id'     => $batch->id,
                    ],
                    [
                        'batch_group_id' => $targetGroup->id,
                        'status'         => 'accepted',
                        'assigned_at'    => now(),
                        'accepted_at'    => now(),
                        'created_at'     => now(),
                        'updated_at'     => now(),
                    ]
                );

                $importedCount++;
            }

            $this->command?->info("Successfully imported all {$importedCount} applicants into Batch #{$batch->batch_number} (ID: {$batch->id}).");
        });
    }

    private function parseFilipinoName(string $fullName): array
    {
        $parts = explode(',', $fullName, 2);

        $lastName   = trim($parts[0] ?? '');
        $restOfName = trim($parts[1] ?? '');

        $suffix     = null;
        $middleName = null;
        $firstName  = $restOfName;

        $knownSuffixes = ['JR.', 'JR', 'SR.', 'SR', 'III', 'II', 'IV', 'V'];

        if (str_contains($restOfName, ',')) {
            $subParts = array_map('trim', explode(',', $restOfName));
            $firstName = $subParts[0];
            $restOfName = implode(' ', array_slice($subParts, 1));
        }

        $tokens = preg_split('/\s+/', $restOfName);
        $cleanTokens = [];

        foreach ($tokens as $token) {
            $upperToken = strtoupper(trim($token));
            if (in_array($upperToken, $knownSuffixes, true)) {
                $suffix = $upperToken;
            } elseif ($upperToken === 'NMN' || $upperToken === 'NO MIDDLE NAME') {
                continue;
            } else {
                $cleanTokens[] = $token;
            }
        }

        if (count($cleanTokens) > 1) {
            $middleName = array_pop($cleanTokens);
            $firstName  = implode(' ', $cleanTokens);
        } elseif (count($cleanTokens) === 1) {
            $firstName  = $cleanTokens[0];
            $middleName = null;
        }

        return [
            'first_name'  => ucwords(strtolower($firstName)),
            'middle_name' => $middleName ? ucwords(strtolower($middleName)) : null,
            'last_name'   => ucwords(strtolower($lastName)),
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
            // ── GROUP 1 (51 records) ──────────────────────────────────────────
            ['name' => 'ACOSTA, CLOUIE NMN', 'passport_number' => 'P3154551C', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '03 FEB 2023', 'valid_until' => '02 FEB 2033', 'group' => 'GROUP 1'],
            ['name' => 'ARMAMENTO, MARK ANTHONY DEQUITO', 'passport_number' => 'P2331314D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'ARTIGOSA, CLARENCE TUBAL', 'passport_number' => 'P2331312D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'BANAYLO, LUWEL JOHN ROCABERTE', 'passport_number' => 'P2415700D', 'place_of_birth' => 'VICTORIAS CITY', 'date_of_issue' => '30 JUN 2026', 'valid_until' => '29 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'BARTE, JOHN MARK MADAMECILA', 'passport_number' => 'P1368571C', 'place_of_birth' => 'SAN CARLOS CITY NEG OCC', 'date_of_issue' => '17 APR 2022', 'valid_until' => '20 APR 2028', 'group' => 'GROUP 1'],
            ['name' => 'BAUTISTA, MARK JIMBOY NOVENO', 'passport_number' => 'P2700070D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '24 JUL 2026', 'valid_until' => '23 JUL 2036', 'group' => 'GROUP 1'],
            ['name' => 'CABUGSAC, JERIC PANGANDUYON', 'passport_number' => 'P2308857D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '11 JUN 2026', 'valid_until' => '10 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'CAGUAN, IAN SOBERANO', 'passport_number' => 'P2393049D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'CANDIDO, ANDRIAN PENIANO', 'passport_number' => 'P2110772C', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '21 OCT 2022', 'valid_until' => '20 OCT 2032', 'group' => 'GROUP 1'],
            ['name' => 'CARBOS, FERLAND JOHN ROSAL', 'passport_number' => 'P1833045D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '11 APR 2026', 'valid_until' => '10 APR 2036', 'group' => 'GROUP 1'],
            ['name' => 'CORTEZ, ALJUN EVANGELIO', 'passport_number' => 'P5091292C', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '25 AUG 2023', 'valid_until' => '24 AUG 2033', 'group' => 'GROUP 1'],
            ['name' => 'DE LA TORRE, RAUL PURILLO', 'passport_number' => 'P2450407D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 1'],
            ['name' => 'DEMERIN, CHYRE CANJA', 'passport_number' => 'P2471787D', 'place_of_birth' => 'PONTEVEDRA, NEG. OCC.', 'date_of_issue' => '03 JUL 2026', 'valid_until' => '02 JUL 2036', 'group' => 'GROUP 1'],
            ['name' => 'DUBLAR, ALFREDO MANSEBA', 'passport_number' => 'P8026785A', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '21 JUL 2018', 'valid_until' => '20 JUL 2028', 'group' => 'GROUP 1'],
            ['name' => 'ESTEBAN, JHOVAN MONASCA', 'passport_number' => 'P2448840D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '01 JUL 2026', 'valid_until' => '30 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'FERNANDO, JOHN CHRISTIAN FRANDO', 'passport_number' => 'P2673488D', 'place_of_birth' => 'BAGO CITY', 'date_of_issue' => '21 JUL 2026', 'valid_until' => '20 JUL 2036', 'group' => 'GROUP 1'],
            ['name' => 'GAJO, EDGAR JR. DOMINGO', 'passport_number' => 'P2764677D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '03 AUG 2026', 'valid_until' => '02 AUG 2036', 'group' => 'GROUP 1'],
            ['name' => 'GAYEM, JAPHETH TABLIGAN', 'passport_number' => 'P3130013C', 'place_of_birth' => 'ILOG NEG. OCC.', 'date_of_issue' => '02 FEB 2023', 'valid_until' => '01 FEB 2033', 'group' => 'GROUP 1'],
            ['name' => 'GEROGALIN, FRANZ BAÑEZ', 'passport_number' => 'P0274440D', 'place_of_birth' => 'HINIGARAN NEG OCC', 'date_of_issue' => '13 AUG 2025', 'valid_until' => '12 AUG 2035', 'group' => 'GROUP 1'],
            ['name' => 'GONZALES, JASPER RIVERA', 'passport_number' => 'P1595646D', 'place_of_birth' => 'PULUPANDAN NEG OCC', 'date_of_issue' => '26 FEB 2026', 'valid_until' => '25 FEB 2036', 'group' => 'GROUP 1'],
            ['name' => 'HELLERA, KEVIN FRED ZAMBARRANO', 'passport_number' => 'P2316612D', 'place_of_birth' => 'TALISAY CITY NEG OCC', 'date_of_issue' => '12 JUN 2026', 'valid_until' => '11 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'LACHICA, NICKO DESPI', 'passport_number' => 'P6359319B', 'place_of_birth' => 'CADIZ CITY', 'date_of_issue' => '23 FEB 2021', 'valid_until' => '22 FEB 2031', 'group' => 'GROUP 1'],
            ['name' => 'LEDESMA, ADRIAN SALVADOR', 'passport_number' => 'P2541085D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '08 JUL 2026', 'valid_until' => '07 JUL 2036', 'group' => 'GROUP 1'],
            ['name' => 'LOPEZ, JOHN MIKE MENDOZA', 'passport_number' => 'P2683415D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '22 JUL 2026', 'valid_until' => '21 JUL 2036', 'group' => 'GROUP 1'],
            ['name' => 'MARARAC, MARK JUSTINE JINGCO', 'passport_number' => 'P2444877D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '01 JUL 2026', 'valid_until' => '30 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'MATARONG, STEPHEN MARK ALDAYA', 'passport_number' => 'P2607727D', 'place_of_birth' => 'ESCALANTE, NEG OCC', 'date_of_issue' => '14 JUL 2026', 'valid_until' => '13 JUL 2036', 'group' => 'GROUP 1'],
            ['name' => 'MAYOR, KHENT CASTELLANO', 'passport_number' => 'P2627360D', 'place_of_birth' => 'MANAPLA , NEG. OCC.', 'date_of_issue' => '15 JUL 2026', 'valid_until' => '14 JUL 2036', 'group' => 'GROUP 1'],
            ['name' => 'MONCINILLA, KENNETH VALENCIA', 'passport_number' => 'P2616374D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '15 JUL 2026', 'valid_until' => '14 JUL 2036', 'group' => 'GROUP 1'],
            ['name' => 'MONTEMAYOR, REY JR. PEREZ', 'passport_number' => 'P1697945D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '17 MAR 2026', 'valid_until' => '16 MAR 2036', 'group' => 'GROUP 1'],
            ['name' => 'MORALES, SHAWN MICHAEL SALVADOR', 'passport_number' => 'P2150370D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '18 MAY 2026', 'valid_until' => '17 MAY 2036', 'group' => 'GROUP 1'],
            ['name' => 'NARAL, ARNIEL LAYO', 'passport_number' => 'P5494682C', 'place_of_birth' => 'SILAY CITY', 'date_of_issue' => '12 OCT 2023', 'valid_until' => '11 OCT 2033', 'group' => 'GROUP 1'],
            ['name' => 'NOÑALA, FELIX DEO AMIT', 'passport_number' => 'P0794701D', 'place_of_birth' => 'DON SALVADOR BENEDICTO', 'date_of_issue' => '29 OCT 2025', 'valid_until' => '28 OCT 2035', 'group' => 'GROUP 1'],
            ['name' => 'ORIBE, KIM RAYE CATIEMPO', 'passport_number' => 'P2714103D', 'place_of_birth' => 'BAGO CITY', 'date_of_issue' => '27 JUL 2026', 'valid_until' => '26 JUL 2036', 'group' => 'GROUP 1'],
            ['name' => 'OYCO, BRYAN UNTALAN', 'passport_number' => 'P2952280C', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '16 JAN 2023', 'valid_until' => '15 JAN 2033', 'group' => 'GROUP 1'],
            ['name' => 'PABURADA, RODOLFO JR. TAPDASAN', 'passport_number' => 'P1600951C', 'place_of_birth' => 'ISABELA NEG OCC', 'date_of_issue' => '8 SEP 2022', 'valid_until' => '07 SEP 2032', 'group' => 'GROUP 1'],
            ['name' => 'PASINIO, JERSON CATAGUE', 'passport_number' => 'P4042150C', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '05 MAY 2023', 'valid_until' => '04 MAY 2033', 'group' => 'GROUP 1'],
            ['name' => 'PENIERO, JERIEL TABLIGAN', 'passport_number' => 'P2387273D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '27 JUN 2026', 'valid_until' => '26 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'PRIETOS, ALGEN BAGIO', 'passport_number' => 'P0229672C', 'place_of_birth' => 'ESCALANTE CITY', 'date_of_issue' => '25 MAY 2022', 'valid_until' => '24 MAY 2032', 'group' => 'GROUP 1'],
            ['name' => 'REBELLON, MANRICO JIAN ORCUSE', 'passport_number' => 'P2395958D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'SALAZAR, CRIS DECOSTO', 'passport_number' => 'P2444852D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '01 JUL 2026', 'valid_until' => '30 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'SALDO, CARLO BODOSE', 'passport_number' => 'P2437022D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '01 JUL 2026', 'valid_until' => '30 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'SEMILLANO, KIAN NMN', 'passport_number' => 'P2451614D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 1'],
            ['name' => 'SIBAL, JON MARK AGUSTIN', 'passport_number' => 'P2575009D', 'place_of_birth' => 'CAPAS TARLAC', 'date_of_issue' => '10 JUL 2026', 'valid_until' => '09 JUL 2036', 'group' => 'GROUP 1'],
            ['name' => 'SORIAL, JOHN ROBERT NARTE', 'passport_number' => 'P2507047D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '06 JUL 2026', 'valid_until' => '05 JUL 2036', 'group' => 'GROUP 1'],
            ['name' => 'TINASA, RUBEN JR. VILLANUEVA', 'passport_number' => 'P2316646D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '12 JUN 2026', 'valid_until' => '14 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'TINGSON, STEVE TYLER MARGIN', 'passport_number' => 'P1710335D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '18 MAR 2026', 'valid_until' => '17 MAR 2036', 'group' => 'GROUP 1'],
            ['name' => 'TUBONGBANUA, SHAME TAQUISO', 'passport_number' => 'P9268064A', 'place_of_birth' => 'HIMAMAYLAN, NEG. OCC.', 'date_of_issue' => '23 OCT 2018', 'valid_until' => '22 OCT 2028', 'group' => 'GROUP 1'],
            ['name' => 'VILLANUEVA, ROBIN COLANTRO', 'passport_number' => 'P8285842C', 'place_of_birth' => 'HINIGARAN NEG OCC', 'date_of_issue' => '16 MAR 2024', 'valid_until' => '15 MAR 2034', 'group' => 'GROUP 1'],
            ['name' => 'VIRAY, JOHN EARL ALLERA', 'passport_number' => 'P2201324D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '26 MAY 2026', 'valid_until' => '25 MAY 2036', 'group' => 'GROUP 1'],
            ['name' => 'YANSON, JERRY DUMALAY', 'passport_number' => 'P2345930D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '17 JUN 2026', 'valid_until' => '16 JUN 2036', 'group' => 'GROUP 1'],
            ['name' => 'ZAMORAGA, SAMMY JOHN CANTANILLA', 'passport_number' => 'P6619090C', 'place_of_birth' => 'SIPALAY NEG. OCC.', 'date_of_issue' => '06 MAR 2024', 'valid_until' => '05 MAR 2034', 'group' => 'GROUP 1'],

            // ── GROUP 2 (52 records) ──────────────────────────────────────────
            ['name' => 'ACUPAN, JAY SADIO', 'passport_number' => 'P1712741D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '19 MAR 2026', 'valid_until' => '18 MAR 2036', 'group' => 'GROUP 2'],
            ['name' => 'ALLES, LODER VENIEGAS', 'passport_number' => 'P1550178D', 'place_of_birth' => 'PULUPANDAN NEG OCC', 'date_of_issue' => '20 FEB 2026', 'valid_until' => '19 FEB 2036', 'group' => 'GROUP 2'],
            ['name' => 'ALVAREZ, AIKENS CORDOVA', 'passport_number' => 'P2482661D', 'place_of_birth' => 'BAGO CITY', 'date_of_issue' => '04 JUL 2026', 'valid_until' => '03 JUL 2036', 'group' => 'GROUP 2'],
            ['name' => 'AMALLA, MARK HERVIN VINZON', 'passport_number' => 'P1781451C', 'place_of_birth' => 'SIPALAY NEG. OCC.', 'date_of_issue' => '24 SEP 2022', 'valid_until' => '23 SEP 2032', 'group' => 'GROUP 2'],
            ['name' => 'AMARO, NOEL LUMIRAN', 'passport_number' => 'P1859033D', 'place_of_birth' => 'SIPALAY CITY NEG OCC', 'date_of_issue' => '14 APR 2026', 'valid_until' => '13 APR 2036', 'group' => 'GROUP 2'],
            ['name' => 'ANESCO, JOHN ALDRIN', 'passport_number' => 'P1476088D', 'place_of_birth' => 'SILAY CITY', 'date_of_issue' => '13 FEB 2026', 'valid_until' => '12 FEB 2036', 'group' => 'GROUP 2'],
            ['name' => 'ARADO, JOHN REY SAJOT', 'passport_number' => 'P2320251D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '15 JUN 2026', 'valid_until' => '14 JUN 2036', 'group' => 'GROUP 2'],
            ['name' => 'AWING, JOHN CARLO', 'passport_number' => 'P1985914D', 'place_of_birth' => 'BINALBAGAN NEG OCC', 'date_of_issue' => '24 APR 2026', 'valid_until' => '23 APR 2036', 'group' => 'GROUP 2'],
            ['name' => 'BAJAR, JINEL TADINA', 'passport_number' => 'P1876840D', 'place_of_birth' => 'M PADILLA NEG OCC', 'date_of_issue' => '15 APR 2026', 'valid_until' => '14 APR 2036', 'group' => 'GROUP 2'],
            ['name' => 'BAYLON, BOBBY VILLASES', 'passport_number' => 'P2395801D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 2'],
            ['name' => 'BUGNA, DARRIEN SAMSON', 'passport_number' => 'P2371134D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '22 JUN 2026', 'valid_until' => '21 JUN 2036', 'group' => 'GROUP 2'],
            ['name' => 'BUT-OY, MIKE VISTAR', 'passport_number' => 'P2361408D', 'place_of_birth' => 'SAGAY CITY', 'date_of_issue' => '18 JUN 2026', 'valid_until' => '17 JUN 2036', 'group' => 'GROUP 2'],
            ['name' => 'CAJULAO, MARK LOUIE EVANGELIO', 'passport_number' => 'P2338089D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 2'],
            ['name' => 'CANDIDO, JOHN MARVIN PENIANO', 'passport_number' => 'P2451610D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 2'],
            ['name' => 'CANONICATO, ANDREW VILLANUEVA', 'passport_number' => 'P2562451D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '09 JUL 2026', 'valid_until' => '08 JUL 2036', 'group' => 'GROUP 2'],
            ['name' => 'CELEZ, MICHAEL SANTILLAN', 'passport_number' => 'P2454192D', 'place_of_birth' => 'CADIZ CITY', 'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 2'],
            ['name' => 'CIBICO, ROMELL DELGADO', 'passport_number' => 'P2102568D', 'place_of_birth' => 'SILAY CITY', 'date_of_issue' => '12 MAY 2026', 'valid_until' => '11 MAY 2036', 'group' => 'GROUP 2'],
            ['name' => 'COLANGOY, JOHN PAUL GENTILIZO', 'passport_number' => 'P2320258D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '15 JUN 2026', 'valid_until' => '14 JUN 2036', 'group' => 'GROUP 2'],
            ['name' => 'CRUZ, EDISON', 'passport_number' => 'P1777138D', 'place_of_birth' => 'SAN CARLOS NEG OCC', 'date_of_issue' => '07 APR 2026', 'valid_until' => '06 APR 2036', 'group' => 'GROUP 2'],
            ['name' => 'DIAZ, RIGOR TENORIO', 'passport_number' => 'P2450509D', 'place_of_birth' => 'LA CASTILLANA, NEG. OCC', 'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 2'],
            ['name' => 'GALFO, JOHN REY NMN', 'passport_number' => 'P2671555D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '21 JUL 2026', 'valid_until' => '20 JUL 2036', 'group' => 'GROUP 2'],
            ['name' => 'GARCIA, REEN LAURENCE', 'passport_number' => 'P5900758C', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '09 NOV 2023', 'valid_until' => '08 NOV 2033', 'group' => 'GROUP 2'],
            ['name' => 'GERALDO, JOHN LUSTRICK CAÑETE', 'passport_number' => 'P2195396D', 'place_of_birth' => 'SAGAY NEG OCC', 'date_of_issue' => '25 MAY 2026', 'valid_until' => '24 MAY 2036', 'group' => 'GROUP 2'],
            ['name' => 'HERRERA, FERDINAND BACONG', 'passport_number' => 'P2201841D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '26 MAY 2026', 'valid_until' => '25 MAY 2036', 'group' => 'GROUP 2'],
            ['name' => 'JAMANDRE, JOEL JR. SOREÑO', 'passport_number' => 'P2307253D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '11 JUN 2026', 'valid_until' => '10 JUN 2036', 'group' => 'GROUP 2'],
            ['name' => 'JAVA, MARK IVAN SINGCOY', 'passport_number' => 'P8840398B', 'place_of_birth' => 'SILAY CITY', 'date_of_issue' => '03 FEB 2022', 'valid_until' => '02 FEB 2032', 'group' => 'GROUP 2'],
            ['name' => 'LIBRES, ELMER BELARDO', 'passport_number' => 'P8917682C', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '03 FEB 2025', 'valid_until' => '02 FEB 2035', 'group' => 'GROUP 2'],
            ['name' => 'LIMA, RYAN CHRISTOPHER NUÑEZ', 'passport_number' => 'P2675899D', 'place_of_birth' => 'LA CARLOTA CITY', 'date_of_issue' => '21 JUL 2026', 'valid_until' => '20 JUL 2036', 'group' => 'GROUP 2'],
            ['name' => 'MACADAYA, MARK LESTER FLORES', 'passport_number' => 'P1966948D', 'place_of_birth' => 'SILAY, NEG. OCC.', 'date_of_issue' => '27 APR 2026', 'valid_until' => '26 APR 2036', 'group' => 'GROUP 2'],
            ['name' => 'MAGUADAB, WILL FREDRITE', 'passport_number' => 'P1710317D', 'place_of_birth' => 'ESCALANTE NEG OCC', 'date_of_issue' => '18 MAR 2026', 'valid_until' => '17 MAR 2036', 'group' => 'GROUP 2'],
            ['name' => 'MALACO, RODRIGO, JR. MORTA', 'passport_number' => 'P2271956D', 'place_of_birth' => 'ILOG NEG OCC', 'date_of_issue' => '01 JUN 2026', 'valid_until' => '31 MAY 2036', 'group' => 'GROUP 2'],
            ['name' => 'MARIANO, JASPER ALLAS', 'passport_number' => 'P2565030D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '09 JUL 2026', 'valid_until' => '08 JUL 2036', 'group' => 'GROUP 2'],
            ['name' => 'MEDONZA, JOLYN ALIT', 'passport_number' => 'P2700100D', 'place_of_birth' => 'CANDONI, NEG. OCC.', 'date_of_issue' => '24 JUL 2026', 'valid_until' => '23 JUL 2036', 'group' => 'GROUP 2'],
            ['name' => 'MENDOZA, MICO INOCENCIO', 'passport_number' => 'P2505574D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '06 JUL 2026', 'valid_until' => '05 JUL 2036', 'group' => 'GROUP 2'],
            ['name' => 'MOLETIN, AIVAN AHUNIN', 'passport_number' => 'P9299472C', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '25 MAR 2025', 'valid_until' => '24 MAR 2035', 'group' => 'GROUP 2'],
            ['name' => 'MORIN, BERNIE CARBA', 'passport_number' => 'P9613051C', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '14 MAY 2025', 'valid_until' => '13 MAY 2035', 'group' => 'GROUP 2'],
            ['name' => 'NOOG, HUBERT TURBELA', 'passport_number' => 'P2674539D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '21 JUL 2026', 'valid_until' => '20 JUL 2036', 'group' => 'GROUP 2'],
            ['name' => 'PANES, KEVIN CASTILLO', 'passport_number' => 'P2981963C', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '18 JAN 2023', 'valid_until' => '17 JAN 2033', 'group' => 'GROUP 2'],
            ['name' => 'PIALAN, RENIE BOY PAQUERA', 'passport_number' => 'P1019970B', 'place_of_birth' => 'CASTELLANA NEG OCC', 'date_of_issue' => '12 MAR 2019', 'valid_until' => '11 MAR 2029', 'group' => 'GROUP 2'],
            ['name' => 'POSTRADO, ZARY LICO', 'passport_number' => 'P2505571D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '06 JUL 2026', 'valid_until' => '05 JUL 2036', 'group' => 'GROUP 2'],
            ['name' => 'POYLAN, PRAILEYN BAYLON', 'passport_number' => 'P2390748D', 'place_of_birth' => 'HIMAMAYLAN CITY', 'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 2'],
            ['name' => 'ROGERO, JAY TUANDO', 'passport_number' => 'P3880634B', 'place_of_birth' => 'MEYCAUAYAN BUL', 'date_of_issue' => '18 NOV 2019', 'valid_until' => '17 NOV 2029', 'group' => 'GROUP 2'],
            ['name' => 'ROQUERO, JONIL GENABOGA', 'passport_number' => 'P0211743B', 'place_of_birth' => 'BAGO CITY', 'date_of_issue' => '12 JAN 2019', 'valid_until' => '11 JAN 2029', 'group' => 'GROUP 2'],
            ['name' => 'RUFINO, ROGELIO JR. VILLAHERMOSA', 'passport_number' => 'P1325841D', 'place_of_birth' => 'LA CARLOTA CITY', 'date_of_issue' => '27 JAN 2026', 'valid_until' => '26 JAN 2036', 'group' => 'GROUP 2'],
            ['name' => 'SALDO, JAYVERSON PRADO', 'passport_number' => 'P1516077D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '17 FEB 2026', 'valid_until' => '16 FEB 2036', 'group' => 'GROUP 2'],
            ['name' => 'SALILING, ALJOHN AVILES', 'passport_number' => 'P4925439C', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '07 AUG 2023', 'valid_until' => '06 AUG 2033', 'group' => 'GROUP 2'],
            ['name' => 'SANCHO, JORUS', 'passport_number' => 'P2331085D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 2'],
            ['name' => 'SEVILLA, ROGELIO JR. ALAMEDA', 'passport_number' => 'P2655970D', 'place_of_birth' => 'BAGO CITY NEG.OCC.', 'date_of_issue' => '18 JUL 2026', 'valid_until' => '17 JUL 2036', 'group' => 'GROUP 2'],
            ['name' => 'SILLADOR, RHUMED OCCEÑOLA', 'passport_number' => 'P2319046D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '15 JUN 2026', 'valid_until' => '14 JUN 2036', 'group' => 'GROUP 2'],
            ['name' => 'SUBIAGA, ELDAN RECOPELACION', 'passport_number' => 'P9613051C', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '14 MAY 2025', 'valid_until' => '13 MAY 2035', 'group' => 'GROUP 2'],
            ['name' => 'SUMADIA, JAN FREDERICK DE LA TORRE', 'passport_number' => 'P2218818D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '27 MAY 2026', 'valid_until' => '26 MAY 2036', 'group' => 'GROUP 2'],
            ['name' => 'YANSON, JETRO NMN', 'passport_number' => 'P2505578D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '06 JUL 2026', 'valid_until' => '05 JUL 2036', 'group' => 'GROUP 2'],

            // ── GROUP 3 (50 records) ──────────────────────────────────────────
            ['name' => 'ABAS, EPIFANIO GALVEZ', 'passport_number' => 'P2237461D', 'place_of_birth' => 'ILOG NEG OCC', 'date_of_issue' => '27 MAY 2026', 'valid_until' => '31 MAY 2036', 'group' => 'GROUP 3'],
            ['name' => 'ABASOLA, FRANCE VILLA', 'passport_number' => 'P2683632D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '22 JUL 2026', 'valid_until' => '21 JUL 2036', 'group' => 'GROUP 3'],
            ['name' => 'ARCILLAS, JAKE FRANCISCO', 'passport_number' => 'P2344202D', 'place_of_birth' => 'CASTELLANA NEG OCC', 'date_of_issue' => '17 JUN 2026', 'valid_until' => '16 JUN 2036', 'group' => 'GROUP 3'],
            ['name' => 'ASENITA, MARK ANTHONY ESPINEL', 'passport_number' => 'P5435529B', 'place_of_birth' => 'MANILA', 'date_of_issue' => '26 AUG 2020', 'valid_until' => '25 AUG 2030', 'group' => 'GROUP 3'],
            ['name' => 'AVELINO, RUSTOM PAGUNSAN', 'passport_number' => 'P2494614D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '06 JUL 2026', 'valid_until' => '05 JUL 2036', 'group' => 'GROUP 3'],
            ['name' => 'AYUNGON, EDGAR ALAN ESTEBAN', 'passport_number' => 'P4953991C', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '10 AUG 2023', 'valid_until' => '09 AUG 2033', 'group' => 'GROUP 3'],
            ['name' => 'BELLOIJAN, RICKY ABELAY', 'passport_number' => 'P2724172D', 'place_of_birth' => 'SILAY', 'date_of_issue' => '28 JUL 2026', 'valid_until' => '27 JUL 2036', 'group' => 'GROUP 3'],
            ['name' => 'BIONAT, JOHN PAUL DE LA TORRE', 'passport_number' => 'P2360190D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '17 JUN 2026', 'valid_until' => '16 JUN 2036', 'group' => 'GROUP 3'],
            ['name' => 'BOCALING, ELVEN JOHN ROMA', 'passport_number' => 'P2299700C', 'place_of_birth' => 'VALLADOLID NEG OCC', 'date_of_issue' => '08 NOV 2022', 'valid_until' => '07 NOV 2032', 'group' => 'GROUP 3'],
            ['name' => 'CALVEZ, RONEL VICENTE', 'passport_number' => 'P2395877D', 'place_of_birth' => 'ISABELA, NEG. OCC.', 'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 3'],
            ['name' => 'CRAVE, JOMAR PANGI', 'passport_number' => 'P1876843D', 'place_of_birth' => 'M PADILLA NEG OCC', 'date_of_issue' => '15 APR 2026', 'valid_until' => '14 APR 2036', 'group' => 'GROUP 3'],
            ['name' => 'DADO, RON ALBERT QUIATCHON', 'passport_number' => 'P8305376C', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '04 NOV 2024', 'valid_until' => '03 NOV 2034', 'group' => 'GROUP 3'],
            ['name' => 'DAGOHOY, CHRISTOPHER FERNANDEZ', 'passport_number' => 'P2613951D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '15 JUL 2026', 'valid_until' => '14 JUL 2036', 'group' => 'GROUP 3'],
            ['name' => 'DELOSA, JILAND SORIANO', 'passport_number' => 'P2415688D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '30 JUN 2026', 'valid_until' => '29 JUN 2036', 'group' => 'GROUP 3'],
            ['name' => 'ECHEMANE, JUNBERT RUALES', 'passport_number' => 'P1953936D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '24 APR 2026', 'valid_until' => '23 APR 2036', 'group' => 'GROUP 3'],
            ['name' => 'EVANGELISTA, JOHN PAUL BALDIA', 'passport_number' => 'P0075252C', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '14 MAY 2022', 'valid_until' => '13 MAY 2032', 'group' => 'GROUP 3'],
            ['name' => 'FALCO, ARNOLD CALUGAS', 'passport_number' => 'P2605294D', 'place_of_birth' => 'PANGANTUCAN BUKIDNON', 'date_of_issue' => '14 JUL 2026', 'valid_until' => '13 JUL 2036', 'group' => 'GROUP 3'],
            ['name' => 'GUANSING, JONEL TONGCUA', 'passport_number' => 'P7433763B', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '19 AUG 2021', 'valid_until' => '18 AUG 2031', 'group' => 'GROUP 3'],
            ['name' => 'GUIMARA, ARLON ALOJADO', 'passport_number' => 'P2515854D', 'place_of_birth' => 'LAUA-AN ANTIQUE', 'date_of_issue' => '07 JUL 2026', 'valid_until' => '06 JUL 2036', 'group' => 'GROUP 3'],
            ['name' => 'JARCE, KEVIN FALCO', 'passport_number' => 'P2143945D', 'place_of_birth' => 'ILOG NEG OCC', 'date_of_issue' => '18 MAY 2026', 'valid_until' => '17 MAY 2036', 'group' => 'GROUP 3'],
            ['name' => 'JUNGCO, RICARDO JR. CADUT', 'passport_number' => 'P1710311D', 'place_of_birth' => 'M PADILLA NEG OCC', 'date_of_issue' => '18 MAR 2026', 'valid_until' => '17 MAR 2036', 'group' => 'GROUP 3'],
            ['name' => 'LACHICA, PRINCE CEDRIX TONDAG', 'passport_number' => 'P2454580D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 3'],
            ['name' => 'LASTAICHO, ALFID', 'passport_number' => 'P3623891C', 'place_of_birth' => 'BINALBAGAN NEG OCC', 'date_of_issue' => '20 MAR 2023', 'valid_until' => '19 MAR 2033', 'group' => 'GROUP 3'],
            ['name' => 'LUMAWAG, PETER MAHINAY', 'passport_number' => 'P1668026D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '11 MAR 2026', 'valid_until' => '10 MAR 2036', 'group' => 'GROUP 3'],
            ['name' => 'MALIBONG, DAVE ADRIANE DAYOT', 'passport_number' => 'P0772351D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '27 OCT 2025', 'valid_until' => '26 OCT 2035', 'group' => 'GROUP 3'],
            ['name' => 'MANDALODO, ROEL JR. FERNANDEZ', 'passport_number' => 'P4031999C', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '03 MAY 2023', 'valid_until' => '02 MAY 2033', 'group' => 'GROUP 3'],
            ['name' => 'MANGANA, ARIS FABUNA', 'passport_number' => 'P2326808D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 3'],
            ['name' => 'MAQUILLA, ARIES PANALIGAN', 'passport_number' => 'P2281097D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '08 JUN 2026', 'valid_until' => '07 JUN 2036', 'group' => 'GROUP 3'],
            ['name' => 'MAQUILLA, JHONARD FALCO', 'passport_number' => 'P1509917D', 'place_of_birth' => 'MALAYBALAY BKN', 'date_of_issue' => '17 FEB 2026', 'valid_until' => '16 FEB 2036', 'group' => 'GROUP 3'],
            ['name' => 'MOJARES, ALJUN TANGUB', 'passport_number' => 'P2285347D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '09 JUN 2026', 'valid_until' => '08 JUN 2036', 'group' => 'GROUP 3'],
            ['name' => 'PABILLORE, KERT JUDE SIANSON', 'passport_number' => 'P1833042D', 'place_of_birth' => 'ISABELA NEG OCC', 'date_of_issue' => '11 APR 2026', 'valid_until' => '10 APR 2036', 'group' => 'GROUP 3'],
            ['name' => 'PACHORO, JOEMAR TUASON', 'passport_number' => 'P2505561D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '06 JUL 2026', 'valid_until' => '05 JUL 2036', 'group' => 'GROUP 3'],
            ['name' => 'PAGLINAWAN, EURRY REDAMA', 'passport_number' => 'P2624513D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '15 JUL 2026', 'valid_until' => '14 JUL 2036', 'group' => 'GROUP 3'],
            ['name' => 'PEÑA, ALBERT JR. LINGAYA', 'passport_number' => 'P2171090D', 'place_of_birth' => 'LAMBUNAO ILOILO', 'date_of_issue' => '20 MAY 2026', 'valid_until' => '19 MAY 2036', 'group' => 'GROUP 3'],
            ['name' => 'REGLA, MARVIN GARCIA', 'passport_number' => 'P2397458D', 'place_of_birth' => 'ISABELA, NEG. OCC.', 'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 3'],
            ['name' => 'RELLENTE, LEOMER JOHN LUMAWAG', 'passport_number' => 'P1524269D', 'place_of_birth' => 'DUEÑAS ILOILO', 'date_of_issue' => '18 FEB 2026', 'valid_until' => '17 FEB 2036', 'group' => 'GROUP 3'],
            ['name' => 'RODRIGO, LOUIE BRYAN MONTEROYO', 'passport_number' => 'P2338115D', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 3'],
            ['name' => 'SAGANG, DANNY', 'passport_number' => 'P4998957C', 'place_of_birth' => 'SAGAY CITY', 'date_of_issue' => '15 AUG 2023', 'valid_until' => '14 AUG 2033', 'group' => 'GROUP 3'],
            ['name' => 'SALDO, WAREN ILIGAN', 'passport_number' => 'P2415619D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '30 JUN 2026', 'valid_until' => '29 JUN 2036', 'group' => 'GROUP 3'],
            ['name' => 'SAMAÑON, HOLDEN MACIADO', 'passport_number' => 'P2397459D', 'place_of_birth' => 'MANAPLA NEG OCC', 'date_of_issue' => '29 JUN 2026', 'valid_until' => '28 JUN 2036', 'group' => 'GROUP 3'],
            ['name' => 'SEBUYANA, FELIX PACTO', 'passport_number' => 'P8269271C', 'place_of_birth' => 'PONTEVEDRA NEG OCC', 'date_of_issue' => '29 OCT 2024', 'valid_until' => '28 OCT 2034', 'group' => 'GROUP 3'],
            ['name' => 'SINGUELAS, RENE JR. TUBAL', 'passport_number' => 'P2293212D', 'place_of_birth' => 'BAGO CITY', 'date_of_issue' => '10 JUN 2026', 'valid_until' => '09 JUN 2036', 'group' => 'GROUP 3'],
            ['name' => 'SOLUTA, AL GIBSON CORROS', 'passport_number' => 'P1160861D', 'place_of_birth' => 'CASTELLANA NEG OCC', 'date_of_issue' => '05 JAN 2026', 'valid_until' => '04 JAN 2036', 'group' => 'GROUP 3'],
            ['name' => 'SUBIAGA, ELDAN RECOPELACION', 'passport_number' => 'P9613051C', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '14 MAY 2025', 'valid_until' => '13 MAY 2035', 'group' => 'GROUP 3'],
            ['name' => 'SUGUILON, SEAN TAGAMTAM', 'passport_number' => 'P2240096D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '01 JUN 2026', 'valid_until' => '31 MAY 2036', 'group' => 'GROUP 3'],
            ['name' => 'TAGUAS, BENJIE PALMA', 'passport_number' => 'P2337490D', 'place_of_birth' => 'CAUAYAN NEG. OCC.', 'date_of_issue' => '16 JUN 2026', 'valid_until' => '15 JUN 2036', 'group' => 'GROUP 3'],
            ['name' => 'TAYCO, CHRISTIAN KEN JAVELONA', 'passport_number' => 'P4605459C', 'place_of_birth' => 'MURCIA NEG OCC', 'date_of_issue' => '05 JUL 2023', 'valid_until' => '04 JUL 2033', 'group' => 'GROUP 3'],
            ['name' => 'TONDO, RANDALL PHILLIP JOHN ESTAPON', 'passport_number' => 'P2449892D', 'place_of_birth' => 'BACOLOD CITY', 'date_of_issue' => '02 JUL 2026', 'valid_until' => '01 JUL 2036', 'group' => 'GROUP 3'],
            ['name' => 'TONDO, WILMIL ACOSTA', 'passport_number' => 'P2562403D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '09 JUL 2026', 'valid_until' => '08 JUL 2036', 'group' => 'GROUP 3'],
            ['name' => 'TRINILLA, JOHN RODOLP CORDOVA', 'passport_number' => 'P2543484D', 'place_of_birth' => 'MURCIA, NEG. OCC.', 'date_of_issue' => '08 JUL 2026', 'valid_until' => '07 JUL 2036', 'group' => 'GROUP 3'],
        ];
    }
}