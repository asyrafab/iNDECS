{{-- KEJ-001: official decision letters issued for this application (issued letters only).
     PRC-001 Part 2: the holding party (the PSP) downloads and releases; the other party sees the status until release. --}}
@if ($letters->isNotEmpty())
@php
    $outputAccess = app(\App\Services\Portal\DraftAccess::class);
    $me = auth()->user();
    $holds = $outputAccess->holdsOutputs($me, $draft);
    $holdingId = $outputAccess->holdingCompanyId($draft);
    $otherId = $outputAccess->otherPartyId($draft);
    $outputNames = \App\Models\Company::query()->whereIn('id', array_filter([$holdingId, $otherId]))->pluck('name', 'id');
    $releases = $otherId === null ? collect()
        : \App\Models\OutputRelease::query()->whereIn('issued_letter_id', $letters->modelKeys())->where('released_to_company_id', $otherId)->get()->keyBy('issued_letter_id');
@endphp
<section class="form-card" id="surat-keputusan" aria-labelledby="surat-keputusan-title">
    <div class="form-section-heading"><div><h2 id="surat-keputusan-title">Surat keputusan</h2>
        <p>Fail PDF yang ditandatangani secara digital ialah salinan rasmi. Jangan simpan semula, mampat atau gabung fail ini. Pihak lain boleh mengesahkan dokumen melalui kod pengesahan atau kod QR.</p></div></div>
    <ul class="plain-list">
        @foreach ($letters as $letter)
            @php($mayDownload = $outputAccess->canDownloadOutput($me, $draft, $letter))
            <li class="panel-stack">
                <div><strong>{{ $letter->reference_no }}</strong> ·
                    <span class="status-badge {{ $letter->status === 'active' ? 'status-approved' : 'status-pending' }}">{{ $letter->statusLabel() }}</span>
                    · {{ $letter->issued_at?->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') }}</div>
                @unless ($mayDownload)
                    <p>Kelulusan telah dikeluarkan — dipegang oleh {{ $outputNames[$holdingId] ?? 'syarikat pendaftar' }}. Fail akan tersedia di sini selepas dilepaskan kepada syarikat anda. Salinan diperakui boleh diperoleh di kaunter MBSP.</p>
                @endunless
                <div>
                    @if ($mayDownload)
                        <a class="button button-primary button-small" href="{{ route('portal.letters.download', [$draft, $letter]) }}"><x-icon name="download" />Muat turun surat</a>
                    @endif
                    <a class="button button-ghost button-small" href="{{ route('verify.show', $letter->verification_code) }}">Halaman pengesahan</a>
                </div>
                @php($plans = $letter->documents->where('kind', 'approved_plan')->whereNotNull('signed_sha256'))
                @if ($mayDownload && $plans->isNotEmpty())
                    <ul class="plain-list">
                        @foreach ($plans as $plan)
                            <li><a href="{{ route('portal.letters.download', [$draft, $letter, $plan->id]) }}">{{ $plan->file_name }}</a> · pelan bertandatangan digital</li>
                        @endforeach
                    </ul>
                @endif
                @if ($holds && $otherId !== null)
                    @if ($release = $releases->get($letter->id))
                        <p>Dilepaskan kepada {{ $outputNames[$otherId] ?? '' }} pada {{ $release->released_at->timezone('Asia/Kuala_Lumpur')->format('d/m/Y H:i') }}.</p>
                    @else
                        <form method="POST" action="{{ route('portal.letters.release', [$draft, $letter]) }}" class="inline-form">@csrf
                            <button class="button button-secondary button-small" type="submit">Lepaskan kepada {{ $outputNames[$otherId] ?? '' }}</button>
                        </form>
                        <p class="precheck-note">Pelepasan adalah muktamad. {{ $outputNames[$otherId] ?? '' }} akan dimaklumkan dan boleh memuat turun surat serta pelan bertandatangan.</p>
                    @endif
                @endif
            </li>
        @endforeach
    </ul>
</section>
@endif
