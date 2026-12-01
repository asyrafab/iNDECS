{{-- Guided start (ADR-414): an untyped draft. The system suggests a type from the documents; the PSP confirms. --}}
@php($suggestion = app(\App\Services\Precheck\DraftTypeSuggester::class)->suggest($draft))
@php($candidateTypes = $types->whereIn('id', app(\App\Services\Precheck\DraftTypeSuggester::class)->candidateTypes()))
{{-- PRC-001: the assigned company sees only its own files and those shared with it, as in the checklist. --}}
@php($files = $draft->documents()->orderBy('created_at')->get()->filter(fn ($file) => app(\App\Services\Portal\DraftAccess::class)->canSeeDocument(auth()->user(), $file->setRelation('draft', $draft)))->values())
@php($reading = $files->contains(fn ($file) => $file->precheck_status === 'pending'))
{{-- data-precheck-url is always present: the auto-refresh swaps in the fetched section it finds by it. --}}
<section class="form-card type-pending" id="dokumen" data-precheck-url="{{ route('portal.drafts.edit', $draft) }}" @if ($reading) data-precheck-pending @endif>
    <div class="form-section-heading"><div>
        <h2>Jenis permohonan belum ditentukan</h2>
        <p>Senarai semak, butiran projek dan bayaran dibuka selepas jenis permohonan ditetapkan. Sistem tidak memilih jenis untuk anda.</p>
    </div></div>
    @if ($suggestion)
        <div class="type-suggestion">
            <p>Dokumen anda paling sepadan dengan <strong>{{ $suggestion['type'] }} · {{ $suggestion['name'] }}</strong>.</p>
            <form method="POST" action="{{ route('portal.drafts.type.confirm', $draft) }}">@csrf
                <input type="hidden" name="application_type_id" value="{{ $suggestion['type'] }}">
                <button class="button button-primary button-small" type="submit"><x-icon name="check" />Ya, gunakan {{ $suggestion['type'] }}</button>
            </form>
        </div>
    @elseif ($reading)
        <p class="precheck-note">Fail anda sedang dibaca. Cadangan jenis permohonan akan dipaparkan sebentar lagi.</p>
    @else
        <p class="precheck-note">Dokumen anda belum cukup untuk mencadangkan jenis permohonan. Pilih jenis di bawah.</p>
    @endif
    <form class="type-choose" method="POST" action="{{ route('portal.drafts.type.confirm', $draft) }}">@csrf
        <label class="field"><span>{{ $suggestion ? 'Atau pilih jenis lain' : 'Pilih jenis permohonan' }}</span>
            <select name="application_type_id" required>
                <option value="">Pilih jenis permohonan</option>
                @foreach ($candidateTypes as $type)<option value="{{ $type->id }}">{{ $type->id }} · {{ $type->name }}</option>@endforeach
            </select>
        </label>
        <button class="button button-secondary button-small" type="submit">Tetapkan</button>
    </form>
    @error('application_type_id')<p class="field-error" role="alert">{{ $message }}</p>@enderror
    <h3 class="precheck-group-title">Fail dimuat naik</h3>
    <ul class="type-pending-files">
        @foreach ($files as $file)
            <li><x-icon name="file-text" /><span>{{ $file->original_name }}</span>
                <small>{{ $file->rejected_reason ?? ($file->precheck_status === 'pending' ? 'Sedang dibaca' : 'Sudah dibaca') }}</small></li>
        @endforeach
    </ul>
</section>
