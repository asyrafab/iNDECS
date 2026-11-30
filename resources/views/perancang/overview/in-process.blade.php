@extends('layouts.app')

@section('title', 'Permohonan dalam proses · Perancang')

@section('content')
    <div class="page-heading">
        <a href="{{ route('perancang.dashboard') }}" class="back-link"><x-icon name="arrow-left" /> Kembali ke dashboard</a>
        <span class="eyebrow">iNDECS Planning · Jabatan Perancang Bandar</span>
        <h1>Permohonan dalam proses</h1>
        <p>PKM yang belum diputuskan (bukan lulus, tolak, ditarik balik atau selesai) dalam skop akses anda, disusun mengikut tarikh sasaran.</p>
    </div>

    <section class="content-card">
        <form method="GET" action="{{ route('perancang.in-process') }}" class="filter-bar osc-filter-bar">
            <label><span class="sr-only">Peringkat</span>
                <select name="stage">
                    <option value="">Semua peringkat</option>
                    @foreach ($stages as $row)<option value="{{ $row['stage'] }}" @selected($filters['stage'] === $row['stage'])>{{ $row['label'] }} ({{ number_format($row['count']) }})</option>@endforeach
                </select>
            </label>
            <label><span class="sr-only">Kategori KM</span>
                <select name="category">
                    <option value="">Semua Kategori KM</option>
                    @foreach ($categories as $option)<option value="{{ $option }}" @selected($filters['category'] === $option)>{{ $option }}</option>@endforeach
                </select>
            </label>
            <label><span class="sr-only">PIC</span>
                <select name="pic">
                    <option value="">Semua PIC</option>
                    @foreach ($pics as $id => $name)<option value="{{ $id }}" @selected($filters['pic'] === (int) $id)>{{ $name }}</option>@endforeach
                </select>
            </label>
            <label class="checkbox-field"><input type="checkbox" name="overdue" value="1" @checked($filters['overdue'])><span>Lewat sahaja</span></label>
            <button type="submit" class="button button-secondary">Tapis</button>
        </form>

        <p class="muted">{{ number_format($applications->total()) }} permohonan</p>

        @if ($applications->isEmpty())
            <div class="empty-state compact"><p>Tiada permohonan dalam proses untuk tapisan ini.</p></div>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Rujukan</th><th>Tajuk</th><th>Kategori KM</th><th>Peringkat</th><th>PIC</th><th>Tarikh sasaran</th><th>Rujukan jabatan</th></tr></thead>
                    <tbody>
                        @foreach ($applications as $application)
                            @php($timer = $progress[$application->id] ?? null)
                            @php($late = $application->due_date && $application->due_date->lt(now('Asia/Kuala_Lumpur')->startOfDay()))
                            <tr>
                                <td><a class="reference-link" href="{{ route('perancang.show', $application) }}">{{ $application->base_file_reference ?: $application->application_reference }}</a></td>
                                <td>{{ $application->title }}</td>
                                <td>{{ $application->pkm?->permission_category ?: '—' }}</td>
                                <td>{{ $application->current_stage?->label() }}</td>
                                <td>{{ $application->assignee?->name ?? '—' }}</td>
                                <td @class(['timer-overdue' => $late])>
                                    {{ $application->due_date?->format('d/m/Y') ?? '—' }}
                                    @if ($late)<small class="block">Lewat</small>@elseif ($timer)<small class="muted block">{{ $timer['left'] }} hari bekerja lagi</small>@endif
                                </td>
                                <td>{{ $application->open_referrals_count > 0 ? $application->open_referrals_count.' belum dijawab' : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $applications->links() }}
        @endif
    </section>
@endsection
