<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApplicantFamily extends Model
{
    protected $table = 'applicant_family';

    protected $fillable = [
        'applicant_id',
        'spouse_name',
        'spouse_occupation',
        'spouse_contact',
        'spouse_salary',
        'spouse_salary_unit',
        'father_name',
        'father_occupation',
        'father_contact',
        'mother_name',
        'mother_occupation',
        'mother_contact',
        'emergency_contact_name',
        'emergency_contact_relationship',
        'emergency_contact_phone',
        'emergency_contact_address',
        'living_arrangement',
        'living_situation',
        'birth_order',
        'siblings_count',
        'siblings_description',
    ];

    protected $casts = [
        'spouse_salary'  => 'decimal:2',
        'birth_order'    => 'integer',
        'siblings_count' => 'integer',
    ];

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(Applicant::class);
    }
}