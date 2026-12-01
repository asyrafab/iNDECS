@extends('layouts.app')
@section('title', 'Daftar Syarikat')
@section('content')
<div class="page-heading">
    <div><span class="eyebrow">Portal awam · PRC-001</span><h1>Daftar Syarikat</h1><p>Syarikat yang berdaftar di portal iNDECS, beserta pentadbir mereka. Syarikat memilih sama ada mewakili PSP atau pemaju bagi setiap permohonan.</p></div>
</div>
<form method="GET" action="{{ route('admin.companies.index') }}" class="filter-bar">
    <label class="field"><span>Cari nama atau nombor SSM</span><input name="q" value="{{ $search }}" maxlength="100"></label>
    <label class="field"><span>Status</span><select name="status"><option value="">Semua</option>
        @foreach (\App\Models\Company::STATUS_LABELS as $value => $label)<option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>@endforeach
    </select></label>
    <button class="button button-secondary">Tapis</button>
</form>
@if ($companies->isEmpty())
    <div class="empty-state compact"><h2>Tiada syarikat</h2><p>Syarikat yang didaftarkan di portal akan dipaparkan di sini.</p></div>
@else
    <div class="table-wrap"><table class="data-table">
        <thead><tr><th>Syarikat</th><th>Nombor SSM</th><th>Pentadbir</th><th>Ahli aktif</th><th>Status</th></tr></thead>
        <tbody>
        @foreach ($companies as $company)
            <tr>
                <td><a href="{{ route('admin.companies.show', $company) }}">{{ $company->name }}</a></td>
                <td>{{ $company->ssm_number }}</td>
                <td>{{ $company->activeAdmins->map(fn ($m) => $m->user?->name)->filter()->join(', ') }}</td>
                <td>{{ $company->active_members_count }}</td>
                <td><span class="status-badge {{ $company->status === 'active' ? 'status-compliant' : 'status-attention' }}">{{ \App\Models\Company::STATUS_LABELS[$company->status] ?? $company->status }}</span></td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    {{ $companies->links() }}
@endif
@endsection
