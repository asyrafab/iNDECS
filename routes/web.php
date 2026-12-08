<?php

use App\Http\Controllers\Admin\CompanyRegisterController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmPasswordController;
use App\Http\Controllers\BangunanApplicationController;
use App\Http\Controllers\BangunanDocumentCatalogueController;
use App\Http\Controllers\BangunanDocumentController;
use App\Http\Controllers\BangunanKmController;
use App\Http\Controllers\BangunanLegacyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EngineeringRegistrationController;
use App\Http\Controllers\Gis\BoundaryController;
use App\Http\Controllers\Gis\TileController;
use App\Http\Controllers\Kejuruteraan\LjupDecisionController;
use App\Http\Controllers\Kejuruteraan\LjupLetterController;
use App\Http\Controllers\KejuruteraanApplicationController;
use App\Http\Controllers\LandskapApplicationController;
use App\Http\Controllers\LandskapDocumentCatalogueController;
use App\Http\Controllers\LandskapDocumentController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\Osc\AgendaItemController;
use App\Http\Controllers\Osc\AgendaPaperController;
use App\Http\Controllers\Osc\GisRefreshController;
use App\Http\Controllers\Osc\LayoutImageController;
use App\Http\Controllers\Osc\MeetingController;
use App\Http\Controllers\Osc\MeetingMapController;
use App\Http\Controllers\Osc\NadiAgendaController;
use App\Http\Controllers\Osc\NadiDecisionController;
use App\Http\Controllers\Osc\NadiEntryController;
use App\Http\Controllers\Osc\NadiHallController;
use App\Http\Controllers\Osc\NadiMinutesController;
use App\Http\Controllers\Osc\OscApplicationController;
use App\Http\Controllers\Perancang\BorangJController;
use App\Http\Controllers\Perancang\ExternalPlanningRecordController;
use App\Http\Controllers\Perancang\KmPortalController;
use App\Http\Controllers\Perancang\KmValidityController;
use App\Http\Controllers\Perancang\PerancangOverviewController;
use App\Http\Controllers\Perancang\PerancangSettingsController;
use App\Http\Controllers\Perancang\PkmAmendmentController;
use App\Http\Controllers\Perancang\PkmConditionController;
use App\Http\Controllers\Perancang\PkmFeeController;
use App\Http\Controllers\PkmApplicationController;
use App\Http\Controllers\ReferralController;
use App\Services\ApplicationLauncher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

require __DIR__.'/public.php';
require __DIR__.'/identity-sandbox.php';
require __DIR__.'/tasks.php';

Route::middleware('auth')->group(function (): void {});

// PRC-001: MBSP's register of portal companies (system administrators; checked in the controller and service).
Route::middleware('auth')->prefix('pentadbir/syarikat')->name('admin.companies.')->group(function (): void {
    Route::get('/', [CompanyRegisterController::class, 'index'])->name('index');
    Route::get('/{company}', [CompanyRegisterController::class, 'show'])->whereUlid('company')->name('show');
    Route::post('/{company}/gantung', [CompanyRegisterController::class, 'suspend'])->whereUlid('company')->middleware('throttle:20,1')->name('suspend');
    Route::post('/{company}/aktifkan', [CompanyRegisterController::class, 'reactivate'])->whereUlid('company')->middleware('throttle:20,1')->name('reactivate');
    Route::post('/{company}/pentadbir', [CompanyRegisterController::class, 'transfer'])->whereUlid('company')->middleware('throttle:20,1')->name('transfer');
});

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
});

// KEJ-001: re-authentication before official letter actions (middleware password.confirm:password.confirm,900).
Route::middleware('auth')->group(function (): void {
    Route::get('/sahkan-kata-laluan', [ConfirmPasswordController::class, 'show'])->name('password.confirm');
    Route::post('/sahkan-kata-laluan', [ConfirmPasswordController::class, 'store'])->middleware('throttle:10,1')->name('password.confirm.store');
});

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

