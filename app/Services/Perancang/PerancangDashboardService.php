<?php

declare(strict_types=1);

namespace App\Services\Perancang;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\DepartmentReferral;
use App\Models\Osc\Meeting;
use App\Models\User;
use App\Services\Perancang\BorangJ\FollowupService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Workshop PRC-005: the Perancang dashboard by Kategori KM, OSC meetings (historical PKM meeting
 * records plus iNDECS OSC meetings of every department) and PKMs still in process.
 */
final class PerancangDashboardService
{
    /** Decided or finished: everything else is "in process". */
    public const DECIDED = ['approved', 'rejected', 'withdrawn', 'closed'];

    // NULL and blank committee or number are the same meeting, so grouping uses the same expressions as the key.
    private const COMMITTEE = "coalesce(nullif(trim(p.committee_name), ''), '')";

    private const NUMBER = "coalesce(nullif(trim(p.meeting_number), ''), '')";

    private const MEETING_KEY = "md5(coalesce(nullif(trim(p.committee_name), ''), '') || '|' || coalesce(nullif(trim(p.meeting_number), ''), '') || '|' || p.meeting_date::text)";

    /** Agenda items actually on a meeting's agenda (not proposed, endorsed only, or returned). */
    private const ON_AGENDA = 'accepted';

    /** @return array{categories: Collection, stages: Collection, meetings: Collection} */
    public function dashboard(User $user): array
    {
        // Meetings are committee-wide (every paper presented), not limited to the user's district; see ADR-435.
        return ['categories' => $this->categories($user), 'stages' => $this->stages($user), 'meetings' => $this->latestMeetings(5),
            // Workshop PRC-003: KMs ending within 90 days.
            'expiring' => app(KmValidityService::class)->list($user, 'akan_tamat', 8, 'km_page'),
            // Borang J: conditional approvals still in follow-up (replaced PRC-008).
            'amendments' => $this->amendments($user)];
    }

    /** @return Collection<int, object> open Borang J follow-ups in the user's scope: recommended withdrawals, then ready to certify, then by deadline */
    public function amendments(User $user): Collection
    {
        return DB::table('perancang.pkm_condition_followups as f')
            ->joinSub($this->pkm($user)->select('core.applications.id', 'core.applications.base_file_reference', 'core.applications.application_reference'), 'a', 'a.id', '=', 'f.application_id')
            ->whereIn('f.state', FollowupService::OPEN_STATES)
            ->orderByRaw("CASE f.state WHEN 'disyorkan_tarik_balik' THEN 0 WHEN 'sedia_diperaku' THEN 1 ELSE 2 END")->orderBy('f.deadline_on')->orderBy('f.id')
            ->limit(10)->get(['f.application_id', 'f.state', 'f.deadline_on', 'a.base_file_reference', 'a.application_reference']);
    }

    public function categories(User $user): Collection
    {
        $decided = "'".implode("', '", self::DECIDED)."'";

        return $this->pkm($user)->join('perancang.app_pkm_applications as p', 'p.application_id', '=', 'core.applications.id')
            ->selectRaw("coalesce(nullif(trim(p.permission_category), ''), 'Tiada kategori') as category")
            ->selectRaw("count(*) filter (where core.applications.current_status not in ({$decided})) as in_process")
            ->selectRaw("count(*) filter (where core.applications.current_status = 'approved') as approved")
            ->selectRaw("count(*) filter (where core.applications.current_status = 'rejected') as rejected")
            ->selectRaw("count(*) filter (where core.applications.current_status in ('withdrawn', 'closed')) as other")
            ->selectRaw('count(*) as total')
            ->groupByRaw('1')->orderByDesc('total')->toBase()->get()
            ->map(fn ($row) => ['category' => $row->category, 'in_process' => (int) $row->in_process, 'approved' => (int) $row->approved,
                'rejected' => (int) $row->rejected, 'other' => (int) $row->other, 'total' => (int) $row->total]);
    }

    public function stages(User $user): Collection
    {
        $counts = $this->inProcessQuery($user)->toBase()->selectRaw('current_stage, count(*) as aggregate')->groupBy('current_stage')
            ->pluck('aggregate', 'current_stage');

        return collect(ApplicationStage::cases())->filter(fn (ApplicationStage $stage) => $counts->has($stage->value))
            ->map(fn (ApplicationStage $stage) => ['stage' => $stage->value, 'label' => $stage->label(), 'count' => (int) $counts[$stage->value]])->values();
    }

