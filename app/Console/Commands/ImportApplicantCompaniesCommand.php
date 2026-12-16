<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\InternshipStatus;
use App\Models\Applicant;
use App\Models\ApplicantInternship;
use App\Models\Batch;
use App\Models\Company;
use App\Models\CompanyCategory;
use App\Models\InternshipProgram;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

class ImportApplicantCompaniesCommand extends Command
{
    protected $signature = 'applicants:import-companies
                            {file : Path to the Excel file}
                            {--batch=47 : Batch number, name, or database ID}
                            {--sheets=G1,G2,G3 : Comma-separated sheet names, or * for all}
                            {--all : Print every row instead of the first 40}
                            {--dry-run : Preview only. Nothing is written}';

    protected $description = 'Assign host (receiving) companies and batch groups to applicants from an Excel sheet';

    private ?int $defaultCategoryId = null;
    private ?InternshipProgram $defaultProgram = null;
    private array $groupMap = [];

    public function handle(): int
    {
        $filePath    = (string) $this->argument('file');
        $isDryRun    = (bool) $this->option('dry-run');
        $batchInput  = trim((string) $this->option('batch'));
        $sheetFilter = (string) $this->option('sheets');
        $showAll     = (bool) $this->option('all');

        if (! is_file($filePath)) {
            $this->error("File not found: {$filePath}");
            return self::FAILURE;
        }

        $batch = Batch::with('internshipProgram')
            ->where('batch_number', $batchInput)
            ->orWhere('batch_number', 'B' . $batchInput)
            ->orWhere('name', 'like', "%Batch {$batchInput}%")
            ->orWhere('name', 'like', "%{$batchInput}%")
            ->first();

        if (! $batch && is_numeric($batchInput)) {
            $batch = Batch::with('internshipProgram')->find((int) $batchInput);
        }

        if (! $batch) {
            $this->error("Batch '{$batchInput}' not found in database.");
            return self::FAILURE;
        }

        $batchId = (int) $batch->id;

        $this->info("Found Batch: #{$batch->batch_number} - {$batch->name} (Database ID: {$batchId})");

        $this->defaultCategoryId = $this->resolveDefaultCategoryId();
        $this->defaultProgram    = $batch->internshipProgram 
            ?? InternshipProgram::where('is_active', true)->first() 
            ?? InternshipProgram::first();

        $this->groupMap = $this->resolveBatchGroups($batch);

        try {
            $spreadsheet = IOFactory::load($filePath);
        } catch (Throwable $e) {
            $this->error('Failed to parse Excel file: ' . $e->getMessage());
            return self::FAILURE;
        }

        $targetSheets = $this->resolveTargetSheets($spreadsheet->getSheetNames(), $sheetFilter);
        if ($targetSheets === []) {
            $this->error('No matching sheets. Available: ' . implode(', ', $spreadsheet->getSheetNames()));
            return self::FAILURE;
        }

        $applicants = $batch->applicants()->get();

        $this->info("Batch #{$batch->batch_number}: {$applicants->count()} applicants loaded for matching.");
        $this->info('Sheets: ' . implode(', ', $targetSheets));
        if ($isDryRun) {
            $this->warn('DRY RUN: nothing will be written.');
        }

        $results = [];
        $review  = [];
        $stats   = [];

        foreach ($targetSheets as $sheetName) {
            $rows = $spreadsheet->getSheetByName($sheetName)?->toArray(null, true, true, true) ?? [];
            if ($rows === []) {
                continue;
            }

            $map = $this->detectColumns($rows);
            if ($map['name_col'] === null || $map['company_col'] === null) {
                $this->warn("Sheet [{$sheetName}]: Name and Company headers not both found. Skipped.");
                continue;
            }

            $stats[$sheetName] = ['matched' => 0, 'not_found' => 0, 'ambiguous' => 0, 'ignored' => 0, 'skipped' => 0, 'errors' => 0];
            $groupId = $this->groupMap[strtoupper($sheetName)] ?? null;

            foreach ($rows as $rowIndex => $row) {
                if ($rowIndex <= $map['header_row']) {
                    continue;
                }

                $rawName = trim((string) ($row[$map['name_col']] ?? ''));
                if ($this->isNoiseRow($rawName)) {
                    continue;
                }

                $rawCompany = $this->cleanCompanyName((string) ($row[$map['company_col']] ?? ''));
                if ($rawCompany === '') {
                    $stats[$sheetName]['skipped']++;
                    $results[] = [$sheetName, $rowIndex, $rawName, '-', '<fg=yellow>Skipped (no company)</>'];
                    continue;
                }

                $match = $this->findApplicant($rawName, $applicants);

                if ($match['status'] === 'ignored') {
                    $stats[$sheetName]['ignored']++;
                    $results[] = [$sheetName, $rowIndex, $rawName, $rawCompany, '<fg=gray>Ignored (stub/ambiguous name)</>'];
                    continue;
                }

                if ($match['status'] === 'not_found') {
                    $stats[$sheetName]['not_found']++;
                    $review[]  = [$sheetName, $rowIndex, $rawName, $rawCompany];
                    $results[] = [$sheetName, $rowIndex, "<fg=red>{$rawName}</>", $rawCompany, '<fg=red>Not found in batch</>'];
                    continue;
                }

                if ($match['status'] === 'ambiguous') {
                    $ids = implode(', ', $match['ids']);
                    $stats[$sheetName]['ambiguous']++;
                    $review[]  = [$sheetName, $rowIndex, $rawName, "Ambiguous IDs: {$ids}"];
                    $results[] = [$sheetName, $rowIndex, $rawName, $rawCompany, "<fg=magenta>Ambiguous ({$ids})</>"];
                    continue;
                }

                /** @var Applicant $applicant */
                $applicant   = $match['applicant'];
                $displayName = trim("{$applicant->last_name}, {$applicant->first_name} {$applicant->middle_name}");

                try {
                    $status = $isDryRun
                        ? 'Would update'
                        : $this->applyCompany($applicant, $batch, $rawCompany, $groupId);

                    $stats[$sheetName]['matched']++;
                    $results[] = [$sheetName, $rowIndex, "{$displayName} (ID: {$applicant->id})", $rawCompany, "<fg=green>{$status}</>"];
                } catch (Throwable $e) {
                    $stats[$sheetName]['errors']++;
                    $review[]  = [$sheetName, $rowIndex, $rawName, 'ERROR: ' . $e->getMessage()];
                    $results[] = [$sheetName, $rowIndex, "{$displayName} (ID: {$applicant->id})", $rawCompany, '<fg=red>Error (rolled back)</>'];
                }
            }
        }

        $this->newLine();
        $this->table(
            ['Sheet', 'Row', 'Applicant', 'Company', 'Status'],
            $showAll ? $results : array_slice($results, 0, 40)
        );

        if (! $showAll && count($results) > 40) {
            $this->comment('Showing first 40 rows. Pass --all to see all ' . count($results) . '.');
        }

        if ($review !== []) {
            $this->newLine();
            $this->warn('Rows needing manual review (' . count($review) . '):');
            $this->table(['Sheet', 'Row', 'Excel name', 'Company / Note'], $review);
        }

        $this->newLine();
        $summary = [];
        $totals  = ['matched' => 0, 'not_found' => 0, 'ambiguous' => 0, 'ignored' => 0, 'skipped' => 0, 'errors' => 0];

        foreach ($stats as $sheet => $s) {
            $summary[] = [$sheet, $s['matched'], $s['not_found'], $s['ambiguous'], $s['ignored'], $s['skipped'], $s['errors']];
            foreach ($totals as $k => $_) {
                $totals[$k] += $s[$k];
            }
        }

        $this->table(['Sheet', 'Matched', 'Not found', 'Ambiguous', 'Ignored', 'Skipped', 'Errors'], $summary);
        $this->info(sprintf(
            'Total matched: %d | Not found: %d | Ambiguous: %d | Ignored: %d | Skipped: %d | Errors: %d',
            $totals['matched'], $totals['not_found'], $totals['ambiguous'], $totals['ignored'], $totals['skipped'], $totals['errors']
        ));

        if ($isDryRun) {
            $this->warn('Dry run complete. Nothing was written.');
        }

        return self::SUCCESS;
    }

