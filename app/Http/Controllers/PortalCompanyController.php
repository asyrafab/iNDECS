<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CompanyMember;
use App\Services\Portal\CompanyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** PRC-001: portal company page — register, join, and (for admins) approve and manage members. */
final class PortalCompanyController extends Controller
{
    public function __construct(private readonly CompanyService $companies) {}

    public function index(Request $request): View
    {
        $user = $this->user($request);
        $membership = CompanyMember::query()->with('company')->where('user_id', $user->id)
            ->whereIn('status', ['pending', 'active'])->first();
        $members = $membership?->status === 'active'
            ? CompanyMember::query()->with('user:id,name,email')->where('company_id', $membership->company_id)
                ->whereIn('status', ['pending', 'active'])->orderByRaw("status = 'pending' desc")->orderBy('id')->get()
            : collect();

        return view('public.company.index', ['membership' => $membership, 'members' => $members,
            'isAdmin' => $membership !== null && $membership->isAdmin() && $membership->company->isActive()]);
    }

    public function register(Request $request): RedirectResponse
    {
        $company = $this->companies->register($this->user($request), (string) $request->input('type', ''),
            (string) $request->input('name', ''), (string) $request->input('ssm_number', ''));

        return $this->back('Syarikat '.$company->name.' didaftarkan. Anda pentadbir syarikat ini.');
    }

    public function join(Request $request): RedirectResponse
    {
        $member = $this->companies->requestJoin($this->user($request), (string) $request->input('ssm_number', ''));

        return $this->back('Permohonan menyertai '.$member->company->name.' dihantar kepada pentadbir syarikat.');
    }

    public function approve(Request $request, int $member): RedirectResponse
    {
        $this->companies->approve($this->user($request), $member);

        return $this->back('Ahli diluluskan.');
    }

    public function reject(Request $request, int $member): RedirectResponse
    {
        $this->companies->reject($this->user($request), $member);

        return $this->back('Permohonan ditolak.');
    }

    public function remove(Request $request, int $member): RedirectResponse
    {
        $this->companies->remove($this->user($request), $member);

        return $this->back('Ahli dikeluarkan daripada syarikat.');
    }

    public function role(Request $request, int $member): RedirectResponse
    {
        $this->companies->setRole($this->user($request), $member, (string) $request->input('role', ''));

        return $this->back('Peranan ahli dikemas kini.');
    }

    public function leave(Request $request): RedirectResponse
    {
        $this->companies->leave($this->user($request));

        return $this->back('Anda telah keluar daripada syarikat.');
    }

    private function user(Request $request)
    {
        $user = $request->user();
        abort_unless($user->isPublicAccount() && $user->email_verified_at !== null, 403, 'Sahkan emel anda sebelum mendaftar atau menyertai syarikat.');

        return $user;
    }

    private function back(string $status): RedirectResponse
    {
        return redirect()->route('portal.company')->with('status', $status);
    }
}
