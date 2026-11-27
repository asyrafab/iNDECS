@extends('layouts.app')

@section('title', 'Rekod luar MBSP')

@section('content')
    <div class="page-heading heading-with-action">
        <div>
            <span class="eyebrow">iNDECS Planning · Jabatan Perancang Bandar</span>
            <h1>Rekod luar MBSP</h1>
            <p>Rundingan Seksyen 20A dan Pengecualian Kebenaran Merancang yang tidak melalui permohonan MBSP. Rekod ini tidak masuk aliran kerja, SLA atau bayaran PKM.</p>
        </div>
        @if ($canRegister)
            <a href="{{ route('perancang.external.create') }}" class="button button-primary"><x-icon name="plus" /> Daftar rekod</a>
        @endif
    </div>

    <section class="content-card">
        <form method="GET" action="{{ route('perancang.external.index') }}" class="filter-bar">
            <label class="search-field">
                <span class="sr-only">Cari rekod</span>
                <span class="search-icon"><x-icon name="search" /></span>
                <input type="search" name="search" value="{{ $search }}" placeholder="Cari rujukan, tajuk, agensi atau lokasi…">
            </label>
            <label>
                <span class="sr-only">Tapis jenis rekod</span>
                <select name="kind">
                    <option value="">Semua jenis</option>
                    @foreach (\App\Models\ExternalPlanningRecord::KINDS as $value => $label)
                        <option value="{{ $value }}" @selected($kind === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="button button-secondary">Tapis</button>
        </form>

        @if ($records->isEmpty())
            <div class="empty-state compact">
                <span class="empty-icon"><x-icon name="archive" /></span>
                <h3>Tiada rekod ditemui</h3>
                <p>{{ $canRegister ? 'Daftar rekod Rundingan 20A atau Pengecualian PKM yang diterima.' : 'Belum ada rekod bagi tapisan ini.' }}</p>
            </div>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr><th>Jenis</th><th>No. rujukan</th><th>Tajuk</th><th>Pihak berkuasa / agensi</th><th>Tarikh keputusan</th><th>Lokasi</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($records as $record)
                            <tr>
                                <td>{{ $record->kindLabel() }}</td>
                                <td><a href="{{ route('perancang.external.show', $record) }}">{{ $record->reference }}</a></td>
                                <td>{{ $record->title }}</td>
                                <td>{{ $record->issuing_body ?: '—' }}</td>
                                <td>{{ $record->decision_date?->format('d/m/Y') ?? '—' }}</td>
                                <td>{{ collect([$record->location, $record->mukim])->filter()->implode(', ') ?: '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($records->hasPages())
                <nav class="pagination" aria-label="Navigasi halaman">
                    @if ($records->onFirstPage())
                        <span class="button button-ghost disabled"><x-icon name="arrow-left" /> Sebelumnya</span>
                    @else
                        <a class="button button-ghost" href="{{ $records->previousPageUrl() }}"><x-icon name="arrow-left" /> Sebelumnya</a>
                    @endif
                    <span>Halaman {{ $records->currentPage() }} daripada {{ $records->lastPage() }}</span>
                    @if ($records->hasMorePages())
                        <a class="button button-ghost" href="{{ $records->nextPageUrl() }}">Seterusnya <x-icon name="arrow-right" /></a>
                    @else
                        <span class="button button-ghost disabled">Seterusnya <x-icon name="arrow-right" /></span>
                    @endif
                </nav>
            @endif
        @endif
    </section>
@endsection
