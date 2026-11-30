@extends('layouts.app')

@section('title', 'Rujukan jabatan')

@section('content')
    <div class="page-heading">
        <span class="eyebrow">{{ $isAdmin ? 'Semua jabatan' : ($departments[auth()->user()->department_id] ?? '') }}</span>
        <h1>Rujukan jabatan</h1>
        <p>Permohonan jabatan lain yang memerlukan ulasan jabatan anda. Ambil rujukan, semak ringkasan dan rekodkan jawapan.</p>
    </div>

    <section class="content-card">
        <form method="GET" action="{{ route('referrals.index') }}" class="filter-bar osc-filter-bar">
            <label><span class="sr-only">Status</span>
                <select name="status">
                    @foreach ($filters as $key => $label)<option value="{{ $key }}" @selected($filter === $key)>{{ $label }}</option>@endforeach
                </select>
            </label>
            <label><span class="sr-only">Daripada jabatan</span>
                <select name="dari">
                    <option value="">Daripada semua jabatan</option>
                    @foreach ($departments as $id => $label)<option value="{{ $id }}" @selected($from === $id)>{{ $label }}</option>@endforeach
                </select>
            </label>
            @if ($isAdmin)
                <label><span class="sr-only">Kepada jabatan</span>
                    <select name="jabatan">
                        <option value="">Kepada semua jabatan</option>
                        @foreach ($departments as $id => $label)<option value="{{ $id }}" @selected($department === $id)>{{ $label }}</option>@endforeach
                    </select>
                </label>
            @endif
            <button type="submit" class="button button-secondary">Tapis</button>
        </form>

        <p class="muted">{{ number_format($referrals->total()) }} rujukan</p>

        @if ($referrals->isEmpty())
            <div class="empty-state compact"><x-icon name="messages-square" /><p>Tiada rujukan dalam senarai ini.</p></div>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Diterima</th><th>Permohonan</th><th>Daripada</th>@if ($isAdmin)<th>Kepada</th>@endif<th>Perkara</th><th>Jawapan sebelum</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($referrals as $referral)
                            <tr>
                                <td>{{ $referral->created_at->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') }}</td>
                                <td>
                                    <a href="{{ route('referrals.show', $referral) }}"><strong>{{ $referral->application->base_file_reference ?: $referral->application->application_reference }}</strong></a>
                                    <small class="muted block">{{ $referral->application->title }}</small>
                                    @if ($referral->trigger === 'detection')<small class="referral-detected">Dikesan: {{ implode(', ', $referral->matched_terms ?? []) }}</small>@endif
                                </td>
                                <td>{{ $referral->fromDepartment?->name }}<small class="muted block">{{ $referral->requester?->name }}</small></td>
                                @if ($isAdmin)<td>{{ $referral->toDepartment?->name }}</td>@endif
                                <td>{{ \Illuminate\Support\Str::limit($referral->reason, 120) }}</td>
                                <td @class(['timer-overdue' => $referral->isOverdue()])>{{ $referral->reply_by?->format('d/m/Y') ?? '—' }}</td>
                                <td>
                                    {{ $referral->statusLabel() }}
                                    @if ($referral->taker && $referral->status === 'diambil')<small class="muted block">{{ $referral->taker->name }}</small>@endif
                                    @if ($referral->positionLabel())<small class="muted block">{{ $referral->positionLabel() }}</small>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $referrals->links() }}
        @endif
    </section>
@endsection
