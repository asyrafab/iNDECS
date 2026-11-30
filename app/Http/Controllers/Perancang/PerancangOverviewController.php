<?php

namespace App\Http\Controllers\Perancang;

use App\Enums\ApplicationStage;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Perancang\PerancangDashboardService;
use App\Services\Perancang\PkmTimerService;
use App\Services\Referrals\DepartmentReferralService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Workshop PRC-005: OSC meetings with their papers, and PKMs still in process. */
class PerancangOverviewController extends Controller
{
    public function __construct(private readonly PerancangDashboardService $dashboard) {}

    public function meetings(Request $request): View
    {
        $year = preg_match('/^\d{4}$/', $request->string('year')->toString()) ? (int) $request->string('year')->toString() : null;
        $committee = $request->string('committee')->toString() ?: null;

        return view('perancang.overview.meetings', [
            'history' => $this->dashboard->history($year, $committee),
            // iNDECS meetings carry no committee name, so a committee filter shows history only.
            'native' => $committee === null ? $this->dashboard->native($year) : collect(),
            'years' => $this->dashboard->years(),
            'committees' => $this->dashboard->committees(),
            'year' => $year,
            'committee' => $committee,
        ]);
    }

    public function meeting(Request $request, string $key, DepartmentReferralService $access): View
    {
        $result = $this->dashboard->meeting($key);
        abort_if($result === null, 404);

        return view('perancang.overview.meeting', [
            'meeting' => $result['meeting'],
            'papers' => $result['papers'],
            'departments' => $access->departments(),
            'canOpen' => fn ($application) => $application !== null && $access->canOpen($request->user(), $application),
        ]);
    }

    public function inProcess(Request $request, PkmTimerService $timer): View
    {
        $stage = ApplicationStage::tryFrom($request->string('stage')->toString())?->value;
        $filters = ['stage' => $stage, 'category' => $request->string('category')->toString() ?: null,
            'pic' => ctype_digit($request->string('pic')->toString()) ? (int) $request->string('pic')->toString() : null,
            'overdue' => $request->boolean('overdue')];
        $applications = $this->dashboard->inProcess($request->user(), $filters);

        return view('perancang.overview.in-process', [
            'applications' => $applications,
            'progress' => $applications->getCollection()->mapWithKeys(fn ($application) => [$application->id => $timer->progress($application)]),
            'filters' => $filters,
            'stages' => $this->dashboard->stages($request->user()),
            'categories' => $this->dashboard->categories($request->user())->pluck('category'),
            'pics' => User::query()->where('department_id', 'JPBD')->where('account_type', 'staff')->where('is_active', true)->orderBy('name')->pluck('name', 'id'),
        ]);
    }
}
