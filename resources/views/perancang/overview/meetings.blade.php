@extends('layouts.app')

@section('title', 'Mesyuarat OSC · Perancang')

@section('content')
    <div class="page-heading">
        <a href="{{ route('perancang.dashboard') }}" class="back-link"><x-icon name="arrow-left" /> Kembali ke dashboard</a>
        <span class="eyebrow">iNDECS Planning · Jabatan Perancang Bandar</span>
        <h1>Mesyuarat OSC</h1>
        <p>Setiap mesyuarat dengan kertas yang dibentangkan dan status semasa permohonan. Rekod terdahulu datang daripada maklumat mesyuarat pada rekod PKM; mesyuarat dalam iNDECS memaparkan kertas semua jabatan yang diterima ke dalam agenda.</p>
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

        @if ($native->isNotEmpty())
            <h2 class="subsection-title">Mesyuarat dalam iNDECS</h2>
            @include('perancang.overview.meeting-rows', ['rows' => $native])
            <h2 class="subsection-title">Rekod mesyuarat terdahulu</h2>
        @endif
        @if ($history->isEmpty())
            <div class="empty-state compact"><p>Tiada rekod mesyuarat terdahulu untuk tapisan ini.</p></div>
        @else
            <p class="muted">{{ number_format($history->total()) }} mesyuarat terdahulu</p>
            @include('perancang.overview.meeting-rows', ['rows' => $history->getCollection()])
            {{ $history->links() }}
        @endif
    </section>
@endsection
