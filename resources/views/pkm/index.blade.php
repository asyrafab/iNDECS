@extends('layouts.app')

@section('title', 'Permohonan PKM')

@section('content')
    <script src="{{ asset('js/table-columns.js') }}" defer></script>
    <div class="page-heading heading-with-action">
        <div>
            <span class="eyebrow">iNDECS Planning · Jabatan Perancang Bandar</span>
            <h1>Permohonan PKM</h1>
            <p>Daftar, cari dan jejak permohonan Kebenaran Merancang.</p>
        </div>
        @if (auth()->user()->canPerformPkm('perancang.pkm.register'))
        <a href="{{ route('perancang.create') }}" class="button button-primary"><x-icon name="plus" /> Daftar PKM</a>
        @endif
    </div>

    <section class="content-card">
    @include('partials.application-excel-download', ['department' => 'perancang'])
        <form method="GET" action="{{ route('perancang.index') }}" class="filter-bar">
            <label class="search-field">
                <span class="sr-only">Cari permohonan</span>
                <span class="search-icon"><x-icon name="search" /></span>
                <input type="search" name="search" value="{{ $search }}" placeholder="Cari rujukan, OSC atau tajuk…">
            </label>
            <label>
                <span class="sr-only">Tapis kategori KM</span>
                <select name="category">
                    <option value="">Semua kategori KM</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category }}" @selected($selectedCategory === $category)>{{ $category }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span class="sr-only">Tapis tahun</span>
                <select name="year">
                    <option value="">Semua tahun</option>
                    @foreach ($years as $year)
                        <option value="{{ $year }}" @selected((string) $selectedYear === (string) $year)>{{ $year }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span class="sr-only">Tapis status</span>
                <select name="status">
                    <option value="">Semua status</option>
                    @foreach ($statuses as $status)
                        <option value="{{ $status->value }}" @selected($selectedStatus === $status->value)>{{ $status->label() }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span class="sr-only">Tapis sempadan</span>
                <select name="boundary_status">
                    <option value="">Semua sempadan</option>
                    @foreach ($boundaryStatusOptions as $bKey => $bLabel)
                        <option value="{{ $bKey }}" @selected($selectedBoundaryStatus === $bKey)>{{ $bLabel }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span>Susun mengikut</span>
                <select name="sort">
                    @foreach ($sortOptions as $key => $label)
                        <option value="{{ $key }}" @selected($selectedSort === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span>Turutan</span>
                <select name="direction">
                    <option value="asc" @selected($selectedDirection === 'asc')>Menaik (A–Z / terawal)</option>
                    <option value="desc" @selected($selectedDirection === 'desc')>Menurun (Z–A / terkini)</option>
                </select>
            </label>
            <button class="button button-secondary" type="submit">Tapis / susun</button>
            @if ($search !== '' || $selectedStatus || $selectedCategory || $selectedYear !== null || $selectedBoundaryStatus)
                <a href="{{ route('perancang.index') }}" class="button button-ghost">Kosongkan</a>
            @endif
        </form>

        @if ($applications->isEmpty())
            <div class="empty-state compact">
                <span class="empty-icon"><x-icon name="search" /></span>
                <h3>Tiada permohonan ditemui</h3>
                <p>Cuba ubah carian atau daftar satu permohonan baharu.</p>
            </div>
        @else
            <div class="table-controls" data-table-controls="pkm-applications" hidden>
                <p class="muted" id="pkm-column-help">Seret tepi kanan tajuk lajur untuk ubah lebar. Gunakan kekunci anak panah apabila pemegang lajur difokuskan.</p>
                <button type="button" class="button button-ghost button-small" data-table-width-reset="pkm-applications">Set semula lebar</button>
            </div>
            <div class="table-wrap">
                <table class="data-table application-list-table" data-resizable-table="pkm-applications" aria-describedby="pkm-column-help">
                    <colgroup>
                        <col data-column="reference"><col data-column="title"><col data-column="land-use">
                        <col data-column="location"><col data-column="stage"><col data-column="status"><col data-column="action">
                    </colgroup>
                    <thead>
                        <tr>
                            <th>Rujukan Fail Induk / iNDECS</th>
                            <th>Cadangan pembangunan</th>
                            <th>Guna tanah</th>
                            <th>Lokasi</th>
                            <th>Peringkat</th>
                            <th>Status</th>
                            <th><span class="sr-only">Tindakan</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($applications as $application)
                            <tr>
                                <td>
                                    <x-application-reference :application="$application" :url="route('perancang.show', $application)" />
                                </td>
                                <td>
                                    <strong class="table-title">{{ $application->title }}</strong>
                                    <small>Diterima {{ $application->submission_date->format('d/m/Y') }}</small>
                                </td>
                                <td>
                                    {{ $application->pkm->proposed_land_use }}
                                    @if ($application->pkm->permission_category)
                                        <small>{{ $application->pkm->permission_category }}</small>
                                    @endif
                                </td>
                                <td>
                                    @php($primarySite = $application->sites->first())
                                    <strong>{{ $primarySite?->mukim ?? '—' }}</strong>
                                    @if ($primarySite?->longitude !== null && $primarySite?->latitude !== null)
                                        <small>{{ number_format((float) $primarySite->longitude, 6) }}, {{ number_format((float) $primarySite->latitude, 6) }}</small>
                                    @endif
                                    @if ($primarySite && $primarySite->boundary_status && $primarySite->boundary_status !== \App\Models\Site::BOUNDARY_STATUS_UNVERIFIED)
                                        <div><span class="status-badge status-{{ $primarySite->boundaryStatusTone() }}">{{ $primarySite->boundaryStatusLabel() }}</span></div>
                                    @endif
                                </td>
                                <td>{{ $application->current_stage->label() }}</td>
                                <td><span class="status-badge status-{{ $application->current_status->value }}">{{ $application->current_status->label() }}</span></td>
                                <td><a class="row-action" href="{{ route('perancang.show', $application) }}" aria-label="Buka {{ $application->fileReferenceLabel() }} · {{ $application->application_reference }}"><x-icon name="arrow-right" /></a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($applications->hasPages())
                <nav class="pagination" aria-label="Navigasi halaman">
                    @if ($applications->onFirstPage())
                        <span class="button button-ghost disabled"><x-icon name="arrow-left" /> Sebelumnya</span>
                    @else
                        <a class="button button-ghost" href="{{ $applications->previousPageUrl() }}"><x-icon name="arrow-left" /> Sebelumnya</a>
                    @endif
                    <span>Halaman {{ $applications->currentPage() }} daripada {{ $applications->lastPage() }}</span>
                    @if ($applications->hasMorePages())
                        <a class="button button-ghost" href="{{ $applications->nextPageUrl() }}">Seterusnya <x-icon name="arrow-right" /></a>
                    @else
                        <span class="button button-ghost disabled">Seterusnya <x-icon name="arrow-right" /></span>
                    @endif
                </nav>
            @endif
        @endif
    </section>
@endsection
