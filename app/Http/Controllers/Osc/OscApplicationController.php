<?php

namespace App\Http\Controllers\Osc;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\User;
use App\Services\ApplicationExcelExport;
use App\Services\Osc\PkmActivationService;
use App\Services\Perancang\PicRotationService;
use App\Services\Perancang\PkmTimerService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Workshop OSC-001 / PRC-007 (ADR-433): one OSC register of every development application across the
 * four departments, the Pra-rundingan activation queue and the printable file docket.
 * The register is read-only and never grants department record access.
 */
class OscApplicationController extends Controller
{
    public const FILTERS = ['search', 'department', 'type', 'stage', 'status', 'year', 'district', 'queue'];

    private const OPEN_STATUSES_EXCLUDED = ['approved', 'rejected', 'withdrawn', 'closed'];

    public function index(Request $request): View|BinaryFileResponse
    {
        $this->authorizeView($request->user());
        $filters = $this->filters($request);
        $query = $this->query($filters);

        if ($request->routeIs('osc.applications.export')) {
            return app(ApplicationExcelExport::class)->download($query, 'osc', $request->query('columns'), $request->boolean('choose_columns'));
        }

        $applications = (clone $query)->with(['responsibleDepartment', 'assignee', 'sites',
            'applicationParties' => fn ($parties) => $parties->where('role', 'applicant')])
            ->orderByRaw("CASE WHEN current_stage = 'pre_consultation' THEN 0 ELSE 1 END")
            ->orderByDesc('submission_date')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        return view('osc.applications.index', [
            'applications' => $applications,
            'filters' => $filters,
            'pendingCount' => Application::query()->withoutTechnicalDuplicates()->where('current_stage', ApplicationStage::PreConsultation)->count(),
            'departments' => ['JPBD' => 'Perancang Bandar', 'JBANG' => 'Bangunan', 'JKEJ' => 'Kejuruteraan', 'JLAND' => 'Landskap'],
            'types' => Application::query()->distinct()->orderBy('application_type_id')->pluck('application_type_id'),
            'years' => Application::query()->whereNotNull('submission_year')->distinct()->orderByDesc('submission_year')->pluck('submission_year'),
            'districts' => ['Seberang Perai Utara', 'Seberang Perai Tengah', 'Seberang Perai Selatan'],
            'timer' => app(PkmTimerService::class),
        ]);
    }

    public function show(Request $request, Application $application, PkmTimerService $timer, PicRotationService $rotation): View
    {
        $this->authorizeView($request->user());
        $application->load(['responsibleDepartment', 'assignee', 'sites', 'lots', 'applicationParties.party', 'pkm',
            'stageHistory' => fn ($history) => $history->with('actor')]);
        $district = (string) ($application->sites->first()?->district ?? '');
        $pending = $application->current_stage === ApplicationStage::PreConsultation;

        return view('osc.applications.show', [
            'application' => $application,
            'progress' => $timer->progress($application),
            'canActivate' => $pending && $request->user()->canPerformOsc('osc.applications.activate'),
            'nextPic' => $pending && $district !== '' ? $rotation->preview($district) : null,
            'plannedDays' => $pending && $application->pkm ? $timer->workingDaysFor($application) : null,
            'district' => $district,
            'departmentUrl' => $this->departmentUrl($request->user(), $application),
        ]);
    }

    public function activate(Request $request, Application $application, PkmActivationService $activation): RedirectResponse
    {
        abort_unless($request->user()->canPerformOsc('osc.applications.activate'), 403);
        $data = $request->validate(['series' => ['required', 'string', 'max:20']], [], ['series' => 'siri fail']);
        $activated = $activation->activate($application, $request->user(), $data['series']);

        return redirect()->route('osc.applications.show', $activated)
            ->with('success', "Permohonan diaktifkan: fail {$activated->base_file_reference}, PIC {$activated->assignee?->name}.");
    }

    public function docket(Request $request, Application $application): View
    {
        $user = $request->user();
        abort_unless($user->canPerformOsc('osc.applications.view') || $user->canAccessApplication($application), 403);
        abort_if($application->activated_at === null && $application->base_file_reference === null, 404);
        $application->load(['assignee', 'sites', 'lots', 'applicationParties', 'pkm', 'responsibleDepartment']);

        return view('osc.applications.docket', ['application' => $application]);
    }

    private function authorizeView(User $user): void
    {
        abort_unless($user->canPerformOsc('osc.applications.view'), 403, 'Akses Daftar permohonan OSC tidak dibenarkan.');
    }

    private function filters(Request $request): array
    {
        $filters = [];
        foreach (self::FILTERS as $key) {
            $value = $request->query($key);
            $filters[$key] = is_string($value) ? trim($value) : '';
        }
        if (ApplicationStage::tryFrom($filters['stage']) === null) {
            $filters['stage'] = '';
        }
        if (ApplicationStatus::tryFrom($filters['status']) === null) {
            $filters['status'] = '';
        }
        if (! in_array($filters['queue'], ['', 'pra-rundingan', 'lewat'], true)) {
            $filters['queue'] = '';
        }

        return $filters;
    }

    private function query(array $filters): Builder
    {
        return Application::query()->withoutTechnicalDuplicates()
            ->when($filters['search'] !== '', function (Builder $query) use ($filters): void {
                $like = '%'.addcslashes($filters['search'], '%_\\').'%';
                $query->where(fn (Builder $inner) => $inner->where('application_reference', 'ilike', $like)
                    ->orWhere('base_file_reference', 'ilike', $like)->orWhere('external_reference', 'ilike', $like)
                    ->orWhere('title', 'ilike', $like));
            })
            ->when($filters['department'] !== '', fn (Builder $query) => $query->where('responsible_department_id', $filters['department']))
            ->when($filters['type'] !== '', fn (Builder $query) => $query->where('application_type_id', $filters['type']))
            ->when($filters['stage'] !== '', fn (Builder $query) => $query->where('current_stage', $filters['stage']))
            ->when($filters['status'] !== '', fn (Builder $query) => $query->where('current_status', $filters['status']))
            ->when(ctype_digit($filters['year']), fn (Builder $query) => $query->where('submission_year', (int) $filters['year']))
            ->when($filters['district'] !== '', fn (Builder $query) => $query->whereHas('sites', fn (Builder $sites) => $sites->where('district', $filters['district'])))
            ->when($filters['queue'] === 'pra-rundingan', fn (Builder $query) => $query->where('current_stage', ApplicationStage::PreConsultation))
            ->when($filters['queue'] === 'lewat', fn (Builder $query) => $query->whereNotNull('due_date')
                ->where('due_date', '<', now('Asia/Kuala_Lumpur')->toDateString())
                ->whereNotIn('current_status', self::OPEN_STATUSES_EXCLUDED)
                ->whereNotIn('current_stage', ['approval_issued', 'closed']));
    }

    private function departmentUrl(User $user, Application $application): ?string
    {
        if (! $user->canAccessApplication($application)) {
            return null;
        }

        return match ($application->application_type_id) {
            'PKM' => route('perancang.show', $application),
            'PL' => route('landskap.show', $application),
            'PKT', 'PKP' => route('kejuruteraan.show', $application),
            default => route('bangunan.show', $application),
        };
    }
}
