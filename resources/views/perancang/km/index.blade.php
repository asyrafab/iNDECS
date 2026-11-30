@extends('layouts.app')

@section('title', 'Tempoh sah KM · Perancang')

@section('content')
    <div class="page-heading">
        <a href="{{ route('perancang.dashboard') }}" class="back-link"><x-icon name="arrow-left" /> Kembali ke dashboard</a>
        <span class="eyebrow">iNDECS Planning · Jabatan Perancang Bandar</span>
        <h1>Tempoh sah KM</h1>
        <p>KM yang mempunyai rekod tempoh sah: 1 tahun dari tarikh dikeluarkan, sehingga 4 perlanjutan (5 tahun keseluruhan), atau kekal selepas Borang B.</p>
    </div>

    <section class="content-card">
        <form method="GET" action="{{ route('perancang.km.index') }}" class="filter-bar osc-filter-bar">
            <label><span class="sr-only">Status KM</span>
                <select name="state">
                    <option value="">Semua status</option>
                    @foreach (collect(\App\Services\Perancang\KmValidityService::STATES)->except('tiada') as $key => $label)<option value="{{ $key }}" @selected($state === $key)>{{ $label }}</option>@endforeach
                </select>
            </label>
            <button type="submit" class="button button-secondary">Tapis</button>
        </form>

        <p class="muted">{{ number_format($applications->total()) }} KM</p>
        @if ($applications->isEmpty())
            <div class="empty-state compact"><p>Tiada KM untuk tapisan ini.</p></div>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>No. fail</th><th>Tajuk</th><th>KM dikeluarkan</th><th>Sah sehingga</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($applications as $application)
                            @php($rowState = $validity->state($application->pkm))
                            <tr>
                                <td><a class="reference-link" href="{{ route('perancang.show', $application) }}#tempoh-km">{{ $application->base_file_reference ?: $application->application_reference }}</a></td>
                                <td>{{ $application->title }}</td>
                                <td>{{ $application->pkm?->km_issued_on?->format('d/m/Y') ?? '—' }}</td>
                                <td>{{ $rowState === 'kekal' ? 'Kekal' : ($application->pkm?->approval_valid_until?->format('d/m/Y') ?? '—') }}</td>
                                <td><span @class(['km-state', 'km-state-'.$rowState])>{{ $validity->stateLabel($rowState) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $applications->links() }}
        @endif
    </section>
@endsection
