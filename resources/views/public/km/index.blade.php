@extends('layouts.portal')
@section('title', 'Kebenaran Merancang saya')
@section('content')
    <div class="page-heading"><div><span class="eyebrow">Jabatan Perancang Bandar</span><h1>Kebenaran Merancang saya</h1><p>Kebenaran Merancang yang dipautkan kepada akaun anda oleh pegawai Jabatan Perancang Bandar, dengan tempoh sahnya. Hubungi pegawai PIC jika KM anda tiada dalam senarai.</p></div></div>
    <section class="content-card">
        @if ($applications->isEmpty())
            <div class="empty-state compact"><p>Belum ada Kebenaran Merancang dipautkan kepada akaun anda.</p></div>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>No. fail</th><th>Cadangan</th><th>Sah sehingga</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($applications as $application)
                            @php($state = $validity->state($application->pkm))
                            <tr>
                                <td><a class="reference-link" href="{{ route('portal.km.show', $application) }}">{{ $application->base_file_reference ?: $application->application_reference }}</a></td>
                                <td>{{ $application->title }}</td>
                                <td>{{ $state === 'kekal' ? 'Kekal' : ($application->pkm?->approval_valid_until?->format('d/m/Y') ?? '—') }}</td>
                                <td><span @class(['km-state', 'km-state-'.$state])>{{ $validity->stateLabel($state) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
