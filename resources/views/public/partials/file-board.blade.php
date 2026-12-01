@php
    $sectionTitles = ['action' => 'Perlu tindakan anda', 'active' => 'Draf belum dihantar', 'closed' => 'Selesai / Ditutup'];
    $sections = array_filter($board['sections'], fn ($items) => $items->isNotEmpty());
@endphp
<div class="file-board">
    <div class="file-board-head">
        <div><span class="eyebrow">Kaunter Maya MBSP</span><h1>Fail saya <span class="file-board-count">{{ $board['draftCount'] }}</span></h1></div>
        <a class="button button-primary" href="#portal-new" data-portal-open="portal-new" aria-haspopup="dialog"><x-icon name="file-plus-2" />Permohonan baharu</a>
    </div>
    @if (($board['invitations'] ?? collect())->isNotEmpty())
        <section class="file-section" id="jemputan-pihak" aria-labelledby="jemputan-pihak-title">
            <h2 id="jemputan-pihak-title">Jemputan pihak terlibat</h2>
            <ul class="file-list">
                @foreach ($board['invitations'] as $invitation)
                    <li class="file-row">
                        <div class="file-row-main">
                            <h3>{{ $invitation->draft->title }}</h3>
                            <p>{{ $invitation->draft->applicationType?->name ?? 'Jenis belum ditentukan' }} · daripada {{ $invitation->draft->company->name }}</p>
                            <small>Jika diterima, syarikat anda melihat dokumen yang dikongsi dan memuat naik dokumennya sendiri. Bayaran dan penghantaran kekal dengan syarikat pendaftar.</small>
                        </div>
                        <div class="file-row-remove">
                            <form method="POST" action="{{ route('portal.parties.accept', $invitation->id) }}" class="inline-form">@csrf<button class="button button-primary button-small" type="submit">Terima</button></form>
                            <form method="POST" action="{{ route('portal.parties.decline', $invitation->id) }}" class="inline-form">@csrf<button class="button button-ghost button-small" type="submit">Tolak</button></form>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
    @forelse($sections as $key => $items)
        <section class="file-section" data-section="{{ $key }}" aria-labelledby="file-section-{{ $key }}">
            <h2 id="file-section-{{ $key }}">{{ $sectionTitles[$key] }}</h2>
            <ul class="file-list">
                @foreach($items as $draft)
                    <li class="file-row">
                        <div class="file-row-main">
                            <h3><a href="{{ route('portal.drafts.edit', $draft) }}" aria-label="Sambung draf {{ $draft->title }}">{{ $draft->title }}</a></h3>
                            <p>{{ $draft->applicationType?->name ?? 'Jenis belum ditentukan' }}</p>
                            <div class="file-row-meta">
                                <span class="status-badge status-pending">Draf · {{ $draft->application_type_id ?? 'Jenis belum ditentukan' }}</span>
                                @isset($board['roles'][$draft->id])<span class="status-badge status-info">{{ $board['roles'][$draft->id] }}</span>@endisset
                                @isset($board['progress'][$draft->id])<span class="status-badge {{ $board['progress'][$draft->id]['ready'] === $board['progress'][$draft->id]['total'] && $board['progress'][$draft->id]['total'] > 0 ? 'status-compliant' : 'status-info' }}">Dokumen {{ $board['progress'][$draft->id]['ready'] }}/{{ $board['progress'][$draft->id]['total'] }}</span>@endisset
                            </div>
                            <small>Belum dihantar kepada MBSP · Dikemas kini <time datetime="{{ $draft->updated_at->toIso8601String() }}">{{ $draft->updated_at->timezone('Asia/Kuala_Lumpur')->format('d/m/Y H:i') }}</time></small>
                        </div>
                        <div class="file-row-remove">
                            @unless (in_array($draft->id, $board['assigned'] ?? [], true))@include('public.drafts.partials.remove', ['iconOnly' => true])@endunless
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @empty
        <section class="file-board-empty">
            <span class="portal-choice-icon"><x-icon name="folder-open" /></span>
            <h2>Belum ada fail</h2>
            <p>Mulakan permohonan baharu untuk menyediakan draf maklumat awal. AMIRA di sebelah boleh memberi panduan tempatan.</p>
            <a class="button button-primary" href="#portal-new" data-portal-open="portal-new" aria-haspopup="dialog"><x-icon name="file-plus-2" />Permohonan baharu</a>
        </section>
    @endforelse
    @if($board['draftCount'] > \App\Services\Portal\PortalBoard::ACTIVE_LIMIT)
        <a class="file-board-more" href="{{ route('portal.drafts.index') }}">Semua draf ({{ $board['draftCount'] }})<x-icon name="arrow-right" /></a>
    @endif
    @if (($board['companyDrafts'] ?? collect())->isNotEmpty())
        <section class="file-board-section" aria-labelledby="draf-syarikat">
            <h2 id="draf-syarikat">Draf syarikat · {{ $board['company']?->name }}</h2>
            <ul class="plain-list">
                @foreach ($board['companyDrafts'] as $item)
                    <li>
                        @if ($item['can_open'])<a href="{{ route('portal.drafts.edit', $item['id']) }}">{{ $item['title'] }}</a>@else{{ $item['title'] }}@endif
                        · {{ $item['type'] ?? 'Jenis belum ditetapkan' }}
                        @unless ($item['can_open'])<span class="muted">· Minta pentadbir syarikat menyerahkan draf ini kepada anda.</span>@endunless
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
    <p class="file-board-note"><x-icon name="circle-dot" />Pilih kad untuk menyambung draf. Draf belum dihantar kepada MBSP.</p>
</div>