Route::get('/', function (Request $request, ApplicationLauncher $launcher) {
    $user = $request->user();
    abort_if($user && ! $user->isPublicAccount() && ! $user->canAccessStaffWorkspace(), 403);

    return response()->view('welcome', ['launcherApplications' => $user ? $launcher->forUser($user) : []])
        ->header('Cache-Control', 'no-store');
})->name('home');

Route::get('/dashboard', function (Request $request) {
    if (! $request->user()) {
        return view('welcome');
    }

    if ($request->user()->isPublicAccount()) {
        return to_route('portal.home');
    }
    if ($request->user()->canAccessBangunan()) {
        return to_route('bangunan.dashboard');
    }
    if ($request->user()->canAccessLandskap() && ! $request->user()->canAccessPkm()) {
        return to_route('landskap.dashboard');
    }
    if ($request->user()->canAccessKejuruteraan() && ! $request->user()->canAccessPkm()) {
        return to_route('kejuruteraan.dashboard');
    }
    if ($request->user()->canAccessBangunanLegacy() && ! $request->user()->canAccessPkm()) {
        return to_route('bangunan.legacy.index');
    }
    if (! $request->user()->canAccessPkm() && $request->user()->canAccessOsc()) {
        return to_route('osc.meetings.index');
    }
    abort_unless($request->user()->canAccessPkm(), 403);

    return app(DashboardController::class)($request);
})->name('dashboard');

