<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Services\Portal\CompanyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** PRC-001: MBSP's register of portal companies (system administrators only). */
final class CompanyRegisterController extends Controller
{
    public function __construct(private readonly CompanyService $companies) {}

    public function index(Request $request): View
    {
        $this->authorizeStaff($request);
        $search = trim((string) $request->query('q', ''));
        $companies = Company::query()
            ->when(in_array($request->query('type'), array_keys(Company::TYPE_LABELS), true), fn ($q) => $q->where('type', $request->query('type')))
            ->when(in_array($request->query('status'), array_keys(Company::STATUS_LABELS), true), fn ($q) => $q->where('status', $request->query('status')))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%')
                ->orWhere('ssm_number', 'like', Company::normaliseSsm($search).'%')))
            ->withCount(['members as active_members_count' => fn ($q) => $q->where('status', 'active')])
            ->with(['activeAdmins.user:id,name'])
            ->orderBy('name')->paginate(25)->withQueryString();

        return view('admin.companies.index', ['companies' => $companies, 'search' => $search]);
    }

    public function show(Request $request, string $company): View
    {
        $this->authorizeStaff($request);
        $record = Company::query()->findOrFail($company);

        return view('admin.companies.show', ['company' => $record,
            'members' => CompanyMember::query()->with('user:id,name,email')->where('company_id', $record->id)
                ->whereIn('status', ['pending', 'active'])->orderByRaw("role = 'admin' desc")->orderBy('id')->get()]);
    }

    public function suspend(Request $request, string $company): RedirectResponse
    {
        $this->companies->suspend($request->user(), $company, (string) $request->input('reason', ''));

        return $this->back($company, 'Syarikat digantung. Ahli tidak lagi boleh membuka draf syarikat.');
    }

    public function reactivate(Request $request, string $company): RedirectResponse
    {
        $this->companies->reactivate($request->user(), $company);

        return $this->back($company, 'Syarikat diaktifkan semula.');
    }

    public function transfer(Request $request, string $company): RedirectResponse
    {
        $this->companies->transferAdmin($request->user(), $company, (int) $request->input('user_id'), $request->boolean('demote_others'));

        return $this->back($company, 'Pentadbir syarikat dikemas kini.');
    }

    private function authorizeStaff(Request $request): void
    {
        abort_unless($request->user()->role === 'system_admin', 403);
    }

    private function back(string $company, string $status): RedirectResponse
    {
        return redirect()->route('admin.companies.show', $company)->with('status', $status);
    }
}
