<?php

use App\Http\Controllers\AiAssistantController;
use App\Http\Controllers\Api\Mobile\V1\ReturnEvidenceController;
use App\Http\Controllers\Auth\EmailOtpAuthenticationController;
use App\Http\Controllers\Auth\LoginBrandingAssetController;
use App\Http\Controllers\Auth\PasskeyController;
use App\Http\Controllers\Auth\WebSessionActivityController;
use App\Http\Controllers\IssueReportController;
use App\Http\Controllers\ProductImageController;
use App\Http\Controllers\PublicTaxInvoiceVerificationController;
use App\Http\Controllers\QcDocumentController;
use App\Http\Controllers\QcPassportController;
use App\Http\Controllers\QuotationPdfController;
use App\Http\Controllers\ReportsExportController;
use App\Http\Controllers\TaxInvoiceAdjustmentDocumentPdfController;
use App\Http\Controllers\TaxInvoiceAmendedSummaryPdfController;
use App\Http\Controllers\TaxInvoicePdfController;
use App\Http\Middleware\EnforceWebSecurityPolicy;
use App\Models\User;
use App\Services\Navigation\NavigationPreferenceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;

Route::get('/verify/qc', [QcPassportController::class, 'search'])->middleware('throttle:20,1,qc-search')->name('qc.search');
Route::get('/verify/qc/{token}', [QcPassportController::class, 'show'])->middleware('throttle:60,1,qc-passport')->where('token', '[a-f0-9]{64}')->name('qc.verify');
Route::get('/verify/qc/{token}/certificate', [QcPassportController::class, 'download'])->middleware('throttle:10,1,qc-public-pdf')->where('token', '[a-f0-9]{64}')->name('qc.certificate.public');
Route::get('/verify/qc/{token}/evidence/{id}', [QcPassportController::class, 'evidence'])->middleware('throttle:120,1,qc-image')->where('token', '[a-f0-9]{64}')->whereUuid('id')->name('qc.evidence.public');
Route::middleware(['auth', EnforceWebSecurityPolicy::class])->group(function (): void {
    Route::get('/admin/issues', [IssueReportController::class, 'index'])->name('issues.index');
    Route::post('/admin/issues/monitoring-settings', [IssueReportController::class, 'settings'])->middleware('throttle:10,1')->name('issues.settings');
    Route::post('/admin/issues/{issue}/verify-solution', [IssueReportController::class, 'verifySolution'])->whereNumber('issue')->middleware('throttle:10,1')->name('issues.verify-solution');
    Route::post('/admin/issues/{issue}/analyze', [IssueReportController::class, 'analyze'])->whereNumber('issue')->middleware('throttle:3,60')->name('issues.analyze');
    Route::get('/admin/issues/{issue}/technical-report', [IssueReportController::class, 'technicalReport'])->whereNumber('issue')->name('issues.technical-report');
    Route::get('/admin/issues/new', [IssueReportController::class, 'create'])->name('issues.create');
    Route::post('/admin/issues', [IssueReportController::class, 'store'])->middleware('throttle:10,1')->name('issues.store');
    Route::get('/admin/issues/{issue}', [IssueReportController::class, 'show'])->whereNumber('issue')->name('issues.show');
    Route::post('/admin/issues/{issue}/comments', [IssueReportController::class, 'comment'])->middleware('throttle:20,1')->whereNumber('issue')->name('issues.comment');
    Route::patch('/admin/issues/{issue}', [IssueReportController::class, 'update'])->whereNumber('issue')->name('issues.update');
    Route::post('/admin/issues/{issue}/confirmation', [IssueReportController::class, 'confirm'])->whereNumber('issue')->name('issues.confirm');
    Route::get('/admin/issues/attachments/{attachment}', [IssueReportController::class, 'attachment'])->whereNumber('attachment')->name('issues.attachment');
    Route::get('/admin/product-images/{product}', ProductImageController::class)->whereNumber('product')->name('product-images.show');
    Route::get('/admin/customer-return-evidence/{evidence}/preview', [ReturnEvidenceController::class, 'preview'])->name('customer-return-evidence.preview');
    Route::get('/admin/customer-return-evidence/{evidence}/original', [ReturnEvidenceController::class, 'original'])->name('customer-return-evidence.original');
    Route::get('/admin/customer-return-evidence/{evidence}/labeled', [ReturnEvidenceController::class, 'labeled'])->name('customer-return-evidence.labeled');
    Route::get('/admin/qc-documents/labels', [QcDocumentController::class, 'labels'])->name('qc.labels');
    Route::get('/admin/qc-documents/{inspection}/certificate', [QcDocumentController::class, 'certificate'])->name('qc.certificate');
    Route::get('/admin/qc-evidence/{evidence}', [QcDocumentController::class, 'evidence'])->name('qc.evidence.internal');
});