Route::middleware(['auth', 'perancang.access'])->group(function (): void {

    Route::prefix('perancang')->name('perancang.')->group(function (): void {
        Route::get('/dashboard', DashboardController::class)->defaults('department', 'perancang')->name('dashboard');
        Route::get('/', [PkmApplicationController::class, 'index'])->name('index');
        Route::get('/export', [PkmApplicationController::class, 'index'])->middleware('throttle:10,1')->name('export');
        Route::get('/create', [PkmApplicationController::class, 'create'])
            ->middleware('perancang.permission:perancang.pkm.register')
            ->name('create');
        Route::post('/', [PkmApplicationController::class, 'store'])
            ->middleware('perancang.permission:perancang.pkm.register')
            ->name('store');
        // Workshop PRC-005: OSC meetings and PKMs in process; registered before /{application}.
        Route::get('/mesyuarat-osc', [PerancangOverviewController::class, 'meetings'])->name('meetings.index');
        Route::get('/mesyuarat-osc/{key}', [PerancangOverviewController::class, 'meeting'])
            ->where('key', '(h-[0-9a-f]{32}|m-[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26})')->name('meetings.show');
        Route::get('/dalam-proses', [PerancangOverviewController::class, 'inProcess'])->name('in-process');
        // Workshop PRC-003: KM validity and extensions.
        Route::get('/tempoh-km', [KmValidityController::class, 'index'])->name('km.index');
        Route::post('/{application}/tempoh-km/dikeluarkan', [KmValidityController::class, 'issue'])->whereUlid('application')->name('km.issue');
        Route::post('/{application}/tempoh-km/perlanjutan', [KmValidityController::class, 'extend'])->whereUlid('application')->name('km.extend');
        Route::delete('/{application}/tempoh-km/perlanjutan/{extension}', [KmValidityController::class, 'destroyExtension'])
            ->whereUlid('application')->whereNumber('extension')->name('km.extension.destroy');
        // Workshop PRC-008 (retired): the old form now starts a Borang J follow-up.
        Route::post('/{application}/lulus-pindaan', [PkmAmendmentController::class, 'store'])->whereUlid('application')->name('amendment.store');
        // Borang J: condition follow-up on the PKM page.
        Route::prefix('/{application}/borang-j')->whereUlid('application')->name('borang-j.')->group(function (): void {
            Route::post('/', [BorangJController::class, 'start'])->name('start');
            Route::post('/syarat', [BorangJController::class, 'items'])->name('items');
            Route::post('/syarat/{item}', [BorangJController::class, 'mark'])->whereNumber('item')->name('mark');
            Route::post('/penilaian', [BorangJController::class, 'assess'])->name('assess');
            Route::post('/keputusan', [BorangJController::class, 'decide'])->name('decide');
            Route::post('/tarik-balik-pemaju', [BorangJController::class, 'withdraw'])->name('withdraw');
        });
        // Workshop PRC-003 Part 2: developer portal access and online extension requests.
        Route::post('/{application}/akses-portal', [KmPortalController::class, 'grant'])->whereUlid('application')->name('km.portal.grant');
        Route::delete('/{application}/akses-portal/{access}', [KmPortalController::class, 'revoke'])->whereUlid('application')->whereNumber('access')->name('km.portal.revoke');
        Route::post('/permohonan-perlanjutan/{extensionRequest}/lulus', [KmPortalController::class, 'approve'])->whereUlid('extensionRequest')->name('km.requests.approve');
        Route::post('/permohonan-perlanjutan/{extensionRequest}/tolak', [KmPortalController::class, 'reject'])->whereUlid('extensionRequest')->name('km.requests.reject');
        Route::get('/permohonan-perlanjutan/{extensionRequest}/surat', [KmPortalController::class, 'letter'])->whereUlid('extensionRequest')->name('km.requests.letter');
        // ADR-433 (workshop PRC-007): district PIC rotation and timer settings.
        Route::prefix('tetapan')->name('settings.')->middleware('perancang.permission:perancang.settings.manage')->group(function (): void {
            Route::get('/', [PerancangSettingsController::class, 'index'])->name('index');
            Route::put('/giliran/{key}', [PerancangSettingsController::class, 'updateRotation'])->whereIn('key', ['utara', 'tengah', 'selatan'])->name('rotation');
            Route::post('/giliran/{key}/semak', [PerancangSettingsController::class, 'lookupStaff'])->whereIn('key', ['utara', 'tengah', 'selatan'])
                ->middleware('throttle:30,1')->name('rotation.lookup');
            Route::post('/giliran/{key}/tambah', [PerancangSettingsController::class, 'addStaff'])->whereIn('key', ['utara', 'tengah', 'selatan'])
                ->middleware('throttle:30,1')->name('rotation.add');
            Route::put('/pemasa', [PerancangSettingsController::class, 'updateTimers'])->name('timers');
        });
        // Workshop PRC-006: records outside MBSP; registered before /{application} so the path is not taken as an id.
        Route::prefix('rekod-luar')->name('external.')->group(function (): void {
            Route::get('/', [ExternalPlanningRecordController::class, 'index'])->name('index');
            Route::get('/daftar', [ExternalPlanningRecordController::class, 'create'])
                ->middleware('perancang.permission:perancang.pkm.register')->name('create');
            Route::post('/', [ExternalPlanningRecordController::class, 'store'])
                ->middleware(['perancang.permission:perancang.pkm.register', 'throttle:30,1'])->name('store');
            Route::get('/{record}', [ExternalPlanningRecordController::class, 'show'])->whereUlid('record')->name('show');
            Route::get('/{record}/surat', [ExternalPlanningRecordController::class, 'letter'])->whereUlid('record')->name('letter');
        });
        Route::get('/{application}', [PkmApplicationController::class, 'show'])->name('show');
        Route::post('/{application}/start-review', [PkmApplicationController::class, 'startReview'])
            ->middleware('perancang.permission:perancang.pkm.review')
            ->name('start-review');
        Route::post('/{application}/documents/{documentType}', [PkmApplicationController::class, 'storeDocument'])
            ->middleware('perancang.permission:perancang.pkm.register')
            ->name('documents.store');
        Route::get('/{application}/documents/{document}', [PkmApplicationController::class, 'downloadDocument'])->name('documents.download');
        Route::post('/{application}/completeness/{item}', [PkmApplicationController::class, 'updateCompletenessItem'])
            ->middleware('perancang.permission:perancang.pkm.review')
            ->name('completeness.items.update');
        Route::post('/{application}/completeness-complete', [PkmApplicationController::class, 'completeReview'])
            ->middleware('perancang.permission:perancang.pkm.review')
            ->name('completeness.complete');
        Route::post('/{application}/completeness-return', [PkmApplicationController::class, 'returnForAmendment'])
            ->middleware('perancang.permission:perancang.pkm.review')
            ->name('completeness.return');
        Route::post('/{application}/resubmit', [PkmApplicationController::class, 'resubmit'])
            ->middleware('perancang.permission:perancang.pkm.register')
            ->name('resubmit');
        // Workshop PRC-002: complete the optional registration details later.
        Route::get('/{application}/butiran', [PkmApplicationController::class, 'editDetails'])
            ->middleware('perancang.permission:perancang.pkm.register')
            ->name('details.edit');
        Route::put('/{application}/butiran', [PkmApplicationController::class, 'updateDetails'])
            ->middleware('perancang.permission:perancang.pkm.register')
            ->name('details.update');
        // Bengkel URS JPBD: PKM fee schedule (JPN Bil. 1/2025) and Tunai Syarat condition bank.
        Route::post('/{application}/fi-pelan', [PkmFeeController::class, 'update'])
            ->whereUlid('application')
            ->name('fee.update');
        Route::post('/{application}/syarat/bank', [PkmConditionController::class, 'storeCatalogue'])
            ->whereUlid('application')
            ->middleware('perancang.permission:perancang.pkm.review')
            ->name('conditions.catalogue');
        Route::post('/{application}/syarat', [PkmConditionController::class, 'storeCustom'])
            ->whereUlid('application')
            ->middleware('perancang.permission:perancang.pkm.review')
            ->name('conditions.store');
        Route::delete('/{application}/syarat/{condition}', [PkmConditionController::class, 'destroy'])
            ->whereUlid('application')
            ->whereUlid('condition')
            ->middleware('perancang.permission:perancang.pkm.review')
            ->name('conditions.destroy');
    });
});

