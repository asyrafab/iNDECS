<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Airs\Models\ReviewFinding;
use App\Airs\Models\ReviewVersion;
use App\Airs\Review\FindingFeedbackService;
use App\Airs\Review\MatrixProfileProjection;
use App\Airs\Review\ProfileFieldReviewService;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\ApplicationDecision;
use App\Models\ApplicationDocument;
use App\Models\ApplicationRecommendation;
use App\Models\IssuedLetter;
use App\Models\PaidCheckJourney;
use App\Models\Site;
use App\Services\ApplicationExcelExport;
use App\Services\ApplicationRecommendationService;
use App\Services\Kejuruteraan\EngineeringApplicationAccess;
use App\Services\Kejuruteraan\LjupParticulars;
use App\Services\Kejuruteraan\LjupRecommendationSource;
use App\Services\Kejuruteraan\OfficerCheckPresenter;
use App\Services\Osc\ApplicationSiteRelations;
use App\Services\Osc\OscPhase4JklliService;
use App\Support\DepartmentStructure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Jabatan Kejuruteraan workspace for LJUP applications and their AIRS checks. */
final class KejuruteraanApplicationController extends Controller
{
    public function __construct(private readonly OfficerCheckPresenter $presenter) {}

    public function index(Request $request): View|BinaryFileResponse
    {
        $boundaryStatusOptions = [
            Site::BOUNDARY_STATUS_NEEDS_REVIEW => 'Perlu semakan',
            'temporary_lot' => 'Lot PT / Plot / Sementara',
            'linked_pkm' => 'Dipaut daripada PKM / Kes',
            Site::BOUNDARY_STATUS_AUTO_VERIFIED => 'Disahkan automatik',
            Site::BOUNDARY_STATUS_OFFICER_VERIFIED => 'Disahkan pegawai',
            Site::BOUNDARY_STATUS_MISSING => 'Tiada sempadan',
        ];
        $allowedTypes = app(EngineeringApplicationAccess::class)->types($request->user());
        if ($request->user()->canPerformLjup('access')) {
            $allowedTypes[] = 'LJUP';
        }
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', Rule::in($allowedTypes)],
            'status' => ['nullable', Rule::enum(ApplicationStatus::class)],
            'boundary_status' => ['nullable', Rule::in(array_keys($boundaryStatusOptions))],
        ]);

        $base = app(EngineeringApplicationAccess::class)->applications($request->user())->withoutTechnicalDuplicates();
        $metrics = [
            'total' => (clone $base)->count(),
            'approved' => (clone $base)->where('current_status', ApplicationStatus::Approved)->count(),
            'in_review' => (clone $base)->whereIn('current_status', [ApplicationStatus::Submitted, ApplicationStatus::InReview])->count(),
        ];

        $applications = (clone $base)->with(['applicationType', 'sites'])
            ->when(filled($filters['search'] ?? null), function ($query) use ($filters): void {
                $search = '%'.addcslashes($filters['search'], '\\%_').'%';
                $query->where(fn ($q) => $q->where('application_reference', 'ilike', $search)
                    ->orWhere('base_file_reference', 'ilike', $search)->orWhere('external_reference', 'ilike', $search)
                    ->orWhere('title', 'ilike', $search)
                    ->orWhereHas('applicationParties', fn ($party) => $party->where('submitted_snapshot->name', 'ilike', $search))
                    ->orWhereHas('lots', fn ($lots) => $lots->where('lot_number', 'ilike', $search))
                    ->orWhereHas('sites', fn ($sites) => $sites->where('development_address', 'ilike', $search)));
            })
            ->when(filled($filters['type'] ?? null), fn ($query) => $query->where('application_type_id', $filters['type']))
            ->when(filled($filters['status'] ?? null), fn ($query) => $query->where('current_status', $filters['status']))
            ->when(filled($filters['boundary_status'] ?? null), function ($query) use ($filters): void {
                $boundaryStatus = (string) $filters['boundary_status'];
                $query->whereHas('sites', function ($siteQuery) use ($boundaryStatus): void {
                    if ($boundaryStatus === 'temporary_lot') {
                        $siteQuery->whereRaw("(boundary_checks ->> 'uses_temporary_lot')::boolean IS TRUE");
                    } elseif ($boundaryStatus === 'linked_pkm') {
                        $siteQuery->where('boundary_match_tier', 'tier0_linked_pkm');
                    } else {
                        $siteQuery->where('boundary_status', $boundaryStatus);
                    }
                });
            })
            ->orderByDesc('submission_date')->orderByDesc('created_at')->orderByDesc('id');

        if ($request->routeIs('kejuruteraan.export')) {
            return app(ApplicationExcelExport::class)->download($applications, 'kejuruteraan', $request->query('columns'), $request->boolean('choose_columns'));
        }
        $applications = $applications->paginate(25)->withQueryString();
        $journeys = PaidCheckJourney::query()->whereIn('application_id', $applications->pluck('id'))->get()->keyBy('application_id');
        $types = collect($allowedTypes)->values();

        return view('kejuruteraan.index', compact('applications', 'journeys', 'metrics', 'filters', 'types', 'boundaryStatusOptions'));
    }

    public function show(Request $request, string $application): View
    {
        $native = app(EngineeringApplicationAccess::class)->applications($request->user())
            ->whereIn('application_type_id', ['PKT', 'PKP'])->find($application);
        if ($native) {
            $native->load([
                'applicationType',
                'developmentCase.applications.applicationType',
                'earthworks',
                'drainage',
                'currentDocuments',
                'sites',
                'lots',
                'applicationParties',
                'stageHistory.actor',
            ]);
            $notes = DB::table(DepartmentStructure::applicationTable($native->application_type_id))
                ->where('application_id', $native->id)
                ->value('technical_notes');
            $audit = DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')
                ->where('a.auditable_type', Application::class)->where('a.auditable_id', $native->id)
                ->orderByDesc('a.id')->select('a.created_at', 'a.event', 'u.name as actor_name')->get();
            $oscDecisions = Schema::hasTable('core.osc_minute_decisions')
                ? DB::table('core.osc_minute_decisions as d')
                    ->join('core.osc_minute_meetings as m', 'm.id', '=', 'd.minute_meeting_id')
                    ->where('d.application_id', $native->id)
                    ->orderBy('d.decision_date')->orderBy('d.id')
                    ->select('d.*', 'm.meeting_number')
                    ->get()
                : collect();
            $minuteDoc = $native->currentDocuments->first(
                fn ($doc) => str_starts_with((string) $doc->storage_path, 'osc-minutes://'),
            );
            $agencyDocs = $native->currentDocuments->filter(
                fn ($doc) => str_starts_with((string) $doc->storage_path, 'surat-agensi://'),
            )->values();
            $jklliNearby = app(OscPhase4JklliService::class)
                ->nearbyDecisionsForSite($native->sites->first());

            $native->load(['canonicalApplication.sites', 'canonicalApplication.lots', 'duplicateRepresentations.sites', 'duplicateRepresentations.lots']);

            return view('kejuruteraan.native-show', [
                'siteSiblings' => app(ApplicationSiteRelations::class)->siblings($native),
                'dossierSiblings' => $native->dossierSiblings(),
                'application' => $native,
                'notes' => $notes,
                'audit' => $audit,
                'oscDecisions' => $oscDecisions,
                'minuteDoc' => $minuteDoc,
                'agencyDocs' => $agencyDocs,
                'jklliNearby' => $jklliNearby,
            ]);
        }
        $record = $this->application($request, $application);
        $recommendationContext = null;
        $recommendations = collect();
        if ($request->user()->canPerformLjup('review')) {
            try {
                $recommendationContext = app(ApplicationRecommendationService::class)->context($request->user(), $record->id, app(LjupRecommendationSource::class));
            } catch (HttpExceptionInterface $exception) {
                if ($exception->getStatusCode() !== 409) {
                    throw $exception;
                }
            }
            $recommendations = ApplicationRecommendation::query()->where('application_id', $record->id)
                ->with(['actor', 'letterDraft'])->orderByDesc('revision')->get();
        }

        // KEJ-001: decisions, owner/lots and (later) issued letters.
        $decisionSection = [
            'latest' => ApplicationRecommendation::query()->where('application_id', $record->id)->with('actor')->orderByDesc('revision')->first(),
            'decisions' => ApplicationDecision::query()->where('application_id', $record->id)->with(['actor', 'recommendation'])->orderByDesc('decided_at')->get(),
            'particulars' => app(LjupParticulars::class)->current($record),
            'canDecide' => $request->user()->canDecideLjup(),
            'canCorrect' => $request->user()->canPerformLjup('review') || $request->user()->canDecideLjup(),
            'letters' => IssuedLetter::query()->where('application_id', $record->id)->orderByDesc('created_at')->get(),
        ];

        return view('kejuruteraan.show', ['application' => $record, 'view' => $this->presenter->for($record), 'decisionSection' => $decisionSection,
            'recommendationContext' => $recommendationContext, 'recommendations' => $recommendations,
            'recommendationOutcomes' => app(LjupRecommendationSource::class)->outcomes()]);
    }

    public function storeRecommendation(Request $request, string $application, ApplicationRecommendationService $service, LjupRecommendationSource $source): RedirectResponse
    {
        $record = $this->application($request, $application);
        $recommendation = $service->record($request->user(), $record->id, $source, $request->all());

        return redirect()->route('kejuruteraan.recommendations.preview', [$record, $recommendation])
            ->with('status', 'Syor dalaman dan draf surat disimpan. Tiada keputusan rasmi dikeluarkan.');
    }

    public function previewRecommendation(Request $request, string $application, string $recommendation): Response
    {
        abort_unless($request->user()->canPerformLjup('review'), 403);
        $record = $this->application($request, $application);
        $revision = ApplicationRecommendation::query()->where('application_id', $record->id)->with('letterDraft')->findOrFail($recommendation);
        $draft = $revision->letterDraft;
        abort_unless($draft && $draft->template_key === 'internal-recommendation' && $draft->template_version === 1, 409);

        return response()->view('kejuruteraan.letters.internal-v1', ['application' => $record, 'recommendation' => $revision, 'draft' => $draft,
            'letter' => $draft->content_snapshot])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function document(Request $request, string $application, string $document): StreamedResponse|BinaryFileResponse
    {
        $native = app(EngineeringApplicationAccess::class)->applications($request->user())
            ->whereIn('application_type_id', ['PKT', 'PKP'])->find($application);
        $record = $native ?? $this->application($request, $application);
        $file = ApplicationDocument::query()->where('application_id', $record->id)->findOrFail($document);

        if ($file->isOscMinutesReference() || $file->isOscPapersReference() || $file->isSuratAgensiReference() || $file->isJkpppReference() || $file->isBantahanReference()) {
            $disk = $file->storageDisk();
            $rel = $file->resolvedStoragePath();
            abort_unless($disk->exists($rel), 404);
            $abs = realpath($disk->path($rel));
            abort_unless($abs !== false && is_file($abs), 404);
            abort_unless(hash_equals($file->checksum_sha256, hash_file('sha256', $abs)), 409, 'Integriti dokumen tidak sepadan.');

            return response()->download($abs, $file->original_name, [
                'Content-Type' => $file->mime_type,
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return Storage::disk('local')->response($file->storage_path, $file->original_name, [
            'Content-Type' => $file->mime_type, 'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "frame-ancestors 'self'", 'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    public function storeFeedback(Request $request, string $application, string $finding, FindingFeedbackService $feedback): RedirectResponse
    {
        abort_unless($request->user()->canPerformLjup('review'), 403);
        $record = $this->application($request, $application);
        $found = ReviewFinding::query()->whereKey($finding)
            ->whereHas('reviewVersion.reviewCase', fn ($query) => $query->where('application_id', $record->id))->firstOrFail();
        $data = $request->validate(['officer_status' => ['required', 'string'], 'officer_comment' => ['nullable', 'string', 'max:2000'],
            'after_save' => ['nullable', Rule::in(['stay', 'next'])], 'review_mode' => ['nullable', Rule::in(['focus', 'overview'])]]);
        $feedback->record($request->user(), $found, $data['officer_status'], $data['officer_comment'] ?? null);

        if (($data['after_save'] ?? 'stay') === 'next') {
            $version = $found->reviewVersion()->firstOrFail();
            $next = $this->presenter->nextUnreviewed($version, $found->id);
            if ($next !== null) {
                return redirect(route('kejuruteraan.show', ['application' => $record->id, 'review' => 'focus', 'finding' => $next]).'#finding-'.$next)
                    ->with('status', 'Ulasan disimpan. Teruskan dengan dapatan seterusnya yang belum diulas.');
            }

            return redirect(route('kejuruteraan.show', ['application' => $record->id, 'review' => 'focus']).'#review-complete-'.$version->check_number)
                ->with('status', 'Ulasan disimpan. Semua dapatan dalam semakan ini telah mempunyai ulasan pegawai. Ini bukan keputusan rasmi.');
        }

        $parameters = ['application' => $record->id];
        if (isset($data['review_mode'])) {
            $parameters['review'] = $data['review_mode'];
            $parameters['finding'] = $found->id;
        }

        return redirect(route('kejuruteraan.show', $parameters).'#finding-'.$found->id)->with('status', 'Ulasan pegawai bagi '.$found->rule_id.' disimpan.');
    }

    public function storeFieldReview(Request $request, string $application, ProfileFieldReviewService $fields): RedirectResponse
    {
        abort_unless($request->user()->canPerformLjup('review'), 403);
        $record = $this->application($request, $application);
        $data = $request->validate([
            'review_version_id' => ['required', 'string'],
            'field' => ['required', Rule::in(MatrixProfileProjection::FIELDS)],
            'disposition' => ['required', Rule::in(['ACCEPTED', 'CORRECTED', 'REJECTED'])],
            'value' => ['nullable', 'string', 'max:2000'], 'reason' => ['required', 'string', 'max:2000'],
            'expected_revision' => ['required', 'integer', 'min:0'],
        ]);
        $version = ReviewVersion::query()->whereKey($data['review_version_id'])
            ->whereHas('reviewCase', fn ($query) => $query->where('application_id', $record->id))->firstOrFail();
        $fields->record($request->user(), $version, $data['field'], $data['disposition'], $data['value'] ?? null, $data['reason'], (int) $data['expected_revision']);

        return redirect(route('kejuruteraan.show', $record).'#profil')->with('status', 'Semakan medan disimpan. Rekod rasmi iNDECS tidak diubah.');
    }

    private function application(Request $request, string $id): Application
    {
        abort_unless($request->user()->canPerformLjup('access'), 403);

        return Application::query()->visibleToLjupOfficer($request->user())->findOrFail($id);
    }
}
