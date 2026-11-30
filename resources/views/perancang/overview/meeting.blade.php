@extends('layouts.app')

@section('title', ($meeting->meeting_number ?: 'Mesyuarat').' · Mesyuarat OSC')

@section('content')
    @php
        $recordRoute = fn ($application) => match ($application->application_type_id) {
            'PKM' => 'perancang.show', 'PL' => 'landskap.show', 'LJUP', 'PKT', 'PKP' => 'kejuruteraan.show', default => 'bangunan.show',
        };
    @endphp
    <div class="page-heading">
        <a href="{{ route('perancang.meetings.index') }}" class="back-link"><x-icon name="arrow-left" /> Kembali ke Mesyuarat OSC</a>
        <span class="eyebrow">{{ $meeting->committee_name ?: 'Mesyuarat OSC' }}</span>
        <h1>{{ $meeting->meeting_number ? 'Bil. '.preg_replace('/^Bil\.\s*/i', '', $meeting->meeting_number) : 'Mesyuarat' }} · {{ $meeting->meeting_date ? \Illuminate\Support\Carbon::parse($meeting->meeting_date)->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') : '—' }}</h1>
        <p>{{ number_format($papers->count()) }} kertas dibentangkan{{ $meeting->venue ? ' · '.$meeting->venue : '' }}. Kertas yang anda tiada akses dipaparkan sebagai ringkasan sahaja.</p>
    </div>

    <section class="content-card">
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Jabatan</th><th>Rujukan</th><th>Tajuk</th><th>Kategori / jenis</th><th>Peringkat</th><th>Status</th></tr></thead>
                <tbody>
                    @foreach ($papers as $paper)
                        @php($application = $paper->application)
                        <tr>
                            <td>{{ $departments[$paper->department_id] ?? $paper->department_id }}</td>
                            <td>
                                @if ($canOpen($application))
                                    <a class="reference-link" href="{{ route($recordRoute($application), $application) }}">{{ $paper->reference ?: '—' }}</a>
                                @else
                                    {{ $paper->reference ?: '—' }}
                                @endif
                            </td>
                            <td>{{ $paper->title }}</td>
                            <td>{{ $application?->pkm?->permission_category ?: ($paper->type ?: '—') }}</td>
                            <td>{{ $application?->current_stage?->label() ?? '—' }}</td>
                            <td>{{ $application?->current_status?->label() ?? 'Tiada rekod permohonan' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endsection