// ADR-362: department reference library. Every staff role reads; a Penolong Pengarah changes own department.
Route::middleware('auth')->prefix('library')->name('library.')->group(function (): void {
    Route::get('/', [LibraryController::class, 'index'])->name('index');
    Route::get('/create', [LibraryController::class, 'create'])->name('create');
    Route::post('/', [LibraryController::class, 'store'])->middleware('throttle:20,1')->name('store');
    Route::get('/{document}', [LibraryController::class, 'show'])->whereUlid('document')->name('show');
    Route::post('/{document}/versions', [LibraryController::class, 'storeVersion'])->whereUlid('document')->middleware('throttle:20,1')->name('versions.store');
    Route::post('/{document}/retire', [LibraryController::class, 'retire'])->whereUlid('document')->name('retire');
    Route::get('/{document}/versions/{version}', [LibraryController::class, 'download'])->whereUlid('document')->whereNumber('version')->name('download');
});

Route::middleware(['auth', 'bangunan.access'])->prefix('bangunan')->name('bangunan.')->group(function (): void {
    Route::get('/dashboard', DashboardController::class)->defaults('department', 'bangunan')->name('dashboard');
    Route::get('/', [BangunanApplicationController::class, 'index'])->name('index');
    Route::get('/export', [BangunanApplicationController::class, 'index'])->middleware('throttle:10,1')->name('export');
    Route::get('/create', [BangunanApplicationController::class, 'create'])->name('create');
    Route::post('/', [BangunanApplicationController::class, 'store'])->name('store');
    Route::get('/applications/{application}', [BangunanApplicationController::class, 'show'])->name('show');
    Route::post('/applications/{application}/transition', [BangunanApplicationController::class, 'transition'])->name('transition');
    // Workshop PRC-003: PKM link and Borang B.
    Route::post('/applications/{application}/pkm', [BangunanKmController::class, 'link'])->name('pkm-link');
    Route::post('/applications/{application}/borang-b', [BangunanKmController::class, 'borangB'])->name('borang-b');
    Route::get('/document-catalogue/{type}', [BangunanDocumentCatalogueController::class, 'edit'])->name('document-catalogue.edit');
    Route::post('/document-catalogue/{type}', [BangunanDocumentCatalogueController::class, 'publish'])->name('document-catalogue.publish');
    Route::get('/applications/{application}/documents', [BangunanDocumentController::class, 'index'])->name('documents.index');
    Route::post('/applications/{application}/documents/initialise', [BangunanDocumentController::class, 'initialise'])->name('documents.initialise');
    Route::post('/applications/{application}/documents/items/{item}', [BangunanDocumentController::class, 'store'])->name('documents.store');
    Route::post('/applications/{application}/documents/items/{item}/verify', [BangunanDocumentController::class, 'verify'])->name('documents.verify');
    Route::get('/applications/{application}/documents/files/{document}', [BangunanDocumentController::class, 'download'])->name('documents.download');
});