    private function resolveBatchGroups(Batch $batch): array
    {
        if (! Schema::hasTable('batch_groups')) {
            return [];
        }

        $defs = [
            'G1' => ['name' => 'Group 1', 'color' => '#3B82F6'],
            'G2' => ['name' => 'Group 2', 'color' => '#10B981'],
            'G3' => ['name' => 'Group 3', 'color' => '#F59E0B'],
        ];

        $map = [];

        foreach ($defs as $key => $def) {
            $group = DB::table('batch_groups')
                ->where('batch_id', $batch->id)
                ->where(function ($q) use ($def, $key) {
                    $q->where('name', $def['name'])
                      ->orWhere('name', $key)
                      ->orWhere('name', 'like', "%{$def['name']}%");
                })
                ->first();

            if ($group !== null) {
                $map[$key] = (int) $group->id;
            } else {
                $id = DB::table('batch_groups')->insertGetId([
                    'batch_id'   => $batch->id,
                    'name'       => $def['name'],
                    'color'      => $def['color'],
                    'max_slots'  => 60,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $map[$key] = (int) $id;
            }
        }

        return $map;
    }

    private function resolveDefaultCategoryId(): ?int
    {
        if (! Schema::hasColumn('companies', 'category_id')) {
            return null;
        }

        $existing = Company::whereNotNull('category_id')->latest('id')->value('category_id');
        if ($existing !== null && CompanyCategory::where('id', $existing)->exists()) {
            return (int) $existing;
        }

        $category = CompanyCategory::where('slug', 'general-construction')
            ->orWhere('name', 'like', '%Construction%')
            ->first();

        if ($category !== null) {
            return (int) $category->id;
        }

        $first = CompanyCategory::first();
        return $first !== null ? (int) $first->id : 1;
    }

    private function resolveTargetSheets(array $all, string $filter): array
    {
        $filter = trim($filter);
        if ($filter === '*' || $filter === '') {
            return $all;
        }

        $wanted = array_map(fn (string $s) => strtolower(trim($s)), explode(',', $filter));

        return array_values(array_filter(
            $all,
            fn (string $s) => in_array(strtolower(trim($s)), $wanted, true)
        ));
    }

    private function detectColumns(array $rows): array
    {
        $nameKeywords = ['name', 'applicant', 'trainee', 'nama'];
        $compKeywords = ['company', 'employer', 'host', 'receiving', 'accepting'];

        foreach (array_slice($rows, 0, 15, true) as $rIdx => $row) {
            $nameCol = null;
            $compCol = null;

            foreach ($row as $col => $cell) {
                $val = strtolower(trim((string) $cell));
                if ($val === '') {
                    continue;
                }

                if ($nameCol === null && ! str_contains($val, 'company') && $this->containsAny($val, $nameKeywords)) {
                    $nameCol = $col;
                }

                if ($compCol === null && $this->containsAny($val, $compKeywords)) {
                    $compCol = $col;
                }
            }

            if ($nameCol !== null && $compCol !== null) {
                return ['name_col' => $nameCol, 'company_col' => $compCol, 'header_row' => (int) $rIdx];
            }
        }

        return ['name_col' => null, 'company_col' => null, 'header_row' => 0];
    }

    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function isNoiseRow(string $name): bool
    {
        if ($name === '' || is_numeric($name)) {
            return true;
        }

        $upper = strtoupper($name);
        foreach (['TOTAL', 'PAGE', 'GROUP'] as $prefix) {
            if (str_starts_with($upper, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function cleanCompanyName(string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', $name) ?? $name);
    }

    private function normalize(string $str): string
    {
        $str = str_replace(['Ñ', 'ñ', 'Ň', 'ň'], 'N', $str);

        $ascii = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $str) : false;
        $str   = $ascii !== false ? $ascii : $str;

        $str = strtoupper($str);
        $str = preg_replace('/[^A-Z0-9\s]/', ' ', $str) ?? '';
        $str = preg_replace('/\b(JR|SR|III|II|IV|I|NMN)\b/', ' ', $str) ?? '';

        $str = preg_replace('/\bDE\s+LA\b/', 'DELA', $str) ?? '';
        $str = preg_replace('/\bDE\s+LOS\b/', 'DELOS', $str) ?? '';
        $str = preg_replace('/\bDE\s+LEON\b/', 'DELEON', $str) ?? '';
        $str = preg_replace('/\bDE\s+GUZMAN\b/', 'DEGUZMAN', $str) ?? '';
        $str = preg_replace('/\bDE\s+CASTRO\b/', 'DECASTRO', $str) ?? '';
        $str = preg_replace('/\bDE\s+JESUS\b/', 'DEJESUS', $str) ?? '';

        return trim(preg_replace('/\s+/', ' ', $str) ?? '');
    }

    /** @return string[] */
    private function tokens(string $normalized): array
    {
        return array_values(array_filter(
            explode(' ', $normalized),
            fn (string $w) => strlen($w) > 1
        ));
    }

    private function tokenMatches(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        $len = max(strlen($a), strlen($b));

        if ($len >= 6) {
            return levenshtein($a, $b) <= 2;
        }

        if ($len >= 4) {
            return levenshtein($a, $b) <= 1;
        }

        return false;
    }

    private function findApplicant(string $rawName, Collection $applicants): array
    {
        $target       = $this->normalize($rawName);
        $targetTokens = $this->tokens($target);

        if (count($targetTokens) < 2 || ! $this->hasLongToken($targetTokens)) {
            return ['status' => 'ignored'];
        }

        $exact   = [];
        $partial = [];

        foreach ($applicants as $app) {
            $ln = $this->normalize((string) $app->last_name);
            $fn = $this->normalize((string) $app->first_name);
            $mn = $this->normalize((string) $app->middle_name);

            if (strlen($ln) < 2 || strlen($fn) < 2) {
                continue;
            }

            $forms = array_values(array_unique(array_filter(array_map(
                'trim',
                [
                    "{$ln} {$fn}",
                    "{$ln} {$fn} {$mn}",
                    "{$ln} {$mn} {$fn}",
                    "{$fn} {$ln}",
                    "{$fn} {$mn} {$ln}",
                ]
            ))));

            if (in_array($target, $forms, true)) {
                $exact[] = $app;
                continue;
            }

            $lnTokens = $this->tokens($ln);
            $fnTokens = $this->tokens($fn);

            $lastNameHit  = $lnTokens !== [] && array_diff($lnTokens, $targetTokens) === [];
            $firstNameHit = array_intersect($fnTokens, $targetTokens) !== [];

            if ($lastNameHit && $firstNameHit) {
                $partial[] = $app;
            }
        }

        $pool = $exact !== [] ? $exact : $partial;

        if ($pool === []) {
            foreach ($applicants as $app) {
                $ln = $this->normalize((string) $app->last_name);
                $fn = $this->normalize((string) $app->first_name);

                if (strlen($ln) < 2 || strlen($fn) < 2) {
                    continue;
                }

                $lnTokens = $this->tokens($ln);
                $fnTokens = $this->tokens($fn);

                $lnHit = false;
                foreach ($lnTokens as $lt) {
                    foreach ($targetTokens as $tt) {
                        if ($this->tokenMatches($lt, $tt)) {
                            $lnHit = true;
                            break 2;
                        }
                    }
                }

                $fnHit = false;
                foreach ($fnTokens as $ft) {
                    foreach ($targetTokens as $tt) {
                        if ($this->tokenMatches($ft, $tt)) {
                            $fnHit = true;
                            break 2;
                        }
                    }
                }

                if ($lnHit && $fnHit) {
                    $partial[] = $app;
                }
            }
            $pool = $partial;
        }

        if (count($pool) === 1) {
            return ['status' => 'matched', 'applicant' => $pool[0]];
        }

        if (count($pool) > 1) {
            return ['status' => 'ambiguous', 'ids' => array_map(fn (Applicant $a) => $a->id, $pool)];
        }

        return ['status' => 'not_found'];
    }

    private function hasLongToken(array $tokens): bool
    {
        foreach ($tokens as $t) {
            if (strlen($t) >= 3) {
                return true;
            }
        }

        return false;
    }

    private function resolveOrCreateCompany(string $companyName): Company
    {
        $company = Company::where('name', $companyName)->first();
        if ($company !== null) {
            return $company;
        }

        $base = strtoupper(preg_replace('/[^A-Z0-9]/', '_', $companyName) ?? '');
        $base = trim(preg_replace('/_+/', '_', $base) ?? '', '_');

        if (strlen($base) < 3) {
            $base = 'COMP';
        }

        $base = substr($base, 0, 20);
        $code = $base;
        $seq  = 1;

        while (Company::where('code', $code)->exists()) {
            $code = substr($base, 0, 16) . '_' . $seq;
            $seq++;
        }

        $payload = [
            'code'        => $code,
            'name'        => $companyName,
            'country'     => 'Japan',
            'is_active'   => true,
            'category_id' => $this->defaultCategoryId,
        ];

        return Company::create($payload);
    }

    private function applyCompany(Applicant $applicant, Batch $batch, string $companyName, ?int $batchGroupId = null): string
    {
        return DB::transaction(function () use ($applicant, $batch, $companyName, $batchGroupId) {
            $company = $this->resolveOrCreateCompany($companyName);

            $batchUpdate = [
                'deployment_company' => $companyName,
                'updated_at'         => now(),
            ];

            if ($batchGroupId !== null) {
                $batchUpdate['batch_group_id'] = $batchGroupId;
            }

            DB::table('applicant_batches')
                ->where('applicant_id', $applicant->id)
                ->where('batch_id', $batch->id)
                ->update($batchUpdate);

            $internship = ApplicantInternship::query()
                ->where('applicant_id', $applicant->id)
                ->latest('id')
                ->first();

            $program = $batch->internshipProgram ?? $this->defaultProgram;

            if ($internship !== null) {
                $internship->batch_id             = $batch->id;
                $internship->receiving_company_id = $company->id;
                $internship->accepting_company_id = $batch->accepting_company_id ?? $company->id;

                if (empty($internship->job_description)) {
                    $internship->job_description = $batch->default_job_description ?? $program?->trade ?? 'Construction';
                }

                $internship->save();

                return 'Updated (batch + group + internship)';
            }

            if ($program === null) {
                return 'Updated (batch + group only, no valid program)';
            }

            ApplicantInternship::create([
                'applicant_id'           => $applicant->id,
                'batch_id'               => $batch->id,
                'internship_program_id'  => $program->id,
                'program_type'           => $program->program_type ?? 'TITP',
                'status'                 => InternshipStatus::Pending,
                'is_current'             => true,
                'dispatching_company_id' => $program->dispatching_company_id ?? null,
                'accepting_company_id'   => $batch->accepting_company_id ?? $company->id,
                'receiving_company_id'   => $company->id,
                'contract_start'         => $batch->contract_start,
                'contract_end'           => $batch->contract_end,
                'contract_years'         => $batch->contract_years ?? 3,
                'job_description'        => $batch->default_job_description ?? $program->trade ?? 'Construction',
                'place_of_internship'    => $batch->place_of_internship_override,
                'municipality'           => $batch->municipality,
                'stipend_amount'         => $batch->stipend_amount,
                'meal_allowance_amount'  => $batch->meal_allowance_amount,
                'work_days'              => $batch->work_days,
                'day_off'                => $batch->day_off,
                'time_start'             => $batch->time_start,
                'time_end'               => $batch->time_end,
                'lunch_break'            => $batch->lunch_break,
            ]);

            return 'Updated (batch + group + created internship)';
        });
    }
}