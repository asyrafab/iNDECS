<?php

namespace App\Http\Controllers;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Enums\CompletenessItemStatus;
use App\Http\Requests\StorePkmApplicationRequest;
use App\Http\Requests\StorePkmDocumentRequest;
use App\Http\Requests\UpdatePkmDetailsRequest;
use App\Http\Requests\UpdateCompletenessItemRequest;
use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\DocumentType;
use App\Models\Osc\ApplicationDecisionReceipt;
use App\Models\PkmApplication;
use App\Models\PkmCompletenessItem;
use App\Models\Site;
use App\Services\ApplicationExcelExport;
use App\Services\Osc\ApplicationSiteRelations;
use App\Services\Perancang\PkmDetailFields;
use App\Services\Perancang\PkmDetailService;
use App\Services\PkmDocumentService;
use App\Services\PkmRegistrationService;
use App\Services\PkmWorkflowService;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PkmApplicationController extends Controller
{
    public function index(Request $request): View|BinaryFileResponse
    {
        $search = trim($request->string('search')->toString());
        $status = ApplicationStatus::tryFrom($request->string('status')->toString());
        $category = trim($request->string('category')->toString());
        $yearInput = $request->input('year');
        $year = (is_numeric($yearInput) && (int) $yearInput > 1900) ? (int) $yearInput : null;
        $boundaryStatusOptions = [
            Site::BOUNDARY_STATUS_NEEDS_REVIEW => 'Perlu semakan',
            'temporary_lot' => 'Lot PT / Plot / Sementara',
            'image_plan_mismatch' => 'Tidak sepadan pelan imej (.jgw)',
            'image_plan_confirmed' => 'Disahkan pelan imej (.jgw)',
            Site::BOUNDARY_STATUS_AUTO_VERIFIED => 'Disahkan automatik',
            Site::BOUNDARY_STATUS_OFFICER_VERIFIED => 'Disahkan pegawai',
            Site::BOUNDARY_STATUS_MISSING => 'Tiada sempadan',
        ];
        $boundaryStatus = trim($request->string('boundary_status')->toString());
        if (! array_key_exists($boundaryStatus, $boundaryStatusOptions)) {
            $boundaryStatus = '';
        }
        $sortOptions = ['submitted' => 'Tarikh diterima', 'reference' => 'Rujukan Fail Induk',
            'title' => 'Cadangan pembangunan', 'land_use' => 'Guna tanah', 'location' => 'Lokasi (mukim)',
            'stage' => 'Peringkat', 'status' => 'Status'];
        $sort = is_string($request->query('sort')) && isset($sortOptions[$request->query('sort')]) ? $request->query('sort') : 'submitted';
        $direction = in_array($request->query('direction'), ['asc', 'desc'], true) ? $request->query('direction') : 'desc';

        $applications = Application::query()->withoutTechnicalDuplicates()
            ->pkm()
            ->visibleTo($request->user())
            ->with(['pkm', 'sites' => fn ($query) => $query->orderByDesc('application_sites.is_primary')->orderBy('core.sites.id')])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('application_reference', 'ilike', "%{$search}%")
                        ->orWhere('base_file_reference', 'ilike', "%{$search}%")->orWhere('external_reference', 'ilike', "%{$search}%")
                        ->orWhere('title', 'ilike', "%{$search}%")
                        ->orWhereHas('pkm', function ($pkmQuery) use ($search): void {
                            $pkmQuery->where('legacy_no_fail', 'ilike', "%{$search}%")
                                ->orWhere('legacy_fail_m', 'ilike', "%{$search}%")
                                ->orWhere('legacy_status_kini', 'ilike', "%{$search}%");
                        });
                });
            })
            ->when($status !== null, fn ($query) => $query->where('current_status', $status))
            ->when($category !== '', function ($query) use ($category): void {
                $query->whereHas('pkm', fn ($pkmQuery) => $pkmQuery->where('permission_category', $category));
            })
            ->when($year !== null, fn ($query) => $query->where('submission_year', $year))
            ->when($boundaryStatus !== '', function ($query) use ($boundaryStatus): void {
                $query->whereHas('sites', function ($siteQuery) use ($boundaryStatus): void {
                    if ($boundaryStatus === 'temporary_lot') {
                        $siteQuery->whereRaw("(boundary_checks ->> 'uses_temporary_lot')::boolean IS TRUE");
                    } elseif ($boundaryStatus === 'image_plan_confirmed') {
                        $siteQuery->whereRaw("boundary_checks -> 'image_plan' ->> 'verdict' = 'plan_confirmed'");
                    } elseif ($boundaryStatus === 'image_plan_mismatch') {
                        $siteQuery->whereRaw("boundary_checks -> 'image_plan' ->> 'verdict' IN ('plan_mismatch_no_content', 'plan_oversized_or_partial')");
                    } else {
                        $siteQuery->where('boundary_status', $boundaryStatus);
                    }
                });
            });
        if ($sort === 'land_use') {
            $applications->orderBy(PkmApplication::query()->select('proposed_land_use')->whereColumn('application_id', 'core.applications.id')->limit(1), $direction);
        } elseif ($sort === 'location') {
            $applications->orderBy(DB::table('core.sites')->select('mukim')->join('core.application_sites as sort_site', 'sort_site.site_id', '=', 'core.sites.id')
                ->whereColumn('sort_site.application_id', 'core.applications.id')->orderByDesc('sort_site.is_primary')->orderBy('core.sites.id')->limit(1), $direction);
        } elseif (in_array($sort, ['stage', 'status'], true)) {
            $field = $sort === 'stage' ? 'current_stage' : 'current_status';
            $cases = $sort === 'stage' ? ApplicationStage::cases() : ApplicationStatus::cases();
            $bindings = [];
            foreach ($cases as $case) {
                array_push($bindings, $case->value, $case->label());
            }
            $applications->orderByRaw('CASE '.$field.str_repeat(' WHEN ? THEN ?', count($cases)).' END '.$direction.' NULLS LAST', $bindings);
        } else {
            $field = ['submitted' => 'submission_date', 'reference' => 'base_file_reference', 'title' => 'title'][$sort];
            $applications->orderByRaw($field.' '.$direction.' NULLS LAST');
        }
        $applications->orderBy('application_reference', $direction)->orderBy('id', $direction);

        if ($request->routeIs('perancang.export')) {
            return app(ApplicationExcelExport::class)->download($applications, 'perancang', $request->query('columns'), $request->boolean('choose_columns'));
        }
        $applications = $applications->paginate(15)->withQueryString();

        $categories = PkmApplication::query()
            ->whereNotNull('permission_category')
            ->where('permission_category', '!=', '')
            ->distinct()
            ->orderBy('permission_category')
            ->pluck('permission_category')
            ->all();

        $years = Application::query()
            ->pkm()
            ->whereNotNull('submission_year')
            ->distinct()
            ->orderByDesc('submission_year')
            ->pluck('submission_year')
            ->all();

        return view('pkm.index', [
            'applications' => $applications,
            'statuses' => ApplicationStatus::cases(),
            'selectedStatus' => $status?->value,
            'categories' => $categories,
            'selectedCategory' => $category !== '' ? $category : null,
            'years' => $years,
            'selectedYear' => $year,
            'boundaryStatusOptions' => $boundaryStatusOptions,
            'selectedBoundaryStatus' => $boundaryStatus !== '' ? $boundaryStatus : null,
            'search' => $search,
            'sortOptions' => $sortOptions, 'selectedSort' => $sort, 'selectedDirection' => $direction,
        ]);
    }

    public function create(): View
    {
        return view('pkm.create', ['today' => now()->toDateString()]);
    }

    public function store(
        StorePkmApplicationRequest $request,
        PkmRegistrationService $registration,
    ): RedirectResponse {
        $application = $registration->register($request->validated(), $request->user());

        return redirect()
            ->route('perancang.show', $application)
            ->with('success', "Permohonan {$application->application_reference} berjaya didaftarkan.");
    }

    public function show(Request $request, Application $application): View
    {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless($request->user()->canAccessApplication($application), 403);

        $application->load([
            'pkm.components',
            'pkm.facilities',
            'pkm.technicalReviews',
            'pkm.neighbourNotices',
            'pkm.issues',
            'pkm.conditions',
            'applicationParties.party',
            'sites',
            'lots',
            'stageHistory',
            'assignee',
            'currentDocuments.documentType',
            'completenessReviews.items.documentType',
            'completenessReviews.openedBy',
            'completenessReviews.decidedBy',
        ]);

        $activeReview = $application->completenessReviews->first();
        $currentDocuments = $application->currentDocuments->keyBy('document_type_id');
        $oscDecisions = ApplicationDecisionReceipt::query()->where('application_id', $application->id)
            ->latest('confirmed_at')->orderByDesc('decision_id')->get();

        $siteSiblings = app(ApplicationSiteRelations::class)->siblings($application);
        $dossierSiblings = $application->dossierSiblings();
        $application->load(['canonicalApplication.sites', 'canonicalApplication.lots', 'duplicateRepresentations.sites', 'duplicateRepresentations.lots']);

        return view('pkm.show', compact('siteSiblings', 'dossierSiblings', 'application', 'activeReview', 'currentDocuments', 'oscDecisions'));
    }

    public function editDetails(Request $request, Application $application, PkmDetailFields $fields): View
    {
        abort_unless($application->application_type_id === 'PKM' && $application->pkm !== null, 404);
        abort_unless($request->user()->canAccessApplication($application), 403);
        $application->load('pkm.facilities');

        return view('pkm.details', ['application' => $application, 'fields' => $fields]);
    }

    public function updateDetails(UpdatePkmDetailsRequest $request, Application $application, PkmDetailService $details): RedirectResponse
    {
        abort_unless($application->application_type_id === 'PKM' && $application->pkm !== null, 404);
        abort_unless($request->user()->canAccessApplication($application), 403);
        $data = $request->validated();
        foreach (['directors', 'facilities'] as $list) {
            if ($request->boolean($list.'_present')) {
                $data[$list] ??= []; // every row removed on the form
            }
        }
        $details->save($application->pkm, $data, $request->user());

        return redirect()->route('perancang.show', $application)->with('success', 'Butiran permohonan dikemas kini.');
    }

    public function startReview(
        Request $request,
        Application $application,
        PkmWorkflowService $workflow,
    ): RedirectResponse {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless($request->user()->canAccessApplication($application), 403);

        try {
            $workflow->startCompletenessReview($application, $request->user());
        } catch (DomainException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Semakan kelengkapan telah dimulakan.');
    }

    public function storeDocument(
        StorePkmDocumentRequest $request,
        Application $application,
        DocumentType $documentType,
        PkmDocumentService $documents,
    ): RedirectResponse {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless($request->user()->canAccessApplication($application), 403);

        try {
            $document = $documents->upload(
                $application,
                $documentType,
                $request->file('document'),
                $request->user(),
            );
        } catch (DomainException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', "Dokumen dimuat naik sebagai versi {$document->revision_number}.");
    }

    public function downloadDocument(
        Request $request,
        Application $application,
        ApplicationDocument $document,
    ): StreamedResponse {
        abort_unless($application->application_type_id === 'PKM' && $document->application_id === $application->id, 404);
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless($request->user()->canAccessApplication($application), 403);

        $disk = $document->storageDisk();
        $path = $document->resolvedStoragePath();
        abort_unless($disk->exists($path), 404);

        if ($request->boolean('inline')) {
            return $disk->response($path, $document->original_name, [
                'Content-Type' => $document->mime_type ?: 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
            ], 'inline');
        }

        return $disk->download($path, $document->original_name);
    }

    public function updateCompletenessItem(
        UpdateCompletenessItemRequest $request,
        Application $application,
        PkmCompletenessItem $item,
        PkmWorkflowService $workflow,
    ): RedirectResponse {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless($request->user()->canAccessApplication($application), 403);

        try {
            $workflow->reviewItem(
                $application,
                $item,
                CompletenessItemStatus::from($request->validated('status')),
                $request->validated('remarks'),
                $request->user(),
            );
        } catch (DomainException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Status dokumen telah dikemas kini.');
    }

    public function completeReview(
        Request $request,
        Application $application,
        PkmWorkflowService $workflow,
    ): RedirectResponse {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless($request->user()->canAccessApplication($application), 403);
        $data = $request->validate(['remarks' => ['nullable', 'string', 'max:2000']]);

        try {
            $workflow->completeReview($application, $data['remarks'] ?? null, $request->user());
        } catch (DomainException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Permohonan disahkan lengkap dan diteruskan ke penilaian fi.');
    }

    public function returnForAmendment(
        Request $request,
        Application $application,
        PkmWorkflowService $workflow,
    ): RedirectResponse {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless($request->user()->canAccessApplication($application), 403);
        $data = $request->validate(['remarks' => ['required', 'string', 'max:2000']]);

        try {
            $workflow->returnForAmendment($application, $data['remarks'], $request->user());
        } catch (DomainException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Permohonan dikembalikan untuk pindaan.');
    }

    public function resubmit(
        Request $request,
        Application $application,
        PkmWorkflowService $workflow,
    ): RedirectResponse {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless($request->user()->canAccessApplication($application), 403);

        try {
            $workflow->resubmit($application, $request->user());
        } catch (DomainException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Pindaan dihantar semula dan kitaran semakan baharu dibuka.');
    }
}
