<?php

use App\Http\Controllers\AgencyController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\ConfigurationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DocumentRequirementController;
use App\Http\Controllers\PortalAccountController;
use App\Http\Controllers\PortalDocumentController;
use App\Http\Controllers\PortalPasswordController;
use App\Http\Controllers\PortalTokenController;
use App\Http\Controllers\PortalUserController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TokenCategoryController;
use App\Http\Controllers\TokenController;
use App\Http\Controllers\TokenFeedbackController;
use App\Http\Controllers\TokenReviewController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WorkerController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'show'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.attempt');
});
Route::middleware('auth')->group(function () {
    Route::prefix('portal')->name('portal.')->middleware('role:agency,company')->group(function () {
        Route::get('/', [PortalTokenController::class, 'dashboard'])->name('dashboard');
        Route::get('/password', [PortalPasswordController::class, 'edit'])->name('password.edit');
        Route::put('/password', [PortalPasswordController::class, 'update'])->name('password.update');
        Route::resource('tokens', PortalTokenController::class)->except('destroy');
        Route::get('/tokens/{token}/pdf', [TokenController::class, 'pdf'])->name('tokens.pdf')->can('downloadPdf', 'token');
        Route::post('/tokens/{token}/resubmit', [PortalTokenController::class, 'resubmit'])->name('tokens.resubmit')->can('resubmit', 'token');
        Route::post('/tokens/{token}/documents', [DocumentController::class, 'storeToken'])->name('tokens.documents.store')->can('uploadDocuments', 'token');
        Route::put('/tokens/{token}/documents/{document}', [DocumentController::class, 'updateToken'])->name('tokens.documents.update')->can('uploadDocuments', 'token');
        Route::get('/tokens/{token}/documents/{document}', [PortalDocumentController::class, 'download'])->name('tokens.documents.download');
        Route::get('/tokens/{token}/documents/{document}/preview', [PortalDocumentController::class, 'preview'])->name('tokens.documents.preview');
    });
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::resource('companies', CompanyController::class)->except('show')->middleware('role:super-admin,administrator');
    Route::resource('agencies', AgencyController::class)->except('show')->middleware('role:super-admin,administrator');
    Route::middleware('role:super-admin,administrator')->group(function () {
        Route::post('/agencies/{agency}/portal', [PortalAccountController::class, 'storeAgency'])->name('agencies.portal.store');
        Route::put('/agencies/{agency}/portal/password', [PortalAccountController::class, 'resetAgency'])->name('agencies.portal.password');
        Route::patch('/agencies/{agency}/portal/status', [PortalAccountController::class, 'statusAgency'])->name('agencies.portal.status');
        Route::post('/companies/{company}/portal', [PortalAccountController::class, 'storeCompany'])->name('companies.portal.store');
        Route::put('/companies/{company}/portal/password', [PortalAccountController::class, 'resetCompany'])->name('companies.portal.password');
        Route::patch('/companies/{company}/portal/status', [PortalAccountController::class, 'statusCompany'])->name('companies.portal.status');
        Route::resource('portal-users', PortalUserController::class)->parameters(['portal-users' => 'user']);
        Route::resource('token-categories.document-requirements', DocumentRequirementController::class)->except('index', 'show')->scoped(['document_requirement' => 'id']);
    });
    Route::get('/configuration', [ConfigurationController::class, 'index'])->name('configuration')->middleware('role:super-admin');
    Route::post('/configuration/desks', [ConfigurationController::class, 'desk'])->name('configuration.desks')->middleware('role:super-admin');
    Route::resource('token-categories', TokenCategoryController::class)->except('show')->middleware('role:super-admin,administrator');
    Route::resource('tokens', TokenController::class)->only('index');
    Route::get('/tokens/{token}/modal', [TokenController::class, 'modal'])->name('tokens.modal');
    Route::get('/tokens/{token}/workers/modal', [TokenController::class, 'workersModal'])->name('tokens.workers.modal');
    Route::get('/tokens/{token}/pdf', [TokenController::class, 'pdf'])->name('tokens.pdf');
    Route::middleware('role:super-admin,administrator')->group(function () {
        Route::post('/tokens/{token}/receive', [TokenFeedbackController::class, 'receive'])->name('tokens.receive');
        Route::post('/tokens/{token}/feedback', [TokenFeedbackController::class, 'store'])->name('tokens.feedback.store');
        Route::patch('/tokens/{token}/feedback/{feedback}/resolve', [TokenFeedbackController::class, 'resolve'])->name('tokens.feedback.resolve');
        Route::put('/tokens/{token}/review', [TokenReviewController::class, 'update'])->name('tokens.review.update');
        Route::resource('tokens', TokenController::class)->only('create', 'store', 'edit', 'update');
        Route::post('/tokens/{token}/cancel', [TokenController::class, 'cancel'])->name('tokens.cancel');
        Route::post('/tokens/{token}/documents', [DocumentController::class, 'storeToken'])->name('tokens.documents.store');
        Route::put('/tokens/{token}/documents/{document}', [DocumentController::class, 'updateToken'])->name('tokens.documents.update');
    });
    Route::resource('tokens', TokenController::class)->only('show');
    Route::resource('workers', WorkerController::class)->only('index');
    Route::middleware('role:super-admin,administrator,data-entry')->group(function () {
        Route::resource('workers', WorkerController::class)->only('create', 'store', 'edit', 'update');
        Route::post('/workers/{worker}/documents', [DocumentController::class, 'store'])->name('documents.store');
    });
    Route::middleware('role:super-admin,administrator,data-entry')->post('/workers/{worker}/mark-registered', [WorkerController::class, 'markRegistered'])->name('workers.mark-registered');
    Route::middleware('role:super-admin,administrator')->delete('/workers/{worker}/documents/{document}', [DocumentController::class, 'destroy'])->name('documents.destroy');
    Route::resource('workers', WorkerController::class)->only('show');
    Route::get('/workers/{worker}/modal', [WorkerController::class, 'modal'])->name('workers.modal');
    Route::get('/workers/{worker}/letters/{type}', [WorkerController::class, 'letter'])->name('workers.letter');
    Route::get('/documents/{document}', [DocumentController::class, 'download'])->name('documents.download');
    Route::get('/documents/{document}/preview', [DocumentController::class, 'preview'])->name('documents.preview');
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/tokens/{format}', [ReportController::class, 'tokens'])->whereIn('format', ['pdf', 'excel'])->name('reports.tokens');
    Route::get('/reports/workers/{format}', [ReportController::class, 'workers'])->whereIn('format', ['pdf', 'excel'])->name('reports.workers');
    Route::get('/audit', [AuditController::class, 'index'])->name('audit.index')->middleware('role:super-admin,administrator,viewer');
    Route::middleware('role:super-admin')->group(function () {
        Route::patch('/users/{user}/status', [UserController::class, 'updateStatus'])->name('users.status.update');
        Route::resource('users', UserController::class)->except('show', 'destroy');
    });
});
