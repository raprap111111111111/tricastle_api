<?php

namespace App\Models;

use App\Enums\EducationLevel;
use App\Enums\EducationStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApplicantEducation extends Model
{
    use HasFactory;

    protected $table = 'applicant_educations';

    protected $fillable = [
        'applicant_id',
        'education_level',
        'education_status',
        'school_name',
        'course',
        'year_started',
        'year_ended',
        'honors',
        'remarks',
    ];

    protected $casts = [
        'year_started' => 'integer',
        'year_ended'   => 'integer',
    ];

    // ==========================================
    // Accessors & Mutators
    // ==========================================

    public function getEducationLevelAttribute(EducationLevel|string|null $value): ?EducationLevel
    {
        if ($value instanceof EducationLevel) {
            return $value;
        }

        return EducationLevel::tryFromString($value);
    }

    public function setEducationLevelAttribute(EducationLevel|string|null $value): void
    {
        if ($value instanceof EducationLevel) {
            $this->attributes['education_level'] = $value->value;
            return;
        }

        $enum = EducationLevel::tryFromString($value);
        $this->attributes['education_level'] = $enum?->value ?? ($value ? strtolower(trim((string)$value)) : EducationLevel::COLLEGE->value);
    }

    public function getEducationStatusAttribute(EducationStatus|string|null $value): ?EducationStatus
    {
        if ($value instanceof EducationStatus) {
            return $value;
        }

        return EducationStatus::tryFromString($value);
    }

    public function setEducationStatusAttribute(EducationStatus|string|null $value): void
    {
        if ($value instanceof EducationStatus) {
            $this->attributes['education_status'] = $value->value;
            return;
        }

        $enum = EducationStatus::tryFromString($value);
        $this->attributes['education_status'] = $enum?->value ?? EducationStatus::GRADUATE->value;
    }

    // ==========================================
    // Relationships
    // ==========================================

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(Applicant::class);
    }
}