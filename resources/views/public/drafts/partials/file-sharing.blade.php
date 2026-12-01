{{-- PRC-001 Part 2: which company uploaded a file, and (for the registering company's own files) its share toggle. --}}
@if (($sharing['registering_id'] ?? null) !== null && $file->company_id !== null)
    <p class="precheck-guidance">Dimuat naik oleh {{ $sharing['names'][$file->company_id] ?? 'syarikat lain' }}
        @if ($file->company_id === $sharing['registering_id'])
            · {{ $file->shared ? 'Dikongsi dengan '.($sharing['other'] ?? 'pihak lain') : 'Peribadi' }}
        @endif
    </p>
    @if ($sharing['can_toggle'] && $file->company_id === $sharing['registering_id'])
        <form method="POST" action="{{ route('portal.drafts.documents.sharing', [$draft, $file]) }}" class="inline-form">@csrf
            <input type="hidden" name="shared" value="{{ $file->shared ? '0' : '1' }}">
            <button class="button button-ghost button-small" type="submit">{{ $file->shared ? 'Jadikan peribadi' : 'Kongsi dengan '.($sharing['other'] ?? 'pihak lain') }}</button>
        </form>
        @if ($file->shared)<p class="precheck-note">Menukar kepada peribadi tidak menarik balik salinan yang telah dimuat turun.</p>@endif
    @endif
@endif