Route::middleware(['auth', 'bangunan.legacy'])->prefix('bangunan')->name('bangunan.')->group(function (): void {
    Route::get('/legacy', [BangunanLegacyController::class, 'index'])->name('legacy.index');
    Route::get('/legacy/{legacyPermohonan}', [BangunanLegacyController::class, 'show'])->name('legacy.show');
});

// Jabatan Kejuruteraan: LJUP applications and their AIRS checks (ADR-383).
Route::middleware(['auth', 'kejuruteraan.access'])->prefix('kejuruteraan')->name('kejuruteraan.')->group(function (): void {
    Route::get('/create', [EngineeringRegistrationController::class, 'create'])->name('create');
    Route::post('/', [EngineeringRegistrationController::class, 'store'])->name('store');
    Route::get('/dashboard', DashboardController::class)->defaults('department', 'kejuruteraan')->name('dashboard');
    Route::get('/', [KejuruteraanApplicationController::class, 'index'])->name('index');
    Route::get('/export', [KejuruteraanApplicationController::class, 'index'])->middleware('throttle:10,1')->name('export');
    Route::get('/applications/{application}', [KejuruteraanApplicationController::class, 'show'])->whereUlid('application')->name('show');
    Route::post('/applications/{application}/recommendations', [KejuruteraanApplicationController::class, 'storeRecommendation'])
        ->whereUlid('application')->middleware('throttle:30,1')->name('recommendations.store');
    // KEJ-001: approver decisions (separation of duties) and owner/lot corrections.
    Route::post('/applications/{application}/decisions', [LjupDecisionController::class, 'confirm'])
        ->whereUlid('application')->middleware('throttle:20,1')->name('decisions.confirm');
    Route::post('/applications/{application}/decisions/return', [LjupDecisionController::class, 'return'])
        ->whereUlid('application')->middleware('throttle:20,1')->name('decisions.return');
    Route::post('/applications/{application}/particulars', [LjupDecisionController::class, 'particulars'])
        ->whereUlid('application')->middleware('throttle:20,1')->name('particulars.update');
    // KEJ-001: official letters. Issue and revoke need a password confirmed in the last 15 minutes.
    Route::get('/applications/{application}/decisions/{decision}/preview', [LjupLetterController::class, 'preview'])
        ->whereUlid(['application', 'decision'])->middleware('throttle:30,1')->name('letters.preview');
    Route::post('/applications/{application}/decisions/{decision}/letter', [LjupLetterController::class, 'issue'])
        ->whereUlid(['application', 'decision'])->middleware(['password.confirm:password.confirm,900', 'throttle:10,1'])->name('letters.issue');
    Route::post('/applications/{application}/letters/{letter}/retry', [LjupLetterController::class, 'retry'])
        ->whereUlid(['application', 'letter'])->middleware('throttle:10,1')->name('letters.retry');
    Route::post('/applications/{application}/letters/{letter}/revoke', [LjupLetterController::class, 'revoke'])
        ->whereUlid(['application', 'letter'])->middleware(['password.confirm:password.confirm,900', 'throttle:10,1'])->name('letters.revoke');
    Route::get('/applications/{application}/letters/{letter}/download', [LjupLetterController::class, 'download'])
        ->whereUlid(['application', 'letter'])->middleware('throttle:30,1')->name('letters.download');
    Route::get('/applications/{application}/recommendations/{recommendation}/preview', [KejuruteraanApplicationController::class, 'previewRecommendation'])
        ->whereUlid(['application', 'recommendation'])->name('recommendations.preview');
    Route::get('/applications/{application}/documents/{document}', [KejuruteraanApplicationController::class, 'document'])->whereUlid(['application', 'document'])->name('documents.show');
    Route::post('/applications/{application}/findings/{finding}/feedback', [KejuruteraanApplicationController::class, 'storeFeedback'])
        ->whereUlid(['application', 'finding'])->middleware('throttle:30,1')->name('findings.feedback');
    Route::post('/applications/{application}/fields', [KejuruteraanApplicationController::class, 'storeFieldReview'])
        ->whereUlid('application')->middleware('throttle:30,1')->name('fields.review');
});

