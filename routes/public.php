<?php

use App\Http\Controllers\AmiraChatController;
use App\Http\Controllers\Auth\GoogleLoginController;
use App\Http\Controllers\Auth\PublicAccessController;
use App\Http\Controllers\PortalChecklistController;
use App\Http\Controllers\PortalCheckPaymentController;
use App\Http\Controllers\PortalCheckResultController;
use App\Http\Controllers\PortalCompanyController;
use App\Http\Controllers\PortalDraftDocumentController;
use App\Http\Controllers\PortalDraftHandlerController;
use App\Http\Controllers\PortalDraftPartyController;
use App\Http\Controllers\PortalGuidanceController;
use App\Http\Controllers\PortalKmController;
use App\Http\Controllers\PortalLetterController;
use App\Http\Controllers\PublicPortalController;
use App\Http\Controllers\VerifyDocumentController;
use Illuminate\Support\Facades\Route;

Route::view('/tentang-indecs', 'public.about')->name('about');

// KEJ-001: public verification of iNDECS-issued documents. Fixed path so QR codes outlive a domain move.
Route::get('/sahkan', [VerifyDocumentController::class, 'index'])->middleware('throttle:60,1')->name('verify.index');
Route::post('/sahkan', [VerifyDocumentController::class, 'lookup'])->middleware('throttle:20,1')->name('verify.lookup');
Route::get('/sahkan/{code}', [VerifyDocumentController::class, 'show'])->where('code', '[A-Za-z0-9-]{1,40}')->middleware('throttle:30,1')->name('verify.show');
Route::post('/sahkan/{code}/semak', [VerifyDocumentController::class, 'hash'])->where('code', '[A-Za-z0-9-]{1,40}')->middleware('throttle:20,1')->name('verify.hash');

