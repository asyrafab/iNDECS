@extends('layouts.app')
@section('title', $company->name)
@section('content')
@php($bag = $errors->getBag('company'))
<a href="{{ route('admin.companies.index') }}" class="back-link"><x-icon name="arrow-left" /> Kembali ke daftar</a>
<div class="page-heading">
    <div><span class="eyebrow">{{ $company->typeLabel() }} · SSM {{ $company->ssm_number }}</span><h1>{{ $company->name }}</h1></div>
</div>
@if (session('status'))<div class="alert alert-success" role="status">{{ session('status') }}</div>@endif
@if ($bag->any())<div class="alert alert-error" role="alert">{{ $bag->first() }}</div>@endif
<div class="panel-stack">
    <section class="content-card">
        <div class="card-heading"><h2>Status</h2><span class="status-badge {{ $company->status === 'active' ? 'status-compliant' : 'status-attention' }}">{{ \App\Models\Company::STATUS_LABELS[$company->status] ?? $company->status }}</span></div>
        @if ($company->status === 'active')
            <form method="POST" action="{{ route('admin.companies.suspend', $company) }}" class="panel-stack">
                @csrf
                <label class="field"><span>Sebab penggantungan</span><textarea name="reason" rows="2" maxlength="2000" required></textarea></label>
                <p class="muted">Ahli tidak lagi boleh membuka draf syarikat. Draf dan dokumen tidak dipadam.</p>
                <div><button class="button button-secondary">Gantung syarikat</button></div>
            </form>
        @else
            <form method="POST" action="{{ route('admin.companies.reactivate', $company) }}">@csrf<button class="button button-primary">Aktifkan semula</button></form>
        @endif
    </section>
    <section class="content-card">
        <div class="card-heading"><h2>Ahli</h2></div>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Nama</th><th>Emel</th><th>Peranan</th><th>Status</th></tr></thead>
            <tbody>
            @foreach ($members as $member)
                <tr><td>{{ $member->user?->name }}</td><td>{{ $member->user?->email }}</td>
                    <td>{{ $member->role === 'admin' ? 'Pentadbir' : 'Ahli' }}</td><td>{{ $member->status === 'active' ? 'Aktif' : 'Menunggu kelulusan' }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
        @php($active = $members->where('status', 'active'))
        @if ($active->isNotEmpty())
            <form method="POST" action="{{ route('admin.companies.transfer', $company) }}" class="panel-stack">
                @csrf
                <h3>Tukar pentadbir</h3>
                <p class="muted">Untuk pertikaian tentang siapa yang mengawal syarikat. Semak bukti daripada syarikat sebelum menukar.</p>
                <label class="field"><span>Jadikan pentadbir</span><select name="user_id" required>
                    @foreach ($active as $member)<option value="{{ $member->user_id }}">{{ $member->user?->name }} ({{ $member->user?->email }})</option>@endforeach
                </select></label>
                <label class="checkbox-field"><input type="checkbox" name="demote_others" value="1"><span>Turunkan pentadbir lain kepada ahli</span></label>
                <div><button class="button button-secondary">Simpan</button></div>
            </form>
        @endif
    </section>
</div>
@endsection