Route::middleware(['auth', 'landskap.access'])->prefix('landskap')->name('landskap.')->group(function (): void {
    Route::get('/dashboard', DashboardController::class)->defaults('department', 'landskap')->name('dashboard');
    Route::get('/', [LandskapApplicationController::class, 'index'])->name('index');
    Route::get('/export', [LandskapApplicationController::class, 'index'])->middleware('throttle:10,1')->name('export');
    Route::get('/create', [LandskapApplicationController::class, 'create'])->name('create');
    Route::post('/', [LandskapApplicationController::class, 'store'])->name('store');
    Route::get('/applications/{application}', [LandskapApplicationController::class, 'show'])->name('show');
    Route::post('/applications/{application}/transition', [LandskapApplicationController::class, 'transition'])->name('transition');
    Route::get('/document-catalogue/{type}', [LandskapDocumentCatalogueController::class, 'edit'])->name('document-catalogue.edit');
    Route::post('/document-catalogue/{type}', [LandskapDocumentCatalogueController::class, 'publish'])->name('document-catalogue.publish');
    Route::get('/applications/{application}/documents', [LandskapDocumentController::class, 'index'])->name('documents.index');
    Route::post('/applications/{application}/documents/initialise', [LandskapDocumentController::class, 'initialise'])->name('documents.initialise');
    Route::post('/applications/{application}/documents/items/{item}', [LandskapDocumentController::class, 'store'])->name('documents.store');
    Route::post('/applications/{application}/documents/items/{item}/verify', [LandskapDocumentController::class, 'verify'])->name('documents.verify');
    Route::get('/applications/{application}/documents/files/{document}', [LandskapDocumentController::class, 'download'])->name('documents.download');
});

// Workshop Wave 3 (LSK-001 / LSK-002): department referrals. Permission and district checks live in the service.
Route::middleware('auth')->prefix('rujukan')->name('referrals.')->group(function (): void {
    Route::get('/', [ReferralController::class, 'index'])->name('index');
    Route::post('/permohonan/{application}', [ReferralController::class, 'store'])->whereUlid('application')
        ->middleware('throttle:30,1')->name('store');
    Route::post('/permohonan/{application}/abaikan', [ReferralController::class, 'dismiss'])->whereUlid('application')->name('dismiss');
    Route::get('/{referral}', [ReferralController::class, 'show'])->whereUlid('referral')->name('show');
    Route::post('/{referral}/ambil', [ReferralController::class, 'take'])->whereUlid('referral')->name('take');
    Route::post('/{referral}/jawab', [ReferralController::class, 'reply'])->whereUlid('referral')->middleware('throttle:30,1')->name('reply');
    Route::post('/{referral}/tarik-balik', [ReferralController::class, 'withdraw'])->whereUlid('referral')->name('withdraw');
});

// ADR-433 (workshop OSC-001 / PRC-007): OSC register of every development application and PKM activation.
// Permission checks live in the controller so the register does not depend on meeting access.
Route::middleware('auth')->prefix('osc/permohonan')->name('osc.applications.')->group(function (): void {
    Route::get('/', [OscApplicationController::class, 'index'])->name('index');
    Route::get('/export', [OscApplicationController::class, 'index'])->middleware('throttle:10,1')->name('export');
    Route::get('/{application}', [OscApplicationController::class, 'show'])->whereUlid('application')->name('show');
    Route::post('/{application}/aktifkan', [OscApplicationController::class, 'activate'])->whereUlid('application')
        ->middleware('throttle:30,1')->name('activate');
    Route::get('/{application}/docket', [OscApplicationController::class, 'docket'])->whereUlid('application')->name('docket');
});

