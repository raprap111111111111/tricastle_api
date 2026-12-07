<?php

use App\Http\Controllers\v1\VisaApplicationController;
use Illuminate\Support\Facades\Route;

// ─── Visa Generation Endpoints ──────────────────────────────────────────────
Route::post('visa-applications/bulk-generate', [VisaApplicationController::class, 'bulkGenerate'])
    ->name('visa-applications.bulk-generate');

Route::match(['get', 'post'], 'applicants/{applicant}/visa-word', [VisaApplicationController::class, 'generateByApplicant'])
    ->whereNumber('applicant')
    ->name('applicants.visa-word');

Route::match(['get', 'post'], 'internships/{internship}/visa', [VisaApplicationController::class, 'generate'])
    ->whereNumber('internship')
    ->name('internships.visa-word');