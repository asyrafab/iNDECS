@extends('layouts.app')

@section('title', 'Mesyuarat OSC · Perancang')

@section('content')
    <div class="page-heading">
        <a href="{{ route('perancang.dashboard') }}" class="back-link"><x-icon name="arrow-left" /> Kembali ke dashboard</a>
        <span class="eyebrow">iNDECS Planning · Jabatan Perancang Bandar</span>
        <h1>Mesyuarat OSC</h1>
        <p>Setiap mesyuarat dengan kertas yang dibentangkan dan status semasa permohonan. Rekod sejarah datang daripada maklumat mesyuarat pada rekod PKM; mesyuarat dalam iNDECS memaparkan kertas semua jabatan.</p>
    </div>

    <section class="content-card">
        <form method="GET" action="{{ route('perancang.meetings.index') }}" class="filter-bar osc-filter-bar">
            <label><span class="sr-only">Tahun</span>
                <select name="year">
                    <option value="">Semua tahun</option>
                    @foreach ($years as $option)<option value="{{ $option }}" @selected($year === (int) $option)>{{ $option }}</option>@endforeach
                </select>
            </label>
            <label><span class="sr-only">Jawatankuasa</span>
                <select name="committee">
                    <option value="">Semua jawatankuasa</option>
                    @foreach ($committees as $option)<option value="{{ $option }}" @selected($committee === $option)>{{ $option }}</option>@endforeach
                </select>
            </label>
            <button type="submit" class="button button-secondary">Tapis</button>
        </form>

        @php($rows = $native->concat($history->getCollection()))
        @if ($rows->isEmpty())
            <div class="empty-state compact"><p>Tiada mesyuarat untuk tapisan ini.</p></div>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Tarikh</th><th>Mesyuarat</th><th>Bil.</th><th class="numeric">Kertas</th><th class="numeric">Lulus</th><th class="numeric">Tolak</th><th class="numeric">Pindaan</th><th class="numeric">Dalam proses</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td>{{ \Illuminate\Support\Carbon::parse($row->meeting_date)->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') }}</td>
                                <td><a href="{{ route('perancang.meetings.show', $row->key) }}">{{ $row->committee_name ?: 'Mesyuarat tanpa nama jawatankuasa' }}</a></td>
                                <td>{{ $row->meeting_number ?: '—' }}</td>
                                <td class="numeric">{{ number_format($row->papers) }}</td>
                                <td class="numeric">{{ number_format($row->approved) }}</td>
                                <td class="numeric">{{ number_format($row->rejected) }}</td>
                                <td class="numeric">{{ number_format($row->returned) }}</td>
                                <td class="numeric">{{ number_format($row->in_process) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $history->links() }}
        @endif
    </section>
@endsection