Route::middleware(['auth', 'osc.access'])->prefix('osc')->name('osc.')->group(function (): void {
    Route::get('/', [MeetingController::class, 'index'])->name('meetings.index');
    Route::get('/meetings/create', [MeetingController::class, 'create'])->name('meetings.create');
    Route::post('/meetings', [MeetingController::class, 'store'])->name('meetings.store');
    Route::get('/meetings/{meeting}', [MeetingController::class, 'show'])->name('meetings.show');
    Route::get('/meetings/{meeting}/map', [MeetingMapController::class, 'show'])->name('meetings.map');
    Route::get('/meetings/{meeting}/map-data', [MeetingMapController::class, 'data'])->name('meetings.map-data');
    Route::post('/meetings/{meeting}/reorder', [MeetingController::class, 'reorder'])->name('meetings.reorder');
    Route::post('/meetings/{meeting}/publish', [MeetingController::class, 'publish'])->name('meetings.publish');
    Route::get('/meetings/{meeting}/items/create', [AgendaItemController::class, 'create'])->name('items.create');
    Route::post('/meetings/{meeting}/items', [AgendaItemController::class, 'store'])->name('items.store');
    Route::post('/items/{item}/endorse', [AgendaItemController::class, 'endorse'])->name('items.endorse');
    Route::post('/items/{item}/accept', [AgendaItemController::class, 'accept'])->name('items.accept');
    Route::post('/items/{item}/return', [AgendaItemController::class, 'return'])->name('items.return');
    Route::post('/items/{item}/papers', [AgendaPaperController::class, 'store'])->name('papers.store');
    Route::get('/papers/{paper}', [AgendaPaperController::class, 'show'])->name('papers.show');
    Route::get('/items/{item}/layout', [LayoutImageController::class, 'edit'])->name('layout.edit');
    Route::post('/items/{item}/layout', [LayoutImageController::class, 'store'])->name('layout.store');
    Route::post('/gis/refresh', [GisRefreshController::class, 'store'])->name('gis.refresh');
    Route::get('/layouts/{layoutImage}', [LayoutImageController::class, 'show'])->name('layout.show');
});

Route::middleware(['auth', 'osc.access'])->prefix('api/v1/nadi/meetings/{meeting}/agendas')->name('nadi.agendas.')
    ->where(['meeting' => '[0-7][0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{25}', 'version' => '[1-9][0-9]{0,8}', 'item' => '[0-7][0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{25}'])
    ->group(function (): void {
        Route::middleware('throttle:120,1')->group(function (): void {
            Route::get('/', [NadiAgendaController::class, 'index'])->name('index');
            Route::get('/{version}', [NadiAgendaController::class, 'show'])->name('show');
            Route::get('/{version}/items/{item}/paper', [NadiAgendaController::class, 'paper'])->name('paper');
            Route::get('/{version}/items/{item}/paper/pages/{page}', [NadiAgendaController::class, 'page'])
                ->where('page', '[1-9][0-9]{0,4}')->name('paper.page');
            Route::get('/{version}/items/{item}/plan', [NadiAgendaController::class, 'plan'])->name('plan');
            Route::get('/{version}/items/{item}/map', [NadiAgendaController::class, 'map'])->name('map');
        });
        Route::get('/{version}/items/{item}/tiles/{layer}/{z}/{x}/{y}.pbf', [NadiAgendaController::class, 'tile'])
            ->where(['layer' => '[a-z0-9_]+', 'z' => '[0-9]{1,2}', 'x' => '[0-9]{1,7}', 'y' => '[0-9]{1,7}'])
            ->middleware('throttle:600,1')->name('tile');
    });

Route::get('/nadi', [NadiEntryController::class, 'index'])->name('nadi.home');
Route::middleware('guest')->group(function (): void {
    Route::get('/nadi/login', [NadiEntryController::class, 'login'])->name('nadi.login');
    Route::post('/nadi/login', [NadiEntryController::class, 'authenticate'])->name('nadi.login.store');
});
Route::post('/nadi/logout', [NadiEntryController::class, 'logout'])->middleware('auth')->name('nadi.logout');

