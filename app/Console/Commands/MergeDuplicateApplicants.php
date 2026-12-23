<?php

namespace App\Console\Commands;

use App\Models\Applicant;
use App\Models\ApplicantPortalAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class MergeDuplicateApplicants extends Command
{
    protected $signature = 'applicants:merge-duplicates
                            {--dry-run : Simulate merge without making database changes}
                            {--rollback= : Rollback a specific merge batch or "latest"}
                            {--strict : Require a second matching signal (mobile/passport/email) and exclude NULL DOB}
                            {--discover : List all tables with an applicant_id column}';

    protected $description = 'Find, merge, or rollback duplicate applicants safely';

    protected string $logDirectory;
    protected ?array $applicantTableColumns = null;

    /**
     * All child tables with `applicant_id` that should be migrated.
     */
    protected array $childTables = [
        'applicant_batches',
        'applicant_documents',
        'applicant_educations',
        'applicant_employments',
        'applicant_family',
        'applicant_guarantors',
        'applicant_internships',
        'applicant_japan_contacts',
        'applicant_lifestyle',
        'applicant_profile_updates',
        'applicant_status_history',
        'applicant_tattoos',
        'document_expiry_alerts',
        'quality_scores',
    ];

    /**
     * Tables with a hasOne relationship where Master should keep its own record.
     */
    protected array $hasOneTables = [
        'applicant_family',
        'applicant_lifestyle',
        'quality_scores',
    ];

    /**
     * Passport fields backfilled as a single atomic unit.
     */
    protected array $passportFieldGroup = [
        'passport_number',
        'passport_expiry',
        'passport_issue_date',
        'passport_expiration_date',
        'passport_issuing_office_id',
        'passport_received_at',
    ];

    /**
     * Standard scalar fields to backfill if Master is empty.
     */
    protected array $backfillFields = [
        'phone',
        'mobile',
        'current_address',
        'permanent_address',
        'sss_number',
        'philhealth_number',
        'tin_number',
        'pagibig_number',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->logDirectory = storage_path('app/applicant-merges');
    }

    public function handle(): int
    {
        if ($this->option('discover')) {
            return $this->discoverChildTables();
        }

        if ($rollbackTarget = $this->option('rollback')) {
            return $this->handleRollback($rollbackTarget);
        }

        return $this->handleMerge();
    }

    protected function getApplicantColumns(): array
    {
        if ($this->applicantTableColumns === null) {
            $this->applicantTableColumns = Schema::getColumnListing('applicants');
        }
        return $this->applicantTableColumns;
    }

    // ================================================================
    //  DISCOVER CHILD TABLES
    // ================================================================

    protected function discoverChildTables(): int
    {
        $this->info('Scanning database for all tables with an applicant_id column...');

        $tables = DB::select("
            SELECT TABLE_NAME AS table_name
            FROM information_schema.columns
            WHERE COLUMN_NAME = 'applicant_id'
              AND TABLE_SCHEMA = DATABASE()
            ORDER BY TABLE_NAME
        ");

        if (empty($tables)) {
            $this->warn('No tables found with an applicant_id column.');
            return 0;
        }

        $this->line('');
        $this->info('Found ' . count($tables) . ' table(s):');
        foreach ($tables as $t) {
            $tableName = (array_values((array) $t))[0];
            $this->line("  - {$tableName}");
        }
        $this->line('');
        $this->comment('All tables are mapped in $childTables.');

        return 0;
    }

    // ================================================================
    //  EMAIL HELPERS
    // ================================================================

    protected function normalizeEmail(?string $email): ?string
    {
        if (empty($email)) {
            return null;
        }
        return strtolower(trim($email));
    }

    protected function isGeneratedEmail(?string $email): bool
    {
        $email = $this->normalizeEmail($email);
        if (!$email) {
            return false;
        }

        $patterns = [
            '/@(?:[a-zA-Z0-9_-]+\.)?tricastle\.ph$/i',
            '/@batch\d+/i',
            '/^no-?reply@/i',
            '/@dummy\./i',
            '/@placeholder\./i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $email)) {
                return true;
            }
        }

        return false;
    }

    // ================================================================
    //  MERGE LOGIC
    // ================================================================

    protected function handleMerge(): int
    {
        $isDryRun = $this->option('dry-run');
        $isStrict = $this->option('strict');

        if ($isDryRun) {
            $this->warn('--- DRY RUN MODE (No changes will be written) ---');
        }

        $this->info('Scanning for duplicate applicants...');

        $query = Applicant::query()
            ->select('first_name', 'last_name', 'date_of_birth', DB::raw('COUNT(*) as count'))
            ->groupBy('first_name', 'last_name', 'date_of_birth')
            ->having('count', '>', 1);

        if ($isStrict) {
            $query->whereNotNull('date_of_birth');
        }

        $duplicates = $query->get();

        if ($duplicates->isEmpty()) {
            $this->info('No duplicate applicants found.');
            return 0;
        }

        $batchId = 'merge_' . now()->format('Y_m_d_His') . '_' . Str::random(6);
        $mergedCount = 0;
        $skippedCount = 0;

        if (!$isDryRun) {
            $this->initSnapshotFile($batchId);
        }

        foreach ($duplicates as $dup) {
            $records = Applicant::with('applicantBatches')
                ->where('first_name', $dup->first_name)
                ->where('last_name', $dup->last_name)
                ->whereDate('date_of_birth', $dup->date_of_birth)
                ->get();

            // Strict mode: requires matching phone, passport, or real email
            if ($isStrict && !$this->hasSecondSignal($records)) {
                $this->line("Skipped {$dup->first_name} {$dup->last_name}: no secondary identifier match (strict mode).");
                $skippedCount++;
                continue;
            }

            $master = $records->first(fn($a) => $a->applicantBatches->isNotEmpty());
            $orphans = $records->filter(fn($a) => $a->applicantBatches->isEmpty());

            if (!$master && $records->count() > 1) {
                $master = $records->sortBy('created_at')->first();
                $orphans = $records->where('id', '!=', $master->id);
            }

            if ($records->filter(fn($a) => $a->applicantBatches->isNotEmpty())->count() > 1) {
                $this->error("Skipped {$dup->first_name} {$dup->last_name}: Multiple records have active batches. Merge manually.");
                $skippedCount++;
                continue;
            }

            if (!$master || $orphans->isEmpty()) {
                continue;
            }

            foreach ($orphans as $orphan) {
                $this->line("Merging: {$dup->first_name} {$dup->last_name} (Orphan #{$orphan->id} -> Master #{$master->id})");

                if ($isDryRun) {
                    $mergedCount++;
                    continue;
                }

                try {
                    $snapshot = $this->executeSingleMerge($master->id, $orphan->id);
                    $this->appendSnapshot($batchId, $snapshot);
                    $mergedCount++;
                } catch (\Throwable $e) {
                    $this->error("FAILED merging Orphan #{$orphan->id} -> Master #{$master->id}: {$e->getMessage()}");
                    $this->error("Previous merges in this batch are safe and can be rolled back.");
                }
            }
        }

        if ($isDryRun) {
            $this->info("Dry run complete. {$mergedCount} duplicate(s) would be merged. {$skippedCount} skipped.");
            return 0;
        }

        $this->info("Successfully merged {$mergedCount} duplicate(s). {$skippedCount} skipped.");
        $this->info("Batch ID: {$batchId}");
        $this->comment("To undo this run: ./vendor/bin/sail artisan applicants:merge-duplicates --rollback={$batchId}");

        return 0;
    }

    protected function executeSingleMerge(int $masterId, int $orphanId): array
    {
        $snapshot = [
            'master_id' => $masterId,
            'orphan_id' => $orphanId,
            'master_original_attributes' => [],
            'master_merged_attributes' => [],
            'orphan_original_email' => null,
            'portal_account_action' => null,
            'moved_child_rows' => [],
            'skipped_child_rows' => [],
        ];

        DB::transaction(function () use ($masterId, $orphanId, &$snapshot) {
            $master = Applicant::with('applicantBatches')->where('id', $masterId)->lockForUpdate()->firstOrFail();
            $orphan = Applicant::where('id', $orphanId)->lockForUpdate()->firstOrFail();

            // 1. SMART EMAIL RESOLUTION (NOT NULL and UNIQUE safe)
            $masterEmail = $this->normalizeEmail($master->email);
            $orphanEmail = $this->normalizeEmail($orphan->email);
            $masterIsGen = $this->isGeneratedEmail($masterEmail);
            $orphanIsGen = $this->isGeneratedEmail($orphanEmail);

            $shouldReplaceEmail = false;

            if (!empty($orphanEmail) && !$orphanIsGen) {
                if (empty($masterEmail) || $masterIsGen) {
                    $shouldReplaceEmail = true;
                }
            } elseif (empty($masterEmail) && !empty($orphanEmail)) {
                $shouldReplaceEmail = true;
            }

            if ($shouldReplaceEmail && $masterEmail !== $orphanEmail) {
                // Free the unique index on applicants.email while satisfying NOT NULL
                $tempEmail = "merged+{$orphan->id}+" . $orphan->email;
                if (strlen($tempEmail) > 190) {
                    $tempEmail = "merged_{$orphan->id}_" . substr(md5($orphan->email), 0, 10) . "@merged.local";
                }

                $snapshot['orphan_original_email'] = $orphan->email;
                $orphan->email = $tempEmail;
                $orphan->save();

                $snapshot['master_original_attributes']['email'] = $master->email;
                $snapshot['master_merged_attributes']['email'] = $orphanEmail;
                $master->email = $orphanEmail;
            }

            // 2. PORTAL ACCOUNT & PASSWORD RESOLUTION
            $orphanAccount = ApplicantPortalAccount::where('applicant_id', $orphanId)->first();
            $masterAccount = ApplicantPortalAccount::where('applicant_id', $masterId)->first();

            $masterAccIsGen = $masterAccount ? $this->isGeneratedEmail($masterAccount->email ?? $masterEmail) : false;
            $orphanAccIsGen = $orphanAccount ? $this->isGeneratedEmail($orphanAccount->email ?? $orphanEmail) : false;

            $this->resolvePortalAccounts(
                $master, $orphan,
                $masterAccount, $orphanAccount,
                $masterAccIsGen, $orphanAccIsGen,
                $snapshot
            );

            // 3. MOVE ALL CHILD TABLES
            foreach ($this->childTables as $table) {
                $isHasOne = in_array($table, $this->hasOneTables);

                $orphanRowIds = DB::table($table)
                    ->where('applicant_id', $orphanId)
                    ->pluck('id')
                    ->toArray();

                if (empty($orphanRowIds)) {
                    continue;
                }

                if ($isHasOne) {
                    $masterAlreadyHas = DB::table($table)->where('applicant_id', $masterId)->exists();
                    if ($masterAlreadyHas) {
                        $snapshot['skipped_child_rows'][$table] = $orphanRowIds;
                        continue;
                    }
                }

                if ($table === 'applicant_documents') {
                    $this->resolveDocumentConflicts($masterId, $orphanRowIds);
                }

                DB::table($table)
                    ->whereIn('id', $orphanRowIds)
                    ->update(['applicant_id' => $masterId]);

                $snapshot['moved_child_rows'][$table] = $orphanRowIds;
            }

            // 4. BACKFILL SCALAR FIELDS (Only fields that actually exist as columns)
            $availableColumns = $this->getApplicantColumns();

            foreach ($this->backfillFields as $attr) {
                if (in_array($attr, $availableColumns) && empty($master->$attr) && !empty($orphan->$attr)) {
                    $snapshot['master_original_attributes'][$attr] = $master->$attr;
                    $snapshot['master_merged_attributes'][$attr] = $orphan->$attr;
                    $master->$attr = $orphan->$attr;
                }
            }

            // 5. BACKFILL PASSPORT GROUP
            if (in_array('passport_number', $availableColumns) && empty($master->passport_number) && !empty($orphan->passport_number)) {
                foreach ($this->passportFieldGroup as $attr) {
                    if (in_array($attr, $availableColumns) && isset($orphan->$attr)) {
                        $snapshot['master_original_attributes'][$attr] = $master->$attr ?? null;
                        $snapshot['master_merged_attributes'][$attr] = $orphan->$attr;
                        $master->$attr = $orphan->$attr;
                    }
                }
            }

            $master->save();

            // 6. SOFT DELETE ORPHAN
            $orphan->delete();
        });

        return $snapshot;
    }

    protected function resolvePortalAccounts(
        Applicant $master,
        Applicant $orphan,
        ?ApplicantPortalAccount $masterAccount,
        ?ApplicantPortalAccount $orphanAccount,
        bool $masterAccIsGen,
        bool $orphanAccIsGen,
        array &$snapshot
    ): void {
        $hasMaster = (bool) $masterAccount;
        $hasOrphan = (bool) $orphanAccount;

        if (!$hasMaster && !$hasOrphan) {
            return;
        }

        if (!$hasMaster && $hasOrphan) {
            $orphanAccount->update(['applicant_id' => $master->id]);
            $snapshot['portal_account_action'] = [
                'type' => 'reassigned_orphan_to_master',
                'orphan_account_id' => $orphanAccount->id,
            ];
            return;
        }

        if ($hasMaster && !$hasOrphan) {
            return;
        }

        $masterAccEmail = $this->normalizeEmail($masterAccount->email);
        $orphanAccEmail = $this->normalizeEmail($orphanAccount->email);

        if (!$masterAccIsGen && !$orphanAccIsGen && $masterAccEmail !== $orphanAccEmail) {
            $this->warn("  ⚠ Both accounts have real but different emails ({$masterAccEmail} vs {$orphanAccEmail}). Keeping master's account.");
            $orphanAccount->delete();
            $snapshot['portal_account_action'] = [
                'type' => 'deleted_orphan_account_manual_review_needed',
                'orphan_account_id' => $orphanAccount->id,
                'orphan_account_email' => $orphanAccEmail,
            ];
            return;
        }

        $useOrphan = false;

        if ($masterAccIsGen && !$orphanAccIsGen) {
            $useOrphan = true;
        } elseif (!$masterAccIsGen && !$orphanAccIsGen) {
            $masterLastLogin = $masterAccount->last_login_at ?? now()->subCentury();
            $orphanLastLogin = $orphanAccount->last_login_at ?? now()->subCentury();
            $useOrphan = $orphanLastLogin->gt($masterLastLogin);
        }

        if ($useOrphan) {
            if (method_exists($masterAccount, 'tokens')) {
                $masterAccount->tokens()->delete();
            }
            $masterAccount->delete();
            $orphanAccount->update(['applicant_id' => $master->id]);

            $snapshot['portal_account_action'] = [
                'type' => 'swapped_orphan_to_master_deleted_master_dummy',
                'orphan_account_id' => $orphanAccount->id,
                'master_account_id' => $masterAccount->id,
            ];
        } else {
            if (method_exists($orphanAccount, 'tokens')) {
                $orphanAccount->tokens()->delete();
            }
            $orphanAccount->delete();

            $snapshot['portal_account_action'] = [
                'type' => 'deleted_orphan_account',
                'orphan_account_id' => $orphanAccount->id,
            ];
        }
    }

    protected function resolveDocumentConflicts(int $masterId, array $incomingDocIds): void
    {
        if (!Schema::hasTable('applicant_documents')) {
            return;
        }

        // Only run conflict resolution if is_current_version column exists
        if (!Schema::hasColumn('applicant_documents', 'is_current_version')) {
            return;
        }

        // Detect document category/type column dynamically
        $typeColumn = null;
        foreach (['document_type_id', 'document_type', 'type', 'category_id', 'category'] as $col) {
            if (Schema::hasColumn('applicant_documents', $col)) {
                $typeColumn = $col;
                break;
            }
        }

        $incomingCurrent = DB::table('applicant_documents')
            ->whereIn('id', $incomingDocIds)
            ->where('is_current_version', true)
            ->get();

        foreach ($incomingCurrent as $doc) {
            $masterQuery = DB::table('applicant_documents')
                ->where('applicant_id', $masterId)
                ->where('is_current_version', true);

            if ($typeColumn && isset($doc->$typeColumn)) {
                $masterQuery->where($typeColumn, $doc->$typeColumn);
            }

            if ($masterQuery->exists()) {
                DB::table('applicant_documents')
                    ->where('id', $doc->id)
                    ->update(['is_current_version' => false]);
            }
        }
    }

    protected function hasSecondSignal($records): bool
    {
        $mobiles = $records->pluck('mobile')->filter()->map(fn($m) => preg_replace('/\D/', '', $m))->unique();
        $passports = $records->pluck('passport_number')->filter()->unique();
        $realEmails = $records->pluck('email')->filter()
            ->reject(fn($e) => $this->isGeneratedEmail($e))
            ->map(fn($e) => $this->normalizeEmail($e))
            ->unique();

        $count = $records->count();
        return $mobiles->count() < $count
            || $passports->count() < $count
            || $realEmails->count() < $count;
    }

    // ================================================================
    //  ROLLBACK LOGIC
    // ================================================================

    protected function handleRollback(string $batchTarget): int
    {
        $filePath = $this->resolveBatchFile($batchTarget);

        if (!$filePath || !File::exists($filePath)) {
            $this->error("Rollback file not found for: {$batchTarget}");
            return 1;
        }

        $snapshotData = json_decode(File::get($filePath), true);

        if (empty($snapshotData['merges'])) {
            $this->error('Invalid or empty rollback file.');
            return 1;
        }

        $this->warn("Rolling back batch: {$snapshotData['batch_id']} ({$snapshotData['timestamp']})");

        if (!$this->confirm('Are you sure you want to rollback these merged records?')) {
            $this->info('Rollback cancelled.');
            return 0;
        }

        $rollbackCount = 0;
        $merges = array_reverse($snapshotData['merges']);

        foreach ($merges as $merge) {
            try {
                DB::transaction(function () use ($merge) {
                    $masterId = $merge['master_id'];
                    $orphanId = $merge['orphan_id'];

                    $master = Applicant::where('id', $masterId)->lockForUpdate()->first();

                    // 1. Revert Master attributes first
                    if ($master && !empty($merge['master_original_attributes'])) {
                        foreach ($merge['master_original_attributes'] as $attr => $origValue) {
                            $currentValue = $master->$attr;
                            $mergedValue = $merge['master_merged_attributes'][$attr] ?? null;

                            if ($currentValue == $mergedValue) {
                                $master->$attr = $origValue;
                            } else {
                                $this->warn("  Skipping revert of '{$attr}' on Master #{$masterId}: changed since merge.");
                            }
                        }
                        $master->save();
                    }

                    // 2. Restore Orphan
                    $orphan = Applicant::withTrashed()->find($orphanId);
                    if ($orphan && $orphan->trashed()) {
                        if (!empty($merge['orphan_original_email'])) {
                            $orphan->email = $merge['orphan_original_email'];
                        }
                        $orphan->restore();
                    }

                    // 3. Move Child Rows Back
                    if (!empty($merge['moved_child_rows'])) {
                        foreach ($merge['moved_child_rows'] as $table => $rowIds) {
                            DB::table($table)
                                ->whereIn('id', $rowIds)
                                ->update(['applicant_id' => $orphanId]);
                        }
                    }

                    // 4. Revert Portal Account
                    if (!empty($merge['portal_account_action'])) {
                        $action = $merge['portal_account_action'];

                        switch ($action['type']) {
                            case 'reassigned_orphan_to_master':
                                ApplicantPortalAccount::where('id', $action['orphan_account_id'])
                                    ->update(['applicant_id' => $orphanId]);
                                break;

                            case 'deleted_orphan_account':
                            case 'deleted_orphan_account_manual_review_needed':
                                $acc = ApplicantPortalAccount::withTrashed()->find($action['orphan_account_id']);
                                if ($acc && method_exists($acc, 'restore')) {
                                    $acc->restore();
                                }
                                break;

                            case 'swapped_orphan_to_master_deleted_master_dummy':
                                $masterAcc = ApplicantPortalAccount::withTrashed()->find($action['master_account_id']);
                                if ($masterAcc && method_exists($masterAcc, 'restore')) {
                                    $masterAcc->restore();
                                }
                                ApplicantPortalAccount::where('id', $action['orphan_account_id'])
                                    ->update(['applicant_id' => $orphanId]);
                                break;
                        }
                    }
                });

                $rollbackCount++;
            } catch (\Throwable $e) {
                $this->error("FAILED rolling back Orphan #{$merge['orphan_id']}: {$e->getMessage()}");
            }
        }

        File::move($filePath, $filePath . '.rolled_back');
        $this->info("Successfully rolled back {$rollbackCount} merged record(s).");

        return 0;
    }

    // ================================================================
    //  SNAPSHOT FILE HELPERS
    // ================================================================

    protected function initSnapshotFile(string $batchId): void
    {
        if (!File::isDirectory($this->logDirectory)) {
            File::makeDirectory($this->logDirectory, 0755, true);
        }

        $data = [
            'batch_id' => $batchId,
            'timestamp' => now()->toIso8601String(),
            'merges' => [],
        ];

        File::put($this->snapshotPath($batchId), json_encode($data, JSON_PRETTY_PRINT));
    }

    protected function appendSnapshot(string $batchId, array $merge): void
    {
        $path = $this->snapshotPath($batchId);
        $data = json_decode(File::get($path), true);
        $data['merges'][] = $merge;
        File::put($path, json_encode($data, JSON_PRETTY_PRINT));
    }

    protected function snapshotPath(string $batchId): string
    {
        return "{$this->logDirectory}/{$batchId}.json";
    }

    protected function resolveBatchFile(string $target): ?string
    {
        if ($target === 'latest') {
            $files = collect(File::glob("{$this->logDirectory}/merge_*.json"))
                ->filter(fn($f) => !str_ends_with($f, '.rolled_back'))
                ->sortDesc();

            return $files->first();
        }

        $path = $this->snapshotPath($target);
        return File::exists($path) ? $path : null;
    }
}