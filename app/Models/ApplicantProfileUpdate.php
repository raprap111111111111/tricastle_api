<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApplicantProfileUpdate extends Model
{
    protected $table = 'applicant_profile_updates';

    protected $fillable = [
        'applicant_id',
        'proposed_payload',
        'status',
        'decline_reason',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'proposed_payload' => 'array',
        'reviewed_at'      => 'datetime',
        'created_at'       => 'datetime',
        'updated_at'       => 'datetime',
    ];

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(Applicant::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}