Route::middleware(['auth', 'osc.access'])->group(function (): void {
    Route::get('/nadi/meetings/{meeting}/{mode?}', [NadiHallController::class, 'show'])
        ->whereUlid('meeting')->whereIn('mode', ['peserta', 'kawalan', 'dewan'])->name('nadi.hall.show');
    Route::get('/nadi/meetings/{meeting}/minutes', [NadiMinutesController::class, 'show'])
        ->whereUlid('meeting')->name('nadi.minutes.show');
    Route::put('/nadi/meetings/{meeting}/minutes/{item}', [NadiMinutesController::class, 'update'])
        ->whereUlid(['meeting', 'item'])->middleware('throttle:30,1')->name('nadi.minutes.update');
    Route::get('/api/v1/nadi/meetings/{meeting}/minutes/{item}/decision', [NadiMinutesController::class, 'decision'])
        ->whereUlid(['meeting', 'item'])->middleware('throttle:120,1')->name('nadi.minutes.decision');
    Route::get('/api/v1/nadi/meetings/{meeting}/hall', [NadiHallController::class, 'state'])
        ->whereUlid('meeting')->middleware('throttle:120,1')->name('nadi.hall.state');
    Route::put('/api/v1/nadi/meetings/{meeting}/hall', [NadiHallController::class, 'update'])
        ->whereUlid('meeting')->middleware('throttle:120,1')->name('nadi.hall.update');
    Route::get('/api/v1/nadi/meetings/{meeting}/decision', [NadiDecisionController::class, 'show'])
        ->whereUlid('meeting')->middleware('throttle:120,1')->name('nadi.decision.show');
    Route::get('/api/v1/nadi/meetings/{meeting}/decision-deliveries', [NadiHallController::class, 'deliveries'])
        ->whereUlid('meeting')->middleware('throttle:120,1')->name('nadi.decision.deliveries');
    Route::post('/api/v1/nadi/meetings/{meeting}/decision/{action}', [NadiDecisionController::class, 'change'])
        ->whereUlid('meeting')->whereIn('action', ['proposal', 'peraku', 'confirm'])->middleware('throttle:30,1')->name('nadi.decision.change');
});

Route::middleware(['auth', 'throttle:240,1'])->get('/gis/applications/boundaries', [BoundaryController::class, 'index'])
    ->name('gis.applications.boundaries');

Route::middleware(['auth', 'throttle:240,1'])->get('/gis/cadastral-lot', [BoundaryController::class, 'pickCadastralLot'])
    ->name('gis.cadastral.pick');

Route::middleware(['auth', 'throttle:240,1'])->get('/gis/cadastral-lots/hierarchy', [BoundaryController::class, 'cadastralHierarchy'])
    ->name('gis.cadastral.hierarchy');

Route::middleware(['auth', 'throttle:240,1'])->get('/gis/cadastral-lots/search', [BoundaryController::class, 'searchCadastralLots'])
    ->name('gis.cadastral.search');

Route::middleware(['auth', 'throttle:120,1'])->post('/gis/cadastral-lots/union', [BoundaryController::class, 'unionCadastralLots'])
    ->name('gis.cadastral.union');

Route::middleware('auth')->post('/gis/applications/{application}/boundary', [BoundaryController::class, 'store'])
    ->name('gis.applications.boundary');

Route::middleware('auth')->post('/gis/applications/{application}/boundary/confirm', [BoundaryController::class, 'confirm'])
    ->name('gis.applications.boundary.confirm');

// Electoral boundaries support overview zoom 9; the controller still requires zoom 12 for the large reference layers.
Route::middleware(['auth', 'throttle:600,1'])->get('/gis/tiles/{layer}/{z}/{x}/{y}.pbf', [TileController::class, 'show'])
    ->whereIn('z', array_map('strval', range(TileController::MIN_ELECTORAL_ZOOM, TileController::MAX_ZOOM)))
    ->where(['x' => '[0-9]{1,7}', 'y' => '[0-9]{1,7}', 'layer' => '[a-z0-9_]+'])
    ->name('gis.tiles');
