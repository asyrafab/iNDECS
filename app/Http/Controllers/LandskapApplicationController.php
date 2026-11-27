<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ApplicationStatus;
use App\Http\Requests\StoreLandskapApplicationRequest;
use App\Models\Application;
use App\Models\ApplicationType;
use App\Models\LandscapeApplication;
use App\Models\Site;
use App\Services\ApplicationExcelExport;
use App\Services\CorePermissionService;
use App\Services\LandskapRegistrationService;
use App\Services\Osc\ApplicationSiteRelations;
use App\Services\WorkflowService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class LandskapApplicationController extends Controller
{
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
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(ApplicationStatus::class)],
            'boundary_status' => ['nullable', Rule::in(array_keys($boundaryStatusOptions))],
        ]);
        $types = collect(LandscapeApplication::TYPES)->filter(fn (string $type) => $request->user()->canAccessLandskap())->values();
        $base = Application::query()->withoutTechnicalDuplicates()->where('responsible_department_id', 'JLAND')
            ->whereIn('application_type_id', $types)->visibleTo($request->user());
        $metrics = [
            'total' => (clone $base)->count(),
            'submitted' => (clone $base)->where('current_status', ApplicationStatus::Submitted)->count(),
            'in_review' => (clone $base)->where('current_status', ApplicationStatus::InReview)->count(),
        ];
        $applications = $base->with(['applicationType', 'landscape', 'sites'])
            ->when(filled($filters['search'] ?? null), function ($query) use ($filters): void {
                $search = '%'.addcslashes($filters['search'], '\\%_').'%';
                $query->where(fn ($query) => $query->where('application_reference', 'ilike', $search)
                    ->orWhere('base_file_reference', 'ilike', $search)->orWhere('external_reference', 'ilike', $search)->orWhere('title', 'ilike', $search)
                    ->orWhereHas('applicationParties', fn ($party) => $party->where('submitted_snapshot->name', 'ilike', $search))
                    ->orWhereHas('lots', fn ($lots) => $lots->where('lot_number', 'ilike', $search))
                    ->orWhereHas('sites', fn ($sites) => $sites->where('development_address', 'ilike', $search)));
            })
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
            ->latest('submission_date')->latest('id');

        if ($request->routeIs('landskap.export')) {
            return app(ApplicationExcelExport::class)->download($applications, 'landskap', $request->query('columns'), $request->boolean('choose_columns'));
        }
        $applications = $applications->paginate(15)->withQueryString();

        return view('landskap.index', compact('applications', 'metrics', 'filters', 'types', 'boundaryStatusOptions'));
    }

    public function create(Request $request): View
    {
        $types = ApplicationType::query()->whereIn('id', LandscapeApplication::TYPES)->where('is_active', true)->where('primary_department_id', 'JLAND')
            ->get()->filter(fn ($type) => $request->user()->canPerformLandskap('register') && $request->user()->canPerformLandskap('access'));
        abort_if($types->isEmpty(), 403);
        $districts = $request->user()->role !== 'system_admin' && filled($request->user()->district) ? [$request->user()->district] : LandscapeApplication::DISTRICTS;

        return view('landskap.create', compact('types', 'districts'));
    }

    public function store(StoreLandskapApplicationRequest $request, LandskapRegistrationService $registration): RedirectResponse
    {
        $application = $registration->register($request->validated(), $request->user());

        return to_route('landskap.show', $application)->with('success', 'Permohonan '.$application->application_reference.' berjaya didaftarkan.');
    }

    public function show(Request $request, Application $application): View
    {
        abort_unless(in_array($application->application_type_id, LandscapeApplication::TYPES, true) && $application->responsible_department_id === 'JLAND', 404);
        abort_unless($request->user()->canAccessApplication($application), 403);
        $application->load([
            'applicationType',
            'developmentCase.applications.applicationType',
            'landscape',
            'currentDocuments',
            'sites',
            'lots',
            'applicationParties',
            'stageHistory.actor',
        ]);
        $audit = DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')
            ->where('a.auditable_type', Application::class)->where('a.auditable_id', $application->id)
            ->orderByDesc('a.id')->select('a.created_at', 'a.event', 'u.name as actor_name')->get();
        $transitions = DB::table('core.workflow_transitions as t')
            ->join('core.workflow_templates as w', 'w.id', '=', 't.workflow_template_id')
            ->where('w.id', $application->workflow_template_id)->where('w.is_active', true)
            ->where('w.application_type_id', $application->application_type_id)->select('t.*')
            ->where('from_stage', $application->current_stage->value)->where('from_status', $application->current_status->value)
            ->get()->filter(fn ($transition) => app(CorePermissionService::class)->userCan($request->user(), $transition->permission_name, $request->user()->department_id, $application->application_type_id));
        $oscDecisions = Schema::hasTable('core.osc_minute_decisions')
            ? DB::table('core.osc_minute_decisions as d')
                ->join('core.osc_minute_meetings as m', 'm.id', '=', 'd.minute_meeting_id')
                ->where('d.application_id', $application->id)
                ->orderBy('d.decision_date')->orderBy('d.id')
                ->select('d.*', 'm.meeting_number')
                ->get()
            : collect();
        $minuteDoc = $application->currentDocuments->first(
            fn ($doc) => str_starts_with((string) $doc->storage_path, 'osc-minutes://'),
        );
        $jkpppDoc = $application->currentDocuments->first(
            fn ($doc) => str_starts_with((string) $doc->storage_path, 'jkppp://'),
        );

        $siteSiblings = app(ApplicationSiteRelations::class)->siblings($application);
        $dossierSiblings = $application->dossierSiblings();
        $application->load(['canonicalApplication.sites', 'canonicalApplication.lots', 'duplicateRepresentations.sites', 'duplicateRepresentations.lots']);

        return view('landskap.show', compact('siteSiblings', 'dossierSiblings', 'application', 'audit', 'transitions', 'oscDecisions', 'minuteDoc', 'jkpppDoc'));
    }

    public function transition(Request $request, Application $application, WorkflowService $workflow): RedirectResponse
    {
        abort_unless(in_array($application->application_type_id, LandscapeApplication::TYPES, true) && $application->responsible_department_id === 'JLAND', 404);
        $data = $request->validate(['action' => ['required', 'string', 'max:100'], 'row_version' => ['required', 'integer', 'min:1'], 'remarks' => ['nullable', 'string', 'max:2000']]);
        $workflow->transition($application, $data['action'], (int) $data['row_version'], $request->user(), $data['remarks'] ?? null);

        return to_route('landskap.show', $application)->with('success', 'Peringkat permohonan dikemas kini.');
    }
}