Route::get('/admin/reports/download/{report}/{format}', ReportsExportController::class)
    ->where('format', 'xlsx|csv|pdf')
    ->middleware(['auth', EnforceWebSecurityPolicy::class])
    ->name('reports.export');

Route::get('/', function () {
    return redirect()->to(filament()->getPanel('admin')->getUrl());
});

Route::middleware(['auth', 'throttle:ai-assistant'])->prefix('admin/ai-assistant')->name('ai-assistant.')->group(function (): void {
    Route::get('/', [AiAssistantController::class, 'index'])->name('index');
    Route::post('/conversations', [AiAssistantController::class, 'create'])->name('create');
    Route::get('/conversations/{conversation}', [AiAssistantController::class, 'show'])->whereNumber('conversation')->name('show');
    Route::patch('/conversations/{conversation}', [AiAssistantController::class, 'rename'])->whereNumber('conversation')->name('rename');
    Route::delete('/conversations/{conversation}', [AiAssistantController::class, 'destroy'])->whereNumber('conversation')->name('destroy');
    Route::post('/conversations/{conversation}/messages', [AiAssistantController::class, 'send'])->whereNumber('conversation')->name('send');
});

Route::get('/admin/login/branding/logo', LoginBrandingAssetController::class)
    ->middleware('panel:admin')
    ->name('auth.branding.logo');

Route::middleware(['auth', EnforceWebSecurityPolicy::class])->group(function (): void {
    Route::get('/admin/session/activity', [WebSessionActivityController::class, 'show'])
        ->name('auth.session.activity.show');
    Route::post('/admin/session/activity', [WebSessionActivityController::class, 'store'])
        ->name('auth.session.activity.store');
});

Route::middleware(['guest', 'panel:admin'])->group(function (): void {
    Route::get('/admin/login/passkey', [PasskeyController::class, 'login'])->name('auth.passkeys.login');
    Route::post('/admin/login/passkey/start', [PasskeyController::class, 'start'])->middleware('throttle:10,1')->block()->name('auth.passkeys.start');
    Route::post('/admin/login/passkey/finish', [PasskeyController::class, 'finish'])->middleware('throttle:10,1')->block()->name('auth.passkeys.finish');
    Route::get('/admin/login/email-otp', [EmailOtpAuthenticationController::class, 'requestLogin'])->name('auth.otp.request');
    Route::post('/admin/login/email-otp', [EmailOtpAuthenticationController::class, 'sendLogin'])->name('auth.otp.send');
    Route::get('/admin/login/email-otp/verify', [EmailOtpAuthenticationController::class, 'verifyLoginForm'])->name('auth.otp.verify');
    Route::post('/admin/login/email-otp/verify', [EmailOtpAuthenticationController::class, 'verifyLogin'])->name('auth.otp.verify.submit');
    Route::post('/admin/login/email-otp/resend', [EmailOtpAuthenticationController::class, 'resendLogin'])->name('auth.otp.resend');
    Route::get('/admin/forgot-password', [EmailOtpAuthenticationController::class, 'forgotPassword'])->name('auth.password.request');
    Route::post('/admin/forgot-password', [EmailOtpAuthenticationController::class, 'sendPasswordReset'])->name('auth.password.send');
    Route::get('/admin/forgot-password/verify', [EmailOtpAuthenticationController::class, 'verifyPasswordResetForm'])->name('auth.password.verify');
    Route::post('/admin/forgot-password/verify', [EmailOtpAuthenticationController::class, 'verifyPasswordReset'])->name('auth.password.verify.submit');
    Route::post('/admin/forgot-password/resend', [EmailOtpAuthenticationController::class, 'resendPasswordReset'])->name('auth.password.resend');
    Route::get('/admin/reset-password', [EmailOtpAuthenticationController::class, 'resetPasswordForm'])->name('auth.password.reset');
    Route::post('/admin/reset-password', [EmailOtpAuthenticationController::class, 'resetPassword'])->name('auth.password.update');
});

