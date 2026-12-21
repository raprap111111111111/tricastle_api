<?php

namespace App\Models;

use App\Enums\ApplicantStatus;
use App\Enums\CivilStatus;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Applicant extends Model
{
    use HasFactory, SoftDeletes, LogsActivity;

    protected $fillable = [
        // ── Identity & Trade ──────────────────────────────────────────────
        'applicant_code',
        'applied_position',
        'trade_test_try',
        'trade_test_date',
        'first_name',
        'middle_name',
        'last_name',
        'suffix',
        'email',
        'phone',
        'mobile',
        'facebook_url',
        'date_of_birth',
        'birthplace',
        'gender',
        'civil_status',
        'religion',
        'number_of_children',
        'nationality',
        'english_proficiency_pct',

        // ── Physical ──────────────────────────────────────────────────────
        'height_cm',
        'weight_kg',
        'dominant_hand',
        'blood_type',

        // ── Address ───────────────────────────────────────────────────────
        'current_address',
        'permanent_address',
        'region',
        'province',
        'city',
        'barangay',
        'postal_code',

        // ── Passport / IDs ────────────────────────────────────────────────
        'passport_number',
        'passport_expiry',
        'passport_issuing_office_id',
        'passport_issue_date',
        'passport_received_at',
        'passport_expiration_date',
        'sss_number',
        'tin_number',
        'philhealth_number',
        'pagibig_number',

        // ── Skill / Trade ─────────────────────────────────────────────────
        'skill_category',
        'trade_or_occupation',

        // ── Language ──────────────────────────────────────────────────────
        'understands_basic_english',
        'jlpt_level',

        // ── Japan Deployment Readiness ────────────────────────────────────
        'willing_to_be_deployed',
        'japan_deployment_ready',
        'preferred_work_location',

        // ── Prior Japan Experience ────────────────────────────────────────
        'previous_japan_experience',
        'years_japan_experience',

        // ── TITP / SSW Certifications ────────────────────────────────────
        'has_titp_certificate',
        'titp_occupation',
        'ssw_eligible',

        // ── Salary / Present Job ──────────────────────────────────────────
        'expected_salary',
        'expected_salary_currency',
        'current_salary',
        'current_salary_currency',

        // ── Application Status & Staff Notes ──────────────────────────────
        'status',
        'rejection_reason',
        'remarks',
        'final_listed_at',
        'rejected_at',

        // ── Quality ───────────────────────────────────────────────────────
        'quality_score',
        'quality_grade',

        // ── Staff ─────────────────────────────────────────────────────────
        'assigned_staff_id',
        'reviewed_by',
        'created_by',
    ];

    protected $casts = [
        // ── Dates ─────────────────────────────────────────────────────────
        'date_of_birth'            => 'date',
        'trade_test_date'          => 'date',
        'passport_expiry'          => 'date',
        'passport_issue_date'      => 'date',
        'passport_received_at'     => 'date',
        'passport_expiration_date' => 'date',
        'final_listed_at'          => 'datetime',
        'rejected_at'              => 'datetime',

        // ── Numerics ──────────────────────────────────────────────────────
        'number_of_children'      => 'integer',
        'english_proficiency_pct' => 'integer',
        'height_cm'               => 'decimal:2',
        'weight_kg'               => 'decimal:2',
        'quality_score'           => 'decimal:2',
        'expected_salary'         => 'decimal:2',
        'current_salary'          => 'decimal:2',
        'years_japan_experience'  => 'integer',

        // ── Booleans ──────────────────────────────────────────────────────
        'understands_basic_english'  => 'boolean',
        'willing_to_be_deployed'     => 'boolean',
        'japan_deployment_ready'     => 'boolean',
        'previous_japan_experience'  => 'boolean',
        'has_titp_certificate'       => 'boolean',
        'ssw_eligible'               => 'boolean',

        // ── Enum & JSON ───────────────────────────────────────────────────
        'status'       => ApplicantStatus::class,
        'civil_status' => CivilStatus::class,
        'remarks'      => 'array',
    ];

    protected $appends = [
        'full_name',
        'age',
        'photo_url',
        'registered_at',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'first_name',
                'middle_name',
                'last_name',
                'suffix',
                'email',
                'status',
                'applied_position',
                'assigned_staff_id',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('Applicant');
    }

    protected static function booted(): void
    {
        static::creating(function (Applicant $applicant) {
            if (empty($applicant->applicant_code)) {
                $applicant->applicant_code = static::generateUniqueCode();
            }
            $applicant->status ??= ApplicantStatus::Pending;
        });
    }

    public static function generateUniqueCode(): string
    {
        $year   = now()->format('Y');
        $prefix = "TC-{$year}-";

        $lastCode = static::withTrashed()
            ->where('applicant_code', 'LIKE', $prefix . '%')
            ->orderBy('applicant_code', 'desc')
            ->value('applicant_code');

        $nextNumber = 1;
        if ($lastCode && str_starts_with($lastCode, $prefix)) {
            $lastNumber = (int) substr($lastCode, strlen($prefix));
            $nextNumber = $lastNumber + 1;
        }

        $code = sprintf('%s%05d', $prefix, $nextNumber);

        while (static::withTrashed()->where('applicant_code', $code)->exists()) {
            $nextNumber++;
            $code = sprintf('%s%05d', $prefix, $nextNumber);
        }

        return $code;
    }

    // ═══════════════════════════════════════════════════════
    // Accessors
    // ═══════════════════════════════════════════════════════

    protected function fullName(): Attribute
    {
        return Attribute::make(
            get: fn() => trim(implode(' ', array_filter([
                $this->first_name,
                $this->middle_name,
                $this->last_name,
                $this->suffix,
            ])))
        );
    }

    protected function age(): Attribute
    {
        return Attribute::make(
            get: fn() => $this->date_of_birth?->age,
        );
    }

    protected function registeredAt(): Attribute
    {
        return Attribute::make(
            get: fn() => $this->created_at?->toISOString() ?? (string) $this->created_at,
        );
    }

    protected function photoUrl(): Attribute
    {
        return Attribute::make(
            get: function () {
                if (!$this->relationLoaded('currentDocuments')) {
                    return null;
                }

                $idPhotoDoc = $this->currentDocuments
                    ->first(fn($doc) => $doc->relationLoaded('documentType') && in_array($doc->documentType?->code, ['ID_PHOTO', 'id_photo']));

                if ($idPhotoDoc && $idPhotoDoc->file_path) {
                    return asset('storage/' . ltrim($idPhotoDoc->file_path, '/'));
                }

                return null;
            }
        );
    }

    // ═══════════════════════════════════════════════════════
    // Relationships
    // ═══════════════════════════════════════════════════════

    public function lifestyle(): HasOne
    {
        return $this->hasOne(ApplicantLifestyle::class);
    }

    public function applicantBatches(): HasMany
    {
        return $this->hasMany(ApplicantBatch::class, 'applicant_id');
    }

    public function family(): HasOne
    {
        return $this->hasOne(ApplicantFamily::class);
    }

    public function tattoos(): HasMany
    {
        return $this->hasMany(ApplicantTattoo::class);
    }

    public function passportIssuingOffice(): BelongsTo
    {
        return $this->belongsTo(PassportIssuingOffice::class, 'passport_issuing_office_id');
    }

    public function passportOffice(): BelongsTo
    {
        return $this->belongsTo(PassportIssuingOffice::class, 'passport_issuing_office_id');
    }

    public function japanContacts(): HasMany
    {
        return $this->hasMany(ApplicantJapanContact::class);
    }

    public function educations(): HasMany
    {
        return $this->hasMany(ApplicantEducation::class)->orderBy('year_started', 'desc');
    }

    public function employments(): HasMany
    {
        return $this->hasMany(ApplicantEmployment::class)->orderBy('date_started', 'desc');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ApplicantDocument::class);
    }

    public function currentDocuments(): HasMany
    {
        return $this->hasMany(ApplicantDocument::class)->where('is_current_version', true);
    }

    public function portalAccount(): HasOne
    {
        return $this->hasOne(ApplicantPortalAccount::class);
    }

    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_staff_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function guarantors(): HasMany
    {
        return $this->hasMany(ApplicantGuarantor::class)->orderBy('sequence');
    }
    public function batches(): BelongsToMany
    {
        return $this->belongsToMany(Batch::class, 'applicant_batches', 'applicant_id', 'batch_id');
    }
    public function internships(): HasMany
    {
        // If your model is named ApplicantInternship:
        return $this->hasMany(ApplicantInternship::class);

        // OR if your model is named Internship:
        // return $this->hasMany(Internship::class);
}
}