    /** @param array{stage?: ?string, category?: ?string, pic?: ?int, overdue?: bool} $filters */
    public function inProcess(User $user, array $filters): LengthAwarePaginator
    {
        $query = $this->inProcessQuery($user)->with(['pkm:application_id,permission_category', 'assignee:id,name'])
            ->withCount(['referrals as open_referrals_count' => fn (Builder $referrals) => $referrals->whereIn('status', DepartmentReferral::OPEN)]);
        if (filled($filters['stage'] ?? null)) {
            $query->where('current_stage', $filters['stage']);
        }
        if (filled($filters['category'] ?? null)) {
            $query->whereHas('pkm', fn (Builder $pkm) => $pkm->where('permission_category', $filters['category']));
        }
        if (filled($filters['pic'] ?? null)) {
            $query->where('assigned_to', (int) $filters['pic']);
        }
        if ($filters['overdue'] ?? false) {
            $query->whereDate('due_date', '<', now('Asia/Kuala_Lumpur')->toDateString());
        }

        return $query->orderByRaw('due_date ASC NULLS LAST')->orderByDesc('submission_date')->orderBy('id')->paginate(50)->withQueryString();
    }

    /** Historical meetings recorded on PKMs, newest first. */
    public function history(?int $year, ?string $committee): LengthAwarePaginator
    {
        $query = $this->historyQuery($year, $committee);

        return $query->paginate(30)->withQueryString();
    }

    private function historyQuery(?int $year, ?string $committee): QueryBuilder
    {
        $query = $this->historyBase()
            ->selectRaw(self::COMMITTEE.' as committee_name, '.self::NUMBER." as meeting_number, p.meeting_date, 'h-' || ".self::MEETING_KEY.' as key')
            ->selectRaw('count(*) as papers')
            ->selectRaw("count(*) filter (where a.current_status = 'approved') as approved")
            ->selectRaw("count(*) filter (where a.current_status = 'rejected') as rejected")
            ->selectRaw("count(*) filter (where a.current_status = 'returned_for_amendment') as returned")
            ->selectRaw("count(*) filter (where a.current_status not in ('approved', 'rejected', 'returned_for_amendment', 'withdrawn', 'closed')) as in_process")
            ->groupByRaw(self::COMMITTEE.', '.self::NUMBER.', p.meeting_date')
            ->orderByDesc('p.meeting_date')->orderByRaw(self::NUMBER.' DESC');
        if ($year !== null) {
            $query->whereRaw('extract(year from p.meeting_date) = ?', [$year]);
        }
        if (filled($committee)) {
            $query->where('p.committee_name', $committee);
        }

        return $query;
    }

    /**
     * Meetings in the iNDECS OSC module with papers accepted onto the agenda. Draft meetings stay
     * inside the OSC module (OscAccess shows them only to managers), so they are never listed here.
     */
    public function native(?int $year, ?int $limit = null, bool $heldOnly = false): Collection
    {
        return $this->nativeQuery()
            ->when($year !== null, fn ($query) => $query->whereRaw("extract(year from scheduled_at at time zone 'Asia/Kuala_Lumpur') = ?", [$year]))
            ->when($heldOnly, fn ($query) => $query->where('scheduled_at', '<=', now()))
            ->with(['items' => fn ($items) => $items->where('status', self::ON_AGENDA)->with('application:id,current_status')])
            ->orderByDesc('scheduled_at')->when($limit !== null, fn ($query) => $query->limit($limit))->get()
            ->map(fn (Meeting $meeting) => (object) ['key' => 'm-'.$meeting->id, 'committee_name' => $this->meetingTypeLabel($meeting),
                'meeting_number' => $meeting->number, 'meeting_date' => $meeting->scheduled_at, ...$this->statusCounts($meeting->items->pluck('application.current_status'))]);
    }

    /** The latest meetings already held, from both sources. */
    public function latestMeetings(int $limit): Collection
    {
        $history = $this->historyQuery(null, null)->where('p.meeting_date', '<=', now('Asia/Kuala_Lumpur')->toDateString())->limit($limit)->get();

        return $this->native(null, $limit, true)->concat($history)
            ->sortByDesc(fn ($meeting) => \Illuminate\Support\Carbon::parse($meeting->meeting_date)->timezone('Asia/Kuala_Lumpur')->format('Y-m-d'))
            ->take($limit)->values();
    }

