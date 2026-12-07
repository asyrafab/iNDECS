@extends('osc.nadi-shell')
@section('title', 'Draf minit STENO')
@section('content')
<main class="nadi-hall" data-nadi-minutes>
    <header class="nadi-heading">
        <div>
            @include('osc._nadi-brand')
            <h1>Draf minit STENO</h1>
            <p>Mesyuarat OSC {{ $meeting->number }}@if ($agenda) · Agenda v{{ $agenda->version }}@endif</p>
        </div>
        <a href="{{ route('nadi.hall.show', $meeting) }}" class="button button-secondary">Kembali ke paparan dewan</a>
    </header>
    @if (session('status'))
        <p class="alert alert-success" role="status">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <div class="alert alert-error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @if ($entry === null)
        <div class="content-card"><p>Setiausaha OSC belum menggunakan agenda untuk mesyuarat ini.</p></div>
    @else
        @php
            $hasOldInput = ! $locked && old('draft_item_id') === $entry['id'];
            $enteredActions = $hasOldInput ? old('actions', []) : $draft['actions'];
            $actionRows = is_array($enteredActions) ? array_values(array_filter($enteredActions, 'is_array')) : [];
            $enteredDiscussion = $hasOldInput ? old('discussion', $draft['discussion']) : $draft['discussion'];
            $expectedRevision = $hasOldInput ? old('expected_revision', $draft['revision']) : $draft['revision'];
            $expectedAgenda = $hasOldInput ? old('agenda_version_id', $agenda->id) : $agenda->id;
            if ($actionRows === [] && ! $locked) $actionRows = [[]];
        @endphp
        <div class="nadi-workspace">
            <nav class="content-card nadi-agenda" aria-labelledby="nadi-minutes-agenda">
                <h2 id="nadi-minutes-agenda">Agenda</h2>
                <ol class="nadi-items">
                    @foreach ($agenda->items as $item)
                        <li><a class="button button-secondary" href="{{ route('nadi.minutes.show', ['meeting' => $meeting, 'item' => $item['id']]) }}" @if ($item['id'] === $entry['id']) aria-current="true" @endif>{{ $item['position'] }} · {{ $item['title'] }}</a></li>
                    @endforeach
                </ol>
            </nav>
            <section class="content-card nadi-evidence" aria-labelledby="nadi-minutes-item">
                <div class="nadi-evidence-heading">
                    <p class="muted">Item {{ $entry['position'] }}@if ($entry['reference']) · {{ $entry['reference'] }}@endif</p>
                    <h2 id="nadi-minutes-item">{{ $entry['title'] }}</h2>
                </div>
                <section class="nadi-minute-decision" aria-labelledby="nadi-minute-decision-heading"
                    data-minute-decision-url="{{ route('nadi.minutes.decision', ['meeting' => $meeting, 'item' => $entry['id'], 'agenda_version_id' => $agenda->id], false) }}">
                    <h3 id="nadi-minute-decision-heading">Keputusan mesyuarat</h3>
                    <div data-minute-pending role="status" @if ($decision) hidden @endif>
                        <p>Menunggu keputusan Pengerusi.</p>
                        <button type="button" class="button button-secondary button-small" data-refresh-minute-decision>Semak keputusan</button>
                    </div>
                    <dl class="detail-grid" data-minute-confirmed @unless ($decision) hidden @endunless>
                        <div><dt>Keputusan Pengerusi</dt><dd data-minute-outcome>{{ $decision['outcome_label'] ?? '' }}</dd></div>
                        <div><dt>Tarikh pengesahan</dt><dd data-minute-confirmed-at>{{ $decision['confirmed_at'] ?? '' }}</dd></div>
                        <div class="detail-span-2" data-minute-text-row @if (($decision['text'] ?? null) === null) hidden @endif><dt>Butiran keputusan</dt><dd class="nadi-decision-text" data-minute-text>{{ $decision['text'] ?? '' }}</dd></div>
                        <div class="detail-span-2" data-minute-conditions-row @if (($decision['conditions'] ?? null) === null) hidden @endif><dt>Syarat kelulusan</dt><dd class="nadi-decision-text" data-minute-conditions>{{ $decision['conditions'] ?? '' }}</dd></div>
                        <div class="detail-span-2"><dt>Rujukan keputusan NADI</dt><dd data-minute-decision-id>{{ $decision['id'] ?? '' }}</dd></div>
                    </dl>
                    <p class="muted" data-minute-decision-note role="status" hidden></p>
                </section>
                <form class="nadi-minute-form" data-minute-form method="POST" action="{{ route('nadi.minutes.update', ['meeting' => $meeting, 'item' => $entry['id']]) }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="draft_item_id" value="{{ $entry['id'] }}">
                    <input type="hidden" name="agenda_version_id" value="{{ is_numeric($expectedAgenda) ? $expectedAgenda : $agenda->id }}">
                    <input type="hidden" name="expected_revision" value="{{ is_numeric($expectedRevision) ? $expectedRevision : $draft['revision'] }}">
                    <fieldset class="nadi-minute-fields" @disabled($locked)>
                        <label class="field"><span>Ringkasan perbincangan</span><textarea name="discussion" rows="7" maxlength="16000">{{ is_string($enteredDiscussion) ? $enteredDiscussion : '' }}</textarea></label>
                        <div class="nadi-minute-action-list" data-minute-actions>
                            @foreach ($actionRows as $index => $action)
                                @include('osc._nadi-minute-action')
                            @endforeach
                        </div>
                        @if ($locked && $actionRows === [])
                            <p class="muted">Tiada tindakan susulan direkodkan.</p>
                        @endif
                        @unless ($locked)
                            <div class="nadi-decision-actions">
                                <button type="button" class="button button-secondary" data-add-minute-action>Tambah tindakan</button>
                                <button type="submit" class="button button-primary">Simpan draf</button>
                            </div>
                        @endunless
                    </fieldset>
                    @if ($locked)
                        <p class="muted">Minit mesyuarat telah disahkan.</p>
                    @endif
                    @if ($draft['updated_at'])
                        <p class="muted">Draf v{{ $draft['revision'] }} · Disimpan {{ \App\Services\Osc\OscTime::format($draft['updated_at']) }}</p>
                    @endif
                </form>
                @unless ($locked)
                    <template data-minute-action-template>@include('osc._nadi-minute-action', ['index' => '__INDEX__', 'action' => []])</template>
                @endunless
            </section>
        </div>
    @endif
</main>
<script src="{{ asset('js/nadi-minutes.js') }}" defer></script>
@endsection
