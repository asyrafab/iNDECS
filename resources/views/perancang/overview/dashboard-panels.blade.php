{{-- Workshop PRC-005: Perancang dashboard panels. --}}
<div class="department-dashboard-grid prc-dashboard">
    <div class="panel-stack">
        <section class="content-card">
            <div class="card-heading"><div><span class="eyebrow">Jenis permohonan</span><h2>Mengikut Kategori KM</h2></div></div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Kategori KM</th><th class="numeric">Dalam proses</th><th class="numeric">Lulus</th><th class="numeric">Tolak</th><th class="numeric">Lain-lain</th><th class="numeric">Jumlah</th></tr></thead>
                    <tbody>
                        @forelse ($perancang['categories'] as $row)
                            @php($filter = $row['category'] === 'Tiada kategori' ? [] : ['category' => $row['category']])
                            <tr>
                                <td>@if ($filter)<a href="{{ route('perancang.index', $filter) }}">{{ $row['category'] }}</a>@else{{ $row['category'] }}@endif</td>
                                <td class="numeric">@if ($filter && $row['in_process'] > 0)<a href="{{ route('perancang.in-process', $filter) }}">{{ number_format($row['in_process']) }}</a>@else{{ number_format($row['in_process']) }}@endif</td>
                                <td class="numeric">{{ number_format($row['approved']) }}</td>
                                <td class="numeric">{{ number_format($row['rejected']) }}</td>
                                <td class="numeric">{{ number_format($row['other']) }}</td>
                                <td class="numeric"><strong>{{ number_format($row['total']) }}</strong></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="muted">Tiada permohonan dalam skop anda.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
        <section class="content-card">
            <div class="card-heading"><div><span class="eyebrow">Mesyuarat OSC</span><h2>Mesyuarat terkini</h2></div><a class="text-link" href="{{ route('perancang.meetings.index') }}">Semua mesyuarat</a></div>
            @if ($perancang['meetings']->isEmpty())
                <p class="muted">Tiada rekod mesyuarat.</p>
            @else
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th>Tarikh</th><th>Bil.</th><th class="numeric">Kertas</th><th class="numeric">Lulus</th><th class="numeric">Tolak</th><th class="numeric">Dalam proses</th></tr></thead>
                        <tbody>
                            @foreach ($perancang['meetings'] as $meeting)
                                <tr>
                                    <td>{{ \Illuminate\Support\Carbon::parse($meeting->meeting_date)->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') }}</td>
                                    <td><a href="{{ route('perancang.meetings.show', $meeting->key) }}">{{ $meeting->meeting_number ?: '—' }}</a><small class="muted block">{{ $meeting->committee_name }}</small></td>
                                    <td class="numeric">{{ number_format($meeting->papers) }}</td>
                                    <td class="numeric">{{ number_format($meeting->approved) }}</td>
                                    <td class="numeric">{{ number_format($meeting->rejected) }}</td>
                                    <td class="numeric">{{ number_format($meeting->in_process) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>
    <div class="panel-stack">
        @if ($perancang['amendments']->isNotEmpty())
            <section class="content-card">
                <div class="card-heading"><div><span class="eyebrow">Tindakan susulan mesyuarat</span><h2>Syarat Borang J</h2></div></div>
                <ul class="km-expiring">
                    @foreach ($perancang['amendments'] as $row)
                        <li><a class="reference-link" href="{{ route('perancang.show', $row->application_id) }}#borang-j">{{ $row->base_file_reference ?: $row->application_reference }}</a><span>{{ \App\Services\Perancang\BorangJ\FollowupService::STATE_LABELS[$row->state] ?? $row->state }} · {{ \Illuminate\Support\Carbon::parse($row->deadline_on)->format('d/m/Y') }}</span></li>
                    @endforeach
                </ul>
            </section>
        @endif
        <section class="content-card">
            <div class="card-heading"><div><span class="eyebrow">Tempoh sah KM</span><h2>KM akan tamat dalam 90 hari</h2></div><a class="text-link" href="{{ route('perancang.km.index', ['state' => 'akan_tamat']) }}">Semua ({{ number_format($perancang['expiring']->total()) }})</a></div>
            @if ($perancang['expiring']->isEmpty())
                <p class="muted">Tiada KM yang akan tamat dalam 90 hari.</p>
            @else
                <ul class="km-expiring">
                    @foreach ($perancang['expiring'] as $application)
                        <li><a class="reference-link" href="{{ route('perancang.show', $application) }}#tempoh-km">{{ $application->base_file_reference ?: $application->application_reference }}</a><span>{{ $application->pkm?->approval_valid_until?->format('d/m/Y') }}</span></li>
                    @endforeach
                </ul>
            @endif
        </section>
        <section class="content-card">
            <div class="card-heading"><div><span class="eyebrow">Status semasa</span><h2>Dalam proses mengikut peringkat</h2></div><a class="text-link" href="{{ route('perancang.in-process') }}">Senarai penuh</a></div>
            @if ($perancang['stages']->isEmpty())
                <p class="muted">Tiada permohonan dalam proses.</p>
            @else
                <dl class="detail-grid">
                    @foreach ($perancang['stages'] as $row)
                        <div><dt>{{ $row['label'] }}</dt><dd><a href="{{ route('perancang.in-process', ['stage' => $row['stage']]) }}">{{ number_format($row['count']) }}</a></dd></div>
                    @endforeach
                </dl>
            @endif
        </section>
    </div>
</div>
