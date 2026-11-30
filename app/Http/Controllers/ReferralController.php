<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\DepartmentReferral;
use App\Services\Referrals\DepartmentReferralService;
use App\Services\Referrals\ReferralDetector;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Workshop LSK-001 / LSK-002 (Wave 3): department referral inbox, replies, sending and the detection alert. */
class ReferralController extends Controller
{
    public const FILTERS = ['terbuka' => 'Belum dijawab', 'lewat' => 'Lewat tarikh', 'dijawab' => 'Dijawab', 'semua' => 'Semua'];

    public function __construct(private readonly DepartmentReferralService $referrals) {}

    public function index(Request $request): View
    {
        abort_unless($this->referrals->canRespond($request->user()), 403);
        $department = $request->user()->role === 'system_admin' ? $request->string('jabatan')->toString() ?: null : null;
        $filter = array_key_exists($request->string('status')->toString(), self::FILTERS) ? $request->string('status')->toString() : 'terbuka';
        $query = $this->referrals->inbox($request->user(), $department)->with(['application', 'fromDepartment', 'toDepartment', 'requester', 'taker']);
        match ($filter) {
            'terbuka' => $query->whereIn('status', DepartmentReferral::OPEN),
            'lewat' => $query->whereIn('status', DepartmentReferral::OPEN)->whereDate('reply_by', '<', now('Asia/Kuala_Lumpur')->toDateString()),
            'dijawab' => $query->where('status', 'dijawab'),
            default => null,
        };
        if (($from = $request->string('dari')->toString()) !== '' && in_array($from, DepartmentReferralService::DEPARTMENTS, true)) {
            $query->where('from_department_id', $from);
        }

        return view('referrals.index', [
            'referrals' => $query->orderByRaw("CASE WHEN status IN ('menunggu', 'diambil') THEN 0 ELSE 1 END")->orderBy('reply_by')->latest('created_at')->paginate(50)->withQueryString(),
            'filters' => self::FILTERS,
            'filter' => $filter,
            'departments' => $this->referrals->departments(),
            'isAdmin' => $request->user()->role === 'system_admin',
            'department' => $department,
            'from' => $from,
        ]);
    }

    public function show(Request $request, string $referral): View
    {
        $referral = $this->forResponder($request, $referral);
        $referral->load(['application.sites', 'application.lots', 'application.applicationParties.party', 'application.applicationType', 'application.pkm',
            'fromDepartment', 'toDepartment', 'requester', 'taker', 'replier']);

        return view('referrals.show', ['referral' => $referral, 'application' => $referral->application, 'positions' => DepartmentReferral::POSITIONS]);
    }

    public function take(Request $request, string $referral): RedirectResponse
    {
        $this->referrals->take($request->user(), $this->forResponder($request, $referral), $request->ip());

        return back()->with('success', 'Rujukan diambil untuk tindakan anda.');
    }

    public function reply(Request $request, string $referral): RedirectResponse
    {
        $this->referrals->reply($request->user(), $this->forResponder($request, $referral), $request->only(['position', 'comments']), $request->ip());

        return redirect()->route('referrals.index')->with('success', 'Jawapan rujukan direkodkan dan pegawai yang merujuk dimaklumkan.');
    }

    public function store(Request $request, Application $application): RedirectResponse
    {
        abort_unless($this->referrals->canSend($request->user(), $application), 403);
        $referral = $this->referrals->send($request->user(), $application, $request->only(['to_department_id', 'reason', 'reply_by', 'from_detection']), $request->ip());

        return back()->with('success', 'Permohonan dirujuk kepada '.($this->referrals->departments()[$referral->to_department_id] ?? $referral->to_department_id).'.');
    }

    public function withdraw(Request $request, DepartmentReferral $referral): RedirectResponse
    {
        abort_unless($this->referrals->canSend($request->user(), $referral->application), 403);
        $this->referrals->withdraw($request->user(), $referral, $request->ip());

        return back()->with('success', 'Rujukan ditarik balik.');
    }

    public function dismiss(Request $request, Application $application, ReferralDetector $detector): RedirectResponse
    {
        abort_unless($this->referrals->canSend($request->user(), $application), 403);
        if (! $detector->dismiss($request->user(), $application, $request->string('fingerprint')->toString() ?: null)) {
            return back()->with('error', 'Teks permohonan telah berubah sejak halaman dibuka. Semak amaran semula.');
        }

        return back()->with('success', 'Amaran rujukan Landskap diabaikan sehingga teks berkaitan berubah.');
    }

    private function forResponder(Request $request, string $id): DepartmentReferral
    {
        abort_unless($this->referrals->canRespond($request->user()), 403);

        return $this->referrals->inbox($request->user())->findOrFail($id);
    }
}
