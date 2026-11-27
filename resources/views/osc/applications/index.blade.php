@extends('layouts.app')

@section('title', 'Daftar permohonan OSC')

@section('content')
    <div class="page-heading">
        <span class="eyebrow">Unit OSC · Semua jabatan</span>
        <h1>Daftar permohonan OSC</h1>
        <p>Semua rekod permohonan pembangunan Perancang, Bangunan, Kejuruteraan dan Landskap untuk pemantauan dan rekod. Halaman ini baca sahaja.</p>
    </div>

    @if ($pendingCount > 0)
        <div class="alert alert-info osc-pending-alert" role="status">
            <x-icon name="circle-alert" />
            <div>
                <strong>{{ number_format($pendingCount) }} permohonan PKM menunggu pengaktifan selepas pra-rundingan.</strong>
                <a href="{{ route('osc.applications.index', ['queue' => 'pra-rundingan']) }}">Papar senarai Pra-rundingan</a>
            </div>
        </div>
    @endif

    <section class="content-card">
        @include('partials.application-excel-download', ['department' => 'osc', 'exportRoute' => 'osc.applications.export',
            'exportFilters' => \App\Http\Controllers\Osc\OscApplicationController::FILTERS])
        <form method="GET" action="{{ route('osc.applications.index') }}" class="filter-bar osc-filter-bar">
            <label class="search-field">
                <span class="sr-only">Cari permohonan</span>
                <span class="search-icon"><x-icon name="search" /></span>
                <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="Cari rujukan, no. fail, OSC atau tajuk…">
            </label>
            <label><span class="sr-only">Jabatan</span>
                <select name="department">
                    <option value="">Semua jabatan</option>
                    @foreach ($departments as $id => $label)<option value="{{ $id }}" @selected($filters['department'] === $id)>{{ $label }}</option>@endforeach
                </select>
            </label>
            <label><span class="sr-only">Jenis</span>
                <select name="type">
                    <option value="">Semua jenis</option>
                    @foreach ($types as $type)<option value="{{ $type }}" @selected($filters['type'] === $type)>{{ $type }}</option>@endforeach
                </select>
            </label>
            <label><span class="sr-only">Peringkat</span>
                <select name="stage">
                    <option value="">Semua peringkat</option>
                    @foreach (\App\Enums\ApplicationStage::cases() as $stage)<option value="{{ $stage->value }}" @selected($filters['stage'] === $stage->value)>{{ $stage->label() }}</option>@endforeach
                </select>
            </label>
            <label><span class="sr-only">Status</span>
                <select name="status">
                    <option value="">Semua status</option>
                    @foreach (\App\Enums\ApplicationStatus::cases() as $status)<option value="{{ $status->value }}" @selected($filters['status'] === $status->value)>{{ $status->label() }}</option>@endforeach
                </select>
            </label>
            <label><span class="sr-only">Daerah</span>
                <select name="district">
                    <option value="">Semua daerah</option>
                    @foreach ($districts as $district)<option value="{{ $district }}" @selected($filters['district'] === $district)>{{ $district }}</option>@endforeach
                </select>
            </label>
            <label><span class="sr-only">Tahun</span>
                <select name="year">
                    <option value="">Semua tahun</option>
                    @foreach ($years as $year)<option value="{{ $year }}" @selected($filters['year'] === (string) $year)>{{ $year }}</option>@endforeach
                </select>
            </label>
            <label><span class="sr-only">Senarai</span>
                <select name="queue">
                    <option value="">Semua rekod</option>
                    <option value="pra-rundingan" @selected($filters['queue'] === 'pra-rundingan')>Pra-rundingan sahaja</option>
                    <option value="lewat" @selected($filters['queue'] === 'lewat')>Melepasi tarikh sasaran</option>
                </select>
            </label>
            <button type="submit" class="button button-secondary">Tapis</button>
        </form>

        <p class="muted">{{ number_format($applications->total()) }} rekod</p>

        @if ($applications->isEmpty())
            <div class="empty-state compact">
                <span class="empty-icon"><x-icon name="search" /></span>
                <h3>Tiada permohonan ditemui</h3>
                <p>Cuba ubah carian atau penapis.</p>
            </div>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr><th>Rujukan / no. fail</th><th>Jabatan · jenis</th><th>Cadangan</th><th>Pemohon</th><th>Daerah</th><th>Peringkat · status</th><th>PIC</th><th>Sasaran</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($applications as $application)
                            @php $progress = $timer->progress($application); @endphp
                            <tr>
                                <td><a href="{{ route('osc.applications.show', $application) }}">{{ $application->application_reference }}</a><br><small class="muted">{{ $application->base_file_reference ?: ($application->external_reference ?: '—') }}</small></td>
                                <td>{{ $application->responsibleDepartment?->name ?? $application->responsible_department_id }}<br><small class="muted">{{ $application->application_type_id }}</small></td>
                                <td>{{ \Illuminate\Support\Str::limit($application->title, 140) }}</td>
                                <td>{{ $application->applicationParties->first()?->submitted_snapshot['name'] ?? '—' }}</td>
                                <td>{{ $application->sites->first()?->district ?? '—' }}</td>
                                <td>
                                    @if ($application->current_stage === \App\Enums\ApplicationStage::PreConsultation)
                                        <span class="phase-tag">Pra-rundingan</span>
                                    @else
                                        {{ $application->current_stage?->label() }}
                                    @endif
                                    <br><small class="muted">{{ $application->current_status?->label() }}</small>
                                </td>
                                <td>{{ $application->assignee?->name ?? '—' }}</td>
                                <td>
                                    @if ($progress)
                                        {{ $application->due_date->format('d/m/Y') }}<br>
                                        <small class="{{ $progress['overdue'] ? 'timer-overdue' : 'muted' }}">{{ $progress['overdue'] ? 'Lewat' : $progress['left'].' hari lagi' }}</small>
                                    @else
                                        {{ $application->due_date?->format('d/m/Y') ?? '—' }}
                                    @endif
                                </td>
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
