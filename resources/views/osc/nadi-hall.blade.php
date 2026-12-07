@extends('osc.nadi-shell')
@section('title', $mode === 'kawalan' ? 'Kawalan dewan' : 'Paparan Dewan')
@section('assets')
<link rel="stylesheet" href="{{ asset('vendor/openlayers/ol.css') }}">
<script src="{{ asset('vendor/openlayers/ol.js') }}" defer></script>
<script src="{{ asset('js/gis-map.js') }}" defer></script>
<script src="{{ asset('js/nadi-hall.js') }}" defer></script>
@endsection
@section('content')
<main class="nadi-hall" data-nadi-hall data-mode="{{ $mode }}">
    <header class="nadi-heading">
        <div>
            @include('osc._nadi-brand')
            <h1>{{ $mode === 'kawalan' ? 'Kawalan dewan' : 'Paparan Dewan' }}</h1>
            <p>Mesyuarat OSC {{ $meeting->number }}</p>
        </div>
        @if ($mode === 'kawalan')
            <a href="{{ route('nadi.hall.show', ['meeting' => $meeting, 'mode' => 'dewan']) }}" class="button button-secondary" target="_blank" rel="noopener">Buka paparan dewan</a>
        @elseif ($mode === 'peserta')
            <button type="button" class="button button-secondary" data-return hidden>Kembali ke paparan dewan</button>
        @endif
        @if ($canDraftMinutes)
            <a href="{{ route('nadi.minutes.show', $meeting) }}" class="button button-secondary">Draf minit STENO</a>
        @endif
    </header>
    <p class="nadi-status" data-hall-status role="status">Memuatkan paparan dewan…</p>
    <p class="nadi-status" data-hall-decision-status role="status" hidden></p>
    <p class="alert alert-error" data-hall-error role="alert" hidden></p>
    @if ($canReviewDecision)
        @include('osc._nadi-decision')
        <script src="{{ asset('js/nadi-decision.js') }}" defer></script>
    @endif
    @if ($mode === 'kawalan')
        <form class="nadi-adopt content-card" data-adopt>
            <label class="field"><span>Agenda diterbitkan</span><select data-agenda-select></select></label>
            <button type="submit" class="button button-primary" data-adopt-button disabled>Guna agenda</button>
            <button type="button" class="button button-secondary" data-refresh-agendas>Semak versi</button>
        </form>
    @endif
    <div class="nadi-workspace">
        @if ($mode !== 'dewan')
            <aside class="content-card nadi-agenda">
                <h2>Agenda</h2>
                <ol data-items class="nadi-items"></ol>
                @if ($mode === 'kawalan')
                    <section class="nadi-deliveries" aria-labelledby="nadi-deliveries-title">
                        <h3 id="nadi-deliveries-title">Penghantaran keputusan</h3>
                        <p class="muted" data-delivery-note role="status">Belum ada keputusan untuk dihantar.</p>
                        <ul class="nadi-items" data-deliveries></ul>
                    </section>
                @endif
            </aside>
        @endif
        <section class="content-card nadi-evidence" aria-labelledby="nadi-item-title">
            <div class="nadi-evidence-heading">
                <p class="muted" data-item-reference hidden></p>
                <h2 id="nadi-item-title" data-item-title>Menunggu pembentangan</h2>
            </div>
            @if ($mode !== 'dewan')
                <nav class="nadi-evidence-tools" data-views aria-label="Bahan pembentangan" hidden>
                    <button type="button" class="button button-secondary button-small" data-view="summary">Ringkasan</button>
                    <button type="button" class="button button-secondary button-small" data-view="paper">Kertas</button>
                    <button type="button" class="button button-secondary button-small" data-view="plan">Pelan</button>
                    <button type="button" class="button button-secondary button-small" data-view="map">Peta</button>
                </nav>
                <form class="nadi-paper-tools" data-paper-tools hidden>
                    <button type="button" class="button button-secondary button-small" data-paper-prev>Sebelumnya</button>
                    <label class="field"><span>Halaman</span><input data-page-input type="number" min="1" max="99999" inputmode="numeric" required></label>
                    <button type="submit" class="button button-secondary button-small">Pergi</button>
                    <button type="button" class="button button-secondary button-small" data-paper-next>Seterusnya</button>
                </form>
            @endif
            <p class="muted nadi-page-label" data-page-label hidden></p>
            <div class="nadi-stage" data-stage></div>
            @if ($mode !== 'dewan')
                <template data-map-controls>
                    <button type="button" class="nadi-map-zoom" aria-label="Zoom ke tapak" hidden data-map-zoom>
                        <x-icon name="crosshair" />
                    </button>
                    @if ($config['imagery'] !== [])
                        <details class="nadi-basemap" data-basemap-picker>
                            <summary class="button button-secondary nadi-basemap-toggle" aria-label="Peta asas" title="Peta asas">
                                <x-icon name="layers" />
                            </summary>
                            <div class="nadi-basemap-panel" role="group" aria-label="Pilih peta asas">
                                @foreach ([...$config['imagery'], ['key' => 'local', 'label' => 'Tutup']] as $source)
                                    <button type="button" class="button button-secondary nadi-basemap-option" data-basemap="{{ $source['key'] }}" aria-pressed="false">
                                        <span class="nadi-basemap-preview" aria-hidden="true">
                                            @if ($source['key'] !== 'local')
                                                <img alt="" hidden data-basemap-thumbnail>
                                            @endif
                                        </span>
                                        <span>{{ $source['label'] }}</span>
                                    </button>
                                @endforeach
                            </div>
                        </details>
                    @endif
                </template>
            @endif
        </section>
    </div>
    <noscript>Paparan ini memerlukan JavaScript.</noscript>
</main>
<script type="application/json" id="nadi-hall-config">{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endsection
