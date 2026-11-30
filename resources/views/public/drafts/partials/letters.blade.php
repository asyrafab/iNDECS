{{-- KEJ-001: official decision letters issued for this application (issued letters only). --}}
@if ($letters->isNotEmpty())
<section class="form-card" id="surat-keputusan" aria-labelledby="surat-keputusan-title">
    <div class="form-section-heading"><div><h2 id="surat-keputusan-title">Surat keputusan</h2>
        <p>Fail PDF yang ditandatangani secara digital ialah salinan rasmi. Jangan simpan semula, mampat atau gabung fail ini. Pihak lain boleh mengesahkan dokumen melalui kod pengesahan atau kod QR.</p></div></div>
    <ul class="plain-list">
        @foreach ($letters as $letter)
            <li class="panel-stack">
                <div><strong>{{ $letter->reference_no }}</strong> ·
                    <span class="status-badge {{ $letter->status === 'active' ? 'status-approved' : 'status-pending' }}">{{ $letter->statusLabel() }}</span>
                    · {{ $letter->issued_at?->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') }}</div>
                <div>
                    <a class="button button-primary button-small" href="{{ route('portal.letters.download', [$draft, $letter]) }}"><x-icon name="download" />Muat turun surat</a>
                    <a class="button button-ghost button-small" href="{{ route('verify.show', $letter->verification_code) }}">Halaman pengesahan</a>
                </div>
                @php($plans = $letter->documents->where('kind', 'approved_plan')->whereNotNull('signed_sha256'))
                @if ($plans->isNotEmpty())
                    <ul class="plain-list">
                        @foreach ($plans as $plan)
                            <li><a href="{{ route('portal.letters.download', [$draft, $letter, $plan->id]) }}">{{ $plan->file_name }}</a> · pelan bertandatangan digital</li>
                        @endforeach
                    </ul>
                @endif
            </li>
        @endforeach
    </ul>
</section>
@endif