    /** @return array{meeting: object, papers: Collection}|null */
    public function meeting(string $key): ?array
    {
        if (str_starts_with($key, 'm-')) {
            $meeting = $this->nativeQuery()->with(['items' => fn ($items) => $items->where('status', self::ON_AGENDA)
                ->with(['application.pkm:application_id,permission_category'])])->find(substr($key, 2));
            if ($meeting === null) {
                return null;
            }
            $papers = $meeting->items->map(fn ($item) => (object) ['application' => $item->application, 'department_id' => $item->department_id,
                'title' => $item->title, 'reference' => $item->reference ?? $item->application?->application_reference, 'type' => $item->application_type_id ?? $item->standalone_type]);

            return ['meeting' => (object) ['committee_name' => $this->meetingTypeLabel($meeting), 'meeting_number' => $meeting->number,
                'meeting_date' => $meeting->scheduled_at, 'venue' => $meeting->venue], 'papers' => $papers];
        }
        if (! preg_match('/^h-([0-9a-f]{32})$/', $key, $match)) {
            return null;
        }
        $ids = $this->historyBase()->whereRaw(self::MEETING_KEY.' = ?', [$match[1]])->pluck('a.id');
        if ($ids->isEmpty()) {
            return null;
        }
        $applications = Application::query()->whereIn('id', $ids)->with('pkm')->orderBy('application_reference')->get();
        $first = $applications->first()->pkm;

        return ['meeting' => (object) ['committee_name' => $first?->committee_name, 'meeting_number' => $first?->meeting_number,
            'meeting_date' => $first?->meeting_date, 'venue' => null],
            'papers' => $applications->map(fn (Application $application) => (object) ['application' => $application, 'department_id' => 'JPBD',
                'title' => $application->title, 'reference' => $application->base_file_reference ?: $application->application_reference, 'type' => 'PKM'])];
    }

    public function committees(): Collection
    {
        return DB::table('perancang.app_pkm_applications')->whereNotNull('meeting_date')->whereNotNull('committee_name')
            ->distinct()->orderBy('committee_name')->pluck('committee_name');
    }

    public function years(): Collection
    {
        return DB::table('perancang.app_pkm_applications')->whereNotNull('meeting_date')
            ->selectRaw('distinct extract(year from meeting_date)::int as year')->orderByDesc('year')->pluck('year');
    }

    private function pkm(User $user): Builder
    {
        return Application::query()->where('application_type_id', 'PKM')->where('responsible_department_id', 'JPBD')
            ->visibleTo($user)->withoutTechnicalDuplicates();
    }

    private function inProcessQuery(User $user): Builder
    {
        return $this->pkm($user)->whereNotIn('current_status', self::DECIDED);
    }

    private function nativeQuery(): Builder
    {
        return Meeting::query()->where('status', '!=', 'draft');
    }

    private function historyBase(): QueryBuilder
    {
        return DB::table('perancang.app_pkm_applications as p')->join('core.applications as a', 'a.id', '=', 'p.application_id')
            ->where('a.application_type_id', 'PKM')->whereNull('a.canonical_application_id')->whereNotNull('p.meeting_date');
    }

    /** @return array{papers: int, approved: int, rejected: int, returned: int, in_process: int} */
    private function statusCounts(Collection $statuses): array
    {
        $values = $statuses->map(fn ($status) => $status instanceof ApplicationStatus ? $status->value : (string) $status);

        return ['papers' => $values->count(), 'approved' => $values->filter(fn ($s) => $s === 'approved')->count(),
            'rejected' => $values->filter(fn ($s) => $s === 'rejected')->count(),
            'returned' => $values->filter(fn ($s) => $s === 'returned_for_amendment')->count(),
            'in_process' => $values->reject(fn ($s) => in_array($s, ['approved', 'rejected', 'returned_for_amendment', 'withdrawn', 'closed', ''], true))->count()];
    }

    private function meetingTypeLabel(Meeting $meeting): string
    {
        $type = $meeting->meeting_type instanceof \BackedEnum ? $meeting->meeting_type->value : (string) $meeting->meeting_type;

        return $type === 'jawatankuasa_osc' ? 'Mesyuarat Jawatankuasa OSC (iNDECS)' : 'Mesyuarat '.str_replace('_', ' ', $type).' (iNDECS)';
    }

}
