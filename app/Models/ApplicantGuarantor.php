<?php

namespace App\Models;

use App\Enums\CivilStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApplicantGuarantor extends Model
{
    use HasFactory;

    protected $fillable = [
        'applicant_id',
        'sequence',
        'full_name',
        'date_of_birth',
        'age',
        'civil_status',
        'nationality',
        'address',
        'residence_cert_no',
        'residence_cert_issued_at',
        'residence_cert_place',
        'relationship',
    ];

    protected $casts = [
        'sequence'                 => 'integer',
        'age'                      => 'integer',
        'date_of_birth'            => 'date',
        'residence_cert_issued_at' => 'date',
        'civil_status'             => CivilStatus::class,
    ];

    protected $appends = ['computed_age'];

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(Applicant::class);
    }

    public function getComputedAgeAttribute(): ?int
    {
        if (! $this->date_of_birth) {
            return $this->age;
        }

        return Carbon::parse($this->date_of_birth)->age;
    }

    /**
     * Safely mutate civil_status to a scalar string before database insertion
     */
    public function setCivilStatusAttribute($value): void
    {
        if ($value instanceof CivilStatus) {
            $this->attributes['civil_status'] = $value->value;
            return;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));

            // Map common Filipino form variations safely
            $aliases = [
                'widower'         => 'widowed',
                'live-in'         => 'live_in_partner',
                'live in'         => 'live_in_partner',
                'live-in partner' => 'live_in_partner',
                'common law'      => 'live_in_partner',
            ];
            $normalized = $aliases[$normalized] ?? $normalized;

            $enum = CivilStatus::tryFrom($normalized);
            $this->attributes['civil_status'] = $enum?->value;
            return;
        }

        $this->attributes['civil_status'] = null;
    }
}
