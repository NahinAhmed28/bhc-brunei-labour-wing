<?php

use App\Http\Controllers\ApplicantSyncController;
use App\Http\Middleware\EnsureApplicantEntryApiKey;
use Illuminate\Support\Facades\Route;

// Applicant Entry -> BHC Brunei worker sync (one applicant or a list, upsert by applicant_entry_id).
Route::post('/applicant-entry/workers', ApplicantSyncController::class)
    ->middleware([EnsureApplicantEntryApiKey::class, 'throttle:120,1'])
    ->name('api.applicant-entry.workers');
