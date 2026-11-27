@extends('layouts.app')
@section('title', 'Permohonan Kejuruteraan')
@section('content')
<div class="page-heading heading-with-action">
    <div>
        <span class="eyebrow">iNDECS Engineering · Jabatan Kejuruteraan</span>
        <h1>Permohonan Kejuruteraan</h1>
        <p>PKT, PKP dan LJUP dalam skop akses anda. Skor AIRS bagi LJUP adalah panduan sahaja.</p>
    </div>
    @if (app(\App\Services\Kejuruteraan\EngineeringApplicationAccess::class)->types(auth()->user(), 'register') !== [])
        <a class="button button-primary" href="{{ route('kejuruteraan.create') }}"><x-icon name="plus" />Daftar permohonan</a>
    @endif
</div>

@if (isset($metrics, $types))
<div class="metric-grid">
    @foreach (['total' => 'Jumlah permohonan', 'approved' => 'Diluluskan', 'in_review' => 'Dalam semakan'] as $key => $label)
        <article class="metric-card"><div><span>{{ $label }}</span><strong>{{ number_format($metrics[$key] ?? 0) }}</strong><small>Dalam skop akses anda</small></div></article>
    @endforeach
    <article class="metric-card"><div><span>Jenis permohonan</span><strong>{{ $types->count() }}</strong><small>{{ $types->join(' · ') }}</small></div></article>
</div>
@endif

<section class="content-card">
    @include('partials.application-excel-download', ['department' => 'kejuruteraan'])
    <div class="card-heading"><h2>Senarai permohonan</h2><span class="muted">{{ number_format($applications->total()) }} rekod</span></div>

    <form method="GET" action="{{ route('kejuruteraan.index') }}" class="filter-bar">
        <label class="search-field"><span class="sr-only">Cari rujukan, OSC, pemohon, lot atau tajuk</span><input type="search" name="search" value="{{ $filters['search'] ?? '' }}" placeholder="Cari rujukan, OSC, pemohon, lot atau tajuk" maxlength="255"></label>
        @if (isset($types) && $types->isNotEmpty())
            <label><span class="sr-only">Jenis permohonan</span><select name="type"><option value="">Semua jenis</option>@foreach ($types as $type)<option value="{{ $type }}" @selected(($filters['type'] ?? '') === $type)>{{ $type }}</option>@endforeach</select></label>
        @endif
        <label><span class="sr-only">Status</span><select name="status"><option value="">Semua status</option>@foreach (\App\Enums\ApplicationStatus::cases() as $status)<option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $status->label() }}</option>@endforeach</select></label>
        <label><span class="sr-only">Status sempadan</span><select name="boundary_status"><option value="">Semua sempadan</option>@foreach ($boundaryStatusOptions ?? [] as $bKey => $bLabel)<option value="{{ $bKey }}" @selected(($filters['boundary_status'] ?? '') === $bKey)>{{ $bLabel }}</option>@endforeach</select></label>
        <button type="submit" class="button button-secondary">Tapis</button>
        <a href="{{ route('kejuruteraan.index') }}" class="button button-ghost">Kosongkan</a>
    </form>

    @if ($applications->isEmpty())
        <div class="empty-state compact"><h2>Tiada permohonan</h2><p>Permohonan dalam skop akses anda akan dipaparkan di sini.</p></div>
    @else
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Rujukan Fail Induk / iNDECS</th><th>Cadangan</th><th>Jenis</th><th>Daerah</th><th>Sempadan</th><th>Peringkat</th><th>Status</th><th>Semakan AIRS</th></tr></thead>
            <tbody>
            @foreach ($applications as $application)
                @php($journey = $journeys->get($application->id))
                @php($primarySite = $application->sites->first())
                <tr>
                    <td>
                        <x-application-reference :application="$application" :url="route('kejuruteraan.show', $application)" />
                    </td>
                    <td>
                        <strong class="table-title">{{ $application->title }}</strong>
                        <small>{{ $application->submission_date?->format('d/m/Y') }}</small>
                    </td>
                    <td>{{ $application->application_type_id }}</td>
                    <td>{{ $primarySite?->district ?? '—' }}</td>
                    <td>@if ($primarySite)<span class="status-badge status-{{ $primarySite->boundaryStatusTone() }}">{{ $primarySite->boundaryStatusLabel() }}</span>@else<span class="muted">—</span>@endif</td>
                    <td>{{ $application->current_stage->label() }}</td>
                    <td><span class="status-badge status-{{ $application->current_status->value }}">{{ $application->current_status->label() }}</span></td>
                    <td>{{ $application->application_type_id === 'LJUP' ? ($journey?->state->label() ?? 'Tiada semakan berbayar') : '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @if ($applications->hasPages())
            <nav class="pagination" aria-label="Halaman permohonan">
                @if ($applications->previousPageUrl())
                    <a class="button button-ghost" href="{{ $applications->previousPageUrl() }}" rel="prev">Sebelumnya</a>
                @endif
                <span>Halaman {{ $applications->currentPage() }} / {{ $applications->lastPage() }}</span>
                @if ($applications->nextPageUrl())
                    <a class="button button-ghost" href="{{ $applications->nextPageUrl() }}" rel="next">Seterusnya</a>
                @endif
            </nav>
        @endif
    @endif
</section>
@endsection
