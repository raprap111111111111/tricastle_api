<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Applicant;
use App\Models\ApplicantInternship;
use App\Models\Company;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

class ImportApplicantCompaniesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'applicants:import-companies
                            {file : Path to the Excel (.xlsx, .xls, .csv) file}
                            {--sheets=G1,G2,G3 : Comma-separated list of sheet names (use * for all sheets)}
                            {--all : Display all rows in the table without truncating}
                            {--dry-run : Simulate the import without modifying the database}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Import and assign companies to applicants, batches, and create missing internships from Excel';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $filePath = (string) $this->argument('file');
        $isDryRun = (bool) $this->option('dry-run');
        $sheetFilter = (string) $this->option('sheets');
        $showAll = (bool) $this->option('all');

        if (! file_exists($filePath)) {
            $this->error("❌ File not found at: {$filePath}");
            return self::FAILURE;
        }

        $this->info("📂 Loading spreadsheet: {$filePath}");
        if ($isDryRun) {
            $this->warn("⚠️  DRY RUN MODE ENABLED: No changes will be saved to database.");
        }

        try {
            $spreadsheet = IOFactory::load($filePath);
        } catch (Throwable $e) {
            $this->error("❌ Failed to parse Excel file: " . $e->getMessage());
            return self::FAILURE;
        }

        $allSheetNames = $spreadsheet->getSheetNames();
        $targetSheets = $this->resolveTargetSheets($allSheetNames, $sheetFilter);

        if (empty($targetSheets)) {
            $this->error("❌ No matching sheets found in Excel file. Available sheets: " . implode(', ', $allSheetNames));
            return self::FAILURE;
        }

        $this->info("🎯 Target Sheets: " . implode(', ', $targetSheets));

        // Preload applicants into memory
        $applicants = Applicant::all();
        $this->info("👥 Loaded {$applicants->count()} applicants from database for matching.");

        $sheetStats = [];
        $unmatchedRows = [];
        $results = [];

        foreach ($targetSheets as $sheetName) {
            $sheet = $spreadsheet->getSheetByName($sheetName);
            if (! $sheet) {
                continue;
            }

            $rows = $sheet->toArray(null, true, true, true);
            if (empty($rows)) {
                continue;
            }

            $headerMap = $this->detectColumns($rows);

            if (! $headerMap['name_col']) {
                $this->warn("⚠️  Sheet [{$sheetName}]: Could not find a 'Name' column header. Skipping.");
                continue;
            }

            $nameCol   = $headerMap['name_col'];
            $compCol   = $headerMap['company_col'];
            $headerRow = $headerMap['header_row'];

            $sheetStats[$sheetName] = ['matched' => 0, 'not_found' => 0, 'skipped' => 0];

            foreach ($rows as $rowIndex => $row) {
                if ($rowIndex <= $headerRow) {
                    continue;
                }

                $rawName = trim((string) ($row[$nameCol] ?? ''));
                if (
                    empty($rawName)
                    || is_numeric($rawName)
                    || str_starts_with(strtoupper($rawName), 'TOTAL')
                    || str_starts_with(strtoupper($rawName), 'PAGE')
                    || str_starts_with(strtoupper($rawName), 'GROUP')
                ) {
                    continue;
                }

                $rawCompany = $compCol ? trim((string) ($row[$compCol] ?? '')) : '';

                if (empty($rawCompany)) {
                    $rawCompany = $this->fallbackFindCompany($row, $sheetName);
                }

                if (empty($rawCompany)) {
                    $sheetStats[$sheetName]['skipped']++;
                    $results[] = [
                        'sheet'     => $sheetName,
                        'row'       => $rowIndex,
                        'name'      => $rawName,
                        'company'   => '<fg=yellow>N/A (Empty Company)</>',
                        'status'    => '<fg=yellow>Skipped</>',
                    ];
                    continue;
                }

                // Match applicant using scored algorithm
                $matchedApplicant = $this->findApplicant($rawName, $applicants);

                if (! $matchedApplicant) {
                    $sheetStats[$sheetName]['not_found']++;
                    $unmatchedRows[] = [
                        'sheet'    => $sheetName,
                        'row'      => $rowIndex,
                        'raw_name' => $rawName,
                        'company'  => $rawCompany,
                    ];
                    $results[] = [
                        'sheet'     => $sheetName,
                        'row'       => $rowIndex,
                        'name'      => "<fg=red>{$rawName}</>",
                        'company'   => $rawCompany,
                        'status'    => '<fg=red>Not Found in DB</>',
                    ];
                    continue;
                }

                $sheetStats[$sheetName]['matched']++;

                if (! $isDryRun) {
                    $this->assignCompanyToApplicant($matchedApplicant, $rawCompany);
                }

                $results[] = [
                    'sheet'     => $sheetName,
                    'row'       => $rowIndex,
                    'name'      => "{$matchedApplicant->last_name}, {$matchedApplicant->first_name}",
                    'company'   => $rawCompany,
                    'status'    => '<fg=green>Updated & Synced (ID: ' . $matchedApplicant->id . ')</>',
                ];
            }
        }

        // Render Results Table
        $this->newLine();
        $displayRows = $showAll ? $results : array_slice($results, 0, 40);
        $this->table(
            ['Sheet', 'Row', 'Applicant Name', 'Assigned Company', 'Status'],
            $displayRows
        );

        if (! $showAll && count($results) > 40) {
            $this->comment('... showing first 40 rows. Pass --all to print all ' . count($results) . ' rows.');
        }

        // Show Unmatched Applicants (if any)
        if (! empty($unmatchedRows)) {
            $this->newLine();
            $this->warn("⚠️  APPLICANTS NOT FOUND IN DATABASE (" . count($unmatchedRows) . "):");
            $this->table(
                ['Sheet', 'Row', 'Excel Name (Not Matched)', 'Excel Company'],
                $unmatchedRows
            );
        }

        // Breakdown per Sheet
        $this->newLine();
        $this->info("📊 BREAKDOWN PER SHEET:");
        $sheetTable = [];
        $totalMatched = 0;
        $totalNotFound = 0;
        $totalSkipped = 0;

        foreach ($sheetStats as $name => $st) {
            $sheetTable[] = [
                $name,
                $st['matched'],
                $st['not_found'],
                $st['skipped'],
                $st['matched'] + $st['not_found'] + $st['skipped'],
            ];
            $totalMatched += $st['matched'];
            $totalNotFound += $st['not_found'];
            $totalSkipped += $st['skipped'];
        }

        $this->table(
            ['Sheet Name', '✅ Matched', '❌ Not Found', '⏭️ Skipped', 'Total Rows'],
            $sheetTable
        );

        $this->newLine();
        $this->info("================ OVERALL IMPORT SUMMARY ================");
        $this->info("✅ Total Matched & Synced : {$totalMatched}");
        $this->warn("⚠️  Total Not Found in DB : {$totalNotFound}");
        $this->comment("⏭️  Total Skipped         : {$totalSkipped}");
        $this->info("========================================================");

        return self::SUCCESS;
    }

    private function resolveTargetSheets(array $allSheets, string $filter): array
    {
        if ($filter === '*' || empty($filter)) {
            return $allSheets;
        }

        $wanted = array_map('trim', explode(',', strtolower($filter)));

        return array_values(array_filter($allSheets, static function ($sheet) use ($wanted) {
            $lower = strtolower($sheet);
            foreach ($wanted as $w) {
                if ($lower === $w || str_contains($lower, $w)) {
                    return true;
                }
            }
            return false;
        }));
    }

    private function detectColumns(array $rows): array
    {
        $nameCol = null;
        $compCol = null;
        $headerRow = 1;

        $nameKeywords = ['name', 'applicant', 'trainee', 'fullname', 'full name', 'student', 'intern', 'nama'];
        $compKeywords = ['company', 'accepting', 'host', 'employer', 'kaisha', 'organization', 'receiving', 'firm'];

        foreach (array_slice($rows, 0, 15, true) as $rIdx => $row) {
            foreach ($row as $colLetter => $cellVal) {
                $val = strtolower(trim((string) $cellVal));
                if (empty($val)) {
                    continue;
                }

                if (! $nameCol) {
                    foreach ($nameKeywords as $kw) {
                        if ($val === $kw || str_contains($val, $kw)) {
                            $nameCol = $colLetter;
                            $headerRow = (int) $rIdx;
                            break;
                        }
                    }
                }

                if (! $compCol) {
                    foreach ($compKeywords as $kw) {
                        if ($val === $kw || str_contains($val, $kw)) {
                            $compCol = $colLetter;
                            $headerRow = (int) $rIdx;
                            break;
                        }
                    }
                }
            }

            if ($nameCol && $compCol) {
                break;
            }
        }

        if (! $nameCol) {
            $nameCol = isset($rows[1]['D']) ? 'D' : (isset($rows[1]['B']) ? 'B' : (isset($rows[1]['A']) ? 'A' : null));
        }

        return [
            'name_col'    => $nameCol,
            'company_col' => $compCol,
            'header_row'  => $headerRow,
        ];
    }

    private function fallbackFindCompany(array $row, string $sheetName): ?string
    {
        foreach (['C', 'E', 'D', 'F', 'G'] as $col) {
            if (! empty($row[$col]) && is_string($row[$col])) {
                $val = trim($row[$col]);
                if (strlen($val) > 2 && ! is_numeric($val) && ! in_array(strtoupper($val), ['M', 'F', 'PASSED', 'FAILED', 'PENDING', 'PRESENT', 'ABSENT'])) {
                    return $val;
                }
            }
        }
        return null;
    }

    private function normalize(string $str): string
    {
        $str = str_replace(['Ñ', 'ñ', '&Ntilde;', '&ntilde;'], 'N', $str);

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $str);
            if ($converted !== false) {
                $str = $converted;
            }
        }

        $str = strtoupper($str);
        $str = preg_replace('/[^A-Z0-9\s]/', ' ', $str) ?? $str;
        $str = preg_replace('/\b(JR|SR|III|II|IV|I)\b/', ' ', $str) ?? $str;

        return trim(preg_replace('/\s+/', ' ', $str) ?? $str);
    }

    private function getWordTokens(string $normalizedStr): array
    {
        $words = explode(' ', $normalizedStr);
        return array_values(array_filter($words, fn($w) => strlen($w) > 1));
    }

    private function findApplicant(string $rawName, Collection $applicants): ?Applicant
    {
        $targetClean = $this->normalize($rawName);
        $targetTokens = $this->getWordTokens($targetClean);

        if (empty($targetTokens)) {
            return null;
        }

        $bestScore = 0;
        $bestApplicant = null;

        foreach ($applicants as $app) {
            $fn = $this->normalize((string) ($app->first_name ?? ''));
            $ln = $this->normalize((string) ($app->last_name ?? ''));
            $mn = $this->normalize((string) ($app->middle_name ?? ''));

            if (empty($ln) || empty($fn)) {
                continue;
            }

            if (strlen($ln) < 2 || strlen($fn) < 2) {
                continue;
            }

            $score = 0;

            $fullName1 = trim("{$ln} {$fn} {$mn}");
            $fullName2 = trim("{$ln} {$fn}");
            $fullName3 = trim("{$fn} {$mn} {$ln}");
            $fullName4 = trim("{$fn} {$ln}");

            if ($targetClean === $fullName1 || $targetClean === $fullName2 || $targetClean === $fullName3 || $targetClean === $fullName4) {
                return $app;
            }

            $lnTokens = $this->getWordTokens($ln);
            $fnTokens = $this->getWordTokens($fn);
            $mnTokens = $this->getWordTokens($mn);

            $lnMatches = ! empty($lnTokens) && empty(array_diff($lnTokens, $targetTokens));
            $fnMatches = ! empty($fnTokens) && count(array_intersect($fnTokens, $targetTokens)) > 0;

            if ($lnMatches && $fnMatches) {
                $score = 80;

                if (! empty($mnTokens) && count(array_intersect($mnTokens, $targetTokens)) > 0) {
                    $score += 15;
                }

                $score += min(strlen($ln), 5);
            }

            if ($score === 0 && strlen($ln) >= 3 && strlen($fn) >= 3) {
                if (str_contains($targetClean, $ln) && str_contains($targetClean, $fn)) {
                    $score = 70;
                }
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestApplicant = $app;
            }
        }

        return $bestScore >= 70 ? $bestApplicant : null;
    }

    private function assignCompanyToApplicant(Applicant $applicant, string $companyName): void
    {
        DB::transaction(function () use ($applicant, $companyName) {
            $companyName = trim($companyName);

            // 1. Find or create Company record
            $companyId = null;
            if (class_exists(Company::class)) {
                try {
                    $company = Company::firstOrCreate(
                        ['name' => $companyName],
                        ['is_active' => true]
                    );
                    $companyId = $company->id;
                } catch (Throwable) {
                    try {
                        $company = Company::where('name', $companyName)->first();
                        $companyId = $company?->id;
                    } catch (Throwable) {}
                }
            }

            // 2. Update Applicant table fields
            $appCols = Schema::getColumnListing($applicant->getTable());
            $applicantUpdated = false;

            $appFields = [
                'company_id'           => $companyId,
                'company_name'         => $companyName,
                'current_company'      => $companyName,
                'current_company_id'   => $companyId,
                'receiving_company_id' => $companyId,
                'deployment_company'   => $companyName,
            ];

            foreach ($appFields as $col => $val) {
                if ($val !== null && in_array($col, $appCols, true)) {
                    $applicant->{$col} = $val;
                    $applicantUpdated = true;
                }
            }

            if ($applicantUpdated) {
                $applicant->save();
            }

            // 3. Update Applicant Batches (deployment_company)
            $latestBatchId = null;
            if (Schema::hasTable('applicant_batches')) {
                $batchCols = Schema::getColumnListing('applicant_batches');
                $batchUpdates = [];

                if (in_array('deployment_company', $batchCols, true)) {
                    $batchUpdates['deployment_company'] = $companyName;
                }
                if (in_array('company_id', $batchCols, true) && $companyId) {
                    $batchUpdates['company_id'] = $companyId;
                }

                if (! empty($batchUpdates)) {
                    DB::table('applicant_batches')
                        ->where('applicant_id', $applicant->id)
                        ->update($batchUpdates);
                }

                $latestBatchId = DB::table('applicant_batches')
                    ->where('applicant_id', $applicant->id)
                    ->latest('id')
                    ->value('batch_id');
            }

            // 4. Create or Update Applicant Internship (applicant_internships)
            if (Schema::hasTable('applicant_internships')) {
                $internCols = Schema::getColumnListing('applicant_internships');

                $internship = null;
                if (class_exists(ApplicantInternship::class)) {
                    $internship = ApplicantInternship::where('applicant_id', $applicant->id)->latest('id')->first();
                }

                if ($internship) {
                    // Update existing internship
                    if (in_array('company_id', $internCols, true) && $companyId) {
                        $internship->company_id = $companyId;
                    }
                    if (in_array('host_company_id', $internCols, true) && $companyId) {
                        $internship->host_company_id = $companyId;
                    }
                    if (in_array('company_name', $internCols, true)) {
                        $internship->company_name = $companyName;
                    }
                    if (in_array('batch_id', $internCols, true) && $latestBatchId && empty($internship->batch_id)) {
                        $internship->batch_id = $latestBatchId;
                    }
                    $internship->save();
                } else {
                    // CREATE a new internship record if none exists
                    $newInternData = [
                        'applicant_id' => $applicant->id,
                        'created_at'   => now(),
                        'updated_at'   => now(),
                    ];

                    if (in_array('company_id', $internCols, true) && $companyId) {
                        $newInternData['company_id'] = $companyId;
                    }
                    if (in_array('host_company_id', $internCols, true) && $companyId) {
                        $newInternData['host_company_id'] = $companyId;
                    }
                    if (in_array('company_name', $internCols, true)) {
                        $newInternData['company_name'] = $companyName;
                    }
                    if (in_array('batch_id', $internCols, true) && $latestBatchId) {
                        $newInternData['batch_id'] = $latestBatchId;
                    }
                    if (in_array('status', $internCols, true)) {
                        $newInternData['status'] = 'deployed';
                    }
                    if (in_array('internship_status', $internCols, true)) {
                        $newInternData['internship_status'] = 'deployed';
                    }
                    if (in_array('country', $internCols, true)) {
                        $newInternData['country'] = 'Japan';
                    }

                    if (class_exists(ApplicantInternship::class)) {
                        try {
                            ApplicantInternship::create($newInternData);
                        } catch (Throwable) {
                            DB::table('applicant_internships')->insert($newInternData);
                        }
                    } else {
                        DB::table('applicant_internships')->insert($newInternData);
                    }
                }
            }
        });
    }
}