Route::middleware(['auth', EnforceWebSecurityPolicy::class, 'panel:admin', 'throttle:10,1'])->prefix('admin/security/passkeys')->name('auth.passkeys.')->controller(PasskeyController::class)->group(function (): void {
    Route::get('/', 'manage')->name('manage');
    Route::post('/authorize', 'authorizeChange')->block()->name('authorize');
    Route::post('/enroll', 'enroll')->block()->name('enroll');
    Route::post('/save', 'save')->block()->name('save');
    Route::post('/remove', 'remove')->block()->name('remove');
});

// Legacy Dashboard bookmarks resolve to the single New ERP Dashboard.
Route::get('/admin/dashboard', fn () => redirect()->route('filament.admin.pages.dashboard'))
    ->middleware(['auth', EnforceWebSecurityPolicy::class]);

Route::middleware(['auth', EnforceWebSecurityPolicy::class])->group(function (): void {
    Route::get('/portal/management', fn () => redirect()->to(filament()->getPanel('management')->getUrl()))
        ->middleware('portal:management')->name('portal.management');
    Route::get('/portal/employee', fn () => redirect()->to(filament()->getPanel('employee')->getUrl()))
        ->middleware('portal:employee')->name('portal.employee');
});

// Retained for stale, CSRF-protected interface forms. Neither mode changes access or presentation.
Route::post('/admin/interface-mode', function (Request $request) {
    $user = $request->user();
    abort_unless($user instanceof User
        && app(NavigationPreferenceService::class)->eligibleForWorkspaceMode($user), 403);

    $validated = $request->validate([
        'mode' => ['required', Rule::in(['classic', 'new'])],
    ]);
    app(NavigationPreferenceService::class)
        ->setWorkspaceMode($user, $validated['mode'] === 'new');

    // Full-page reload is required to rebuild the Filament navigation and theme.
    return redirect()->to(filament()->getPanel('admin')->getUrl());
})->middleware(['auth', EnforceWebSecurityPolicy::class])->name('erp.interface-mode');

Route::get('/invoice/verify/{token}', PublicTaxInvoiceVerificationController::class)
    ->name('invoice.verify');

Route::get('/admin/tax-invoices/{invoice}/pdf', TaxInvoicePdfController::class)
    ->middleware(['auth', EnforceWebSecurityPolicy::class])->name('tax-invoices.pdf');

Route::get('/admin/tax-adjustment-documents/{document}/pdf', TaxInvoiceAdjustmentDocumentPdfController::class)
    ->middleware(['auth', EnforceWebSecurityPolicy::class])->name('tax-invoices.adjustment-document.pdf');

Route::get('/admin/tax-invoices/amended-summary/{proposal}/pdf', TaxInvoiceAmendedSummaryPdfController::class)
    ->middleware(['auth', EnforceWebSecurityPolicy::class])->name('tax-invoices.amended-summary.pdf');

Route::get('/admin/quotations/{quotation}/pdf', QuotationPdfController::class)
    ->middleware(['auth', EnforceWebSecurityPolicy::class])->name('quotations.pdf');