Route::prefix('portal')->name('portal.')->group(function (): void {
    Route::middleware('guest')->group(function (): void {
        Route::get('/login', [PublicAccessController::class, 'loginPage'])->name('login');
        Route::get('/register', fn () => app(PublicAccessController::class)->page('register'))->name('register');
        Route::get('/email', fn () => app(PublicAccessController::class)->page('email'))->name('email');
        Route::get('/forgot-password', fn () => app(PublicAccessController::class)->page('forgot'))->name('forgot');
        Route::post('/login', [PublicAccessController::class, 'login'])->middleware('throttle:10,1')->name('login.store');
        Route::post('/register', [PublicAccessController::class, 'register'])->middleware('throttle:5,1')->name('register.store');
        Route::get('/google', [GoogleLoginController::class, 'redirect'])->middleware('throttle:10,1')->name('google');
    });
    Route::get('/google/callback', [GoogleLoginController::class, 'callback'])->middleware('throttle:10,1')->name('google.callback');
    Route::post('/email/{purpose}', [PublicAccessController::class, 'requestLink'])->middleware('throttle:5,1')->name('email.send');
    Route::get('/link/{purpose}/{token}', [PublicAccessController::class, 'showLink'])->middleware('throttle:30,1')->name('link.show');
    Route::post('/link/{purpose}/{token}', [PublicAccessController::class, 'consumeLink'])->middleware('throttle:10,1')->name('link.consume');
    Route::middleware('public.access')->group(function (): void {
        Route::get('/amira/history', [PortalGuidanceController::class, 'index'])->middleware('throttle:60,1')->name('amira.history');
        Route::post('/amira/messages', [PortalGuidanceController::class, 'store'])->middleware('throttle:30,1')->name('amira.messages');
        Route::get('/', [PublicPortalController::class, 'home'])->name('home');
        Route::get('/account', [PublicAccessController::class, 'account'])->name('account');
        // PRC-001: companies (PSP / developer) and membership.
        Route::get('/syarikat', [PortalCompanyController::class, 'index'])->name('company');
        Route::post('/syarikat', [PortalCompanyController::class, 'register'])->middleware('throttle:20,1')->name('company.register');
        Route::post('/syarikat/sertai', [PortalCompanyController::class, 'join'])->middleware('throttle:20,1')->name('company.join');
        Route::post('/syarikat/keluar', [PortalCompanyController::class, 'leave'])->middleware('throttle:20,1')->name('company.leave');
        Route::post('/syarikat/ahli/{member}/lulus', [PortalCompanyController::class, 'approve'])->whereNumber('member')->middleware('throttle:20,1')->name('company.approve');
        Route::post('/syarikat/ahli/{member}/tolak', [PortalCompanyController::class, 'reject'])->whereNumber('member')->middleware('throttle:20,1')->name('company.reject');
        Route::post('/syarikat/ahli/{member}/buang', [PortalCompanyController::class, 'remove'])->whereNumber('member')->middleware('throttle:20,1')->name('company.remove');
        Route::post('/syarikat/ahli/{member}/peranan', [PortalCompanyController::class, 'role'])->whereNumber('member')->middleware('throttle:20,1')->name('company.role');
        Route::get('/library/{document}', [PublicPortalController::class, 'download'])->whereUlid('document')->middleware('throttle:30,1')->name('library.download');
        Route::get('/drafts', [PublicPortalController::class, 'index'])->name('drafts.index');
        Route::get('/drafts/create', [PublicPortalController::class, 'create'])->name('drafts.create');
        Route::post('/drafts', [PublicPortalController::class, 'store'])->middleware('throttle:20,1')->name('drafts.store');
        // PRC-001 Part 2: the other party on a draft (invite / withdraw by the registering side; accept / decline by the invited admin).
        Route::post('/drafts/{draft}/peranan', [PortalDraftPartyController::class, 'role'])->whereUlid('draft')->middleware('throttle:20,1')->name('drafts.role');
        Route::post('/drafts/{draft}/pihak', [PortalDraftPartyController::class, 'invite'])->whereUlid('draft')->middleware('throttle:20,1')->name('drafts.parties.invite');
        Route::delete('/drafts/{draft}/pihak', [PortalDraftPartyController::class, 'withdraw'])->whereUlid('draft')->middleware('throttle:20,1')->name('drafts.parties.withdraw');
        Route::post('/jemputan-pihak/{party}/terima', [PortalDraftPartyController::class, 'accept'])->whereNumber('party')->middleware('throttle:20,1')->name('parties.accept');
        Route::post('/jemputan-pihak/{party}/tolak', [PortalDraftPartyController::class, 'decline'])->whereNumber('party')->middleware('throttle:20,1')->name('parties.decline');
        // PRC-001: company draft handlers and moving a personal draft into the company.
        Route::post('/drafts/{draft}/pengendali', [PortalDraftHandlerController::class, 'store'])->whereUlid('draft')->middleware('throttle:30,1')->name('drafts.handlers.store');
        Route::delete('/drafts/{draft}/pengendali/{user}', [PortalDraftHandlerController::class, 'destroy'])->whereUlid('draft')->whereNumber('user')->middleware('throttle:30,1')->name('drafts.handlers.destroy');
        Route::post('/drafts/{draft}/pindah-syarikat', [PortalDraftHandlerController::class, 'move'])->whereUlid('draft')->middleware('throttle:10,1')->name('drafts.move');
        Route::get('/drafts/{draft}/edit', [PublicPortalController::class, 'edit'])->whereUlid('draft')->name('drafts.edit');
        // ADR-363: owner-only uploads and free pre-check on a draft.
        // Upload-first drafts: drop files, a folder or one ZIP; AIRS's free local check sorts them, the rest wait in the tray.
        Route::post('/drafts/drop', [PortalDraftDocumentController::class, 'drop'])->middleware('throttle:20,1')->name('drafts.drop');
        // Guided start (ADR-414): the required-document checklist, general or tailored to the PSP's answers.
        Route::get('/checklist/{type}', [PortalChecklistController::class, 'show'])->where('type', '[A-Z]{2,10}')->middleware('throttle:60,1')->name('checklist');
        Route::get('/intake/checklist/{type}', [PortalChecklistController::class, 'json'])->where('type', '[A-Z]{2,10}')->middleware('throttle:60,1')->name('intake.checklist');
        Route::post('/drafts/{draft}/type', [PortalDraftDocumentController::class, 'confirmType'])->whereUlid('draft')->middleware('throttle:20,1')->name('drafts.type.confirm');
        Route::post('/drafts/{draft}/documents', [PortalDraftDocumentController::class, 'add'])->whereUlid('draft')->middleware('throttle:20,1')->name('drafts.documents.add');
        Route::post('/drafts/{draft}/documents/{document}/assign', [PortalDraftDocumentController::class, 'assign'])->whereUlid(['draft', 'document'])->middleware('throttle:30,1')->name('drafts.documents.assign');
        Route::delete('/drafts/{draft}/documents/{document}', [PortalDraftDocumentController::class, 'remove'])->whereUlid(['draft', 'document'])->middleware('throttle:30,1')->name('drafts.documents.remove');
        Route::post('/drafts/{draft}/documents/{code}', [PortalDraftDocumentController::class, 'store'])->whereUlid('draft')->where('code', '[a-z][a-z0-9_]{0,35}')->middleware('throttle:20,1')->name('drafts.documents.store');
        Route::post('/drafts/{draft}/documents/{document}/kongsi', [PortalDraftDocumentController::class, 'sharing'])->whereUlid(['draft', 'document'])->middleware('throttle:30,1')->name('drafts.documents.sharing');
        Route::post('/drafts/{draft}/documents/{document}/confirm', [PortalDraftDocumentController::class, 'confirm'])->whereUlid(['draft', 'document'])->middleware('throttle:30,1')->name('drafts.documents.confirm');
        Route::get('/drafts/{draft}/documents/{document}', [PortalDraftDocumentController::class, 'download'])->whereUlid(['draft', 'document'])->name('drafts.documents.download');
        Route::get('/drafts/{draft}/checklist', [PortalDraftDocumentController::class, 'checklist'])->whereUlid('draft')->middleware('throttle:60,1')->name('drafts.checklist');
        // ADR-369: chat with AMIRA on the home page and on a draft. Answers are queued; the panel polls the thread.
        Route::post('/amira/consent', [AmiraChatController::class, 'consent'])->middleware('throttle:10,1')->name('amira.consent');
        Route::get('/amira/thread', [AmiraChatController::class, 'thread'])->middleware('throttle:60,1')->name('amira.thread');
        Route::post('/amira', [AmiraChatController::class, 'ask'])->middleware('throttle:10,1')->name('amira.ask');
        Route::get('/drafts/{draft}/amira/thread', [AmiraChatController::class, 'thread'])->whereUlid('draft')->middleware('throttle:60,1')->name('drafts.amira.thread');
        Route::post('/drafts/{draft}/amira', [AmiraChatController::class, 'ask'])->whereUlid('draft')->middleware('throttle:10,1')->name('drafts.amira.ask');
        // Paid AIRS check: fee payment (staging gateway only until the MBSP gateway is integrated).
        Route::post('/drafts/{draft}/payment', [PortalCheckPaymentController::class, 'start'])->whereUlid('draft')->middleware('throttle:10,1')->name('drafts.payment.start');
        Route::get('/payments/{payment}/staging', [PortalCheckPaymentController::class, 'staging'])->whereUlid('payment')->name('payments.staging');
        Route::post('/payments/{payment}/staging/confirm', [PortalCheckPaymentController::class, 'confirmStaging'])->whereUlid('payment')->middleware('throttle:10,1')->name('payments.staging.confirm');
        // Applicant-safe AIRS check results and the applicant's own evidence documents.
        // PRC-001 Part 2: the holding party releases an issued letter to the other party (final).
        Route::post('/drafts/{draft}/surat/{letter}/lepas', [PortalLetterController::class, 'release'])
            ->whereUlid(['draft', 'letter'])->middleware('throttle:10,1')->name('letters.release');
        // KEJ-001: issued decision letters and signed plans for the draft's owner.
        Route::get('/drafts/{draft}/surat/{letter}/{document?}', [PortalLetterController::class, 'download'])
            ->whereUlid(['draft', 'letter'])->where('document', '[0-9]+')->middleware('throttle:30,1')->name('letters.download');
        Route::get('/drafts/{draft}/check', [PortalCheckResultController::class, 'show'])->whereUlid('draft')->middleware('throttle:60,1')->name('drafts.check');
        Route::get('/drafts/{draft}/check/documents/{document}', [PortalCheckResultController::class, 'document'])->whereUlid(['draft', 'document'])->middleware('throttle:60,1')->name('drafts.check.document');
        Route::post('/drafts/{draft}/check/extend', [PortalCheckResultController::class, 'extend'])->whereUlid('draft')->middleware('throttle:10,1')->name('drafts.check.extend');
        Route::post('/drafts/{draft}/check/amend', [PortalCheckResultController::class, 'amend'])->whereUlid('draft')->middleware('throttle:10,1')->name('drafts.check.amend');
        Route::post('/drafts/{draft}/check/submit', [PortalCheckResultController::class, 'submit'])->whereUlid('draft')->middleware('throttle:10,1')->name('drafts.check.submit');
        Route::put('/drafts/{draft}', [PublicPortalController::class, 'update'])->whereUlid('draft')->middleware('throttle:20,1')->name('drafts.update');
        Route::delete('/drafts/{draft}', [PublicPortalController::class, 'destroy'])->whereUlid('draft')->middleware('throttle:20,1')->name('drafts.destroy');
        Route::post('/account', [PublicAccessController::class, 'claim'])->middleware('throttle:5,1')->name('claim');
        Route::get('/account/google', [GoogleLoginController::class, 'redirect'])->name('google.link');
        Route::post('/logout', [PublicAccessController::class, 'logout'])->name('logout');
        // Workshop PRC-003 Part 2: KMs linked to this developer and online extension requests.
        Route::get('/km', [PortalKmController::class, 'index'])->name('km.index');
        Route::get('/km/{application}', [PortalKmController::class, 'show'])->whereUlid('application')->name('km.show');
        Route::post('/km/{application}/perlanjutan', [PortalKmController::class, 'store'])->whereUlid('application')->middleware('throttle:10,1')->name('km.request');
        Route::post('/km/permohonan/{extensionRequest}/tarik-balik', [PortalKmController::class, 'withdraw'])->whereUlid('extensionRequest')->middleware('throttle:20,1')->name('km.withdraw');
        Route::get('/km/permohonan/{extensionRequest}/surat', [PortalKmController::class, 'letter'])->whereUlid('extensionRequest')->middleware('throttle:30,1')->name('km.letter');
    });
});
