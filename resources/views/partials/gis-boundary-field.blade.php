{{-- Optional site boundary drawn on a map. Without JavaScript the hidden input stays empty and the form submits without a boundary.
     Props: $name (input name), $value (GeoJSON string or null). With $application the field saves straight to that
     application's primary site (draw, pick cadastral lots, or confirm) and is only shown to officers allowed to do so. --}}
@php
    $boundaryService = app(\App\Services\Gis\BoundaryService::class);
    $boundaryConfig = \App\Services\Gis\MapConfig::forBoundaryField();
    $forApplication = isset($application);
    $sitePointJson = null;
    $siteLayout = null;
    $unreferencedPlan = null;
    $siteLayoutJson = null;
    $primary = null;
    $boundaryFlags = [];
    $nextReview = ['next' => null, 'remaining' => 0];
    $appDepartment = match (true) {
        isset($application) && $application->application_type_id === 'PKM' => 'perancang',
        isset($application) && in_array($application->application_type_id, ['PB', 'PBK', 'PBS', 'PMT', 'TEL'], true) => 'bangunan',
        isset($application) && in_array($application->application_type_id, ['LJUP', 'PKT', 'PKP'], true) => 'kejuruteraan',
        isset($application) && $application->application_type_id === 'PL' => 'landskap',
        request()->routeIs('perancang.*') => 'perancang',
        request()->routeIs('bangunan.*') => 'bangunan',
        request()->routeIs('kejuruteraan.*') => 'kejuruteraan',
        request()->routeIs('landskap.*') => 'landskap',
        default => 'perancang',
    };
    if ($forApplication) {
        $name = 'boundary';
        $value = old('boundary');
        $primary = $application->sites()->wherePivot('is_primary', true)->first();
        if ($primary) {
            $boundaryFlags = $primary->boundaryFlagLabels();
        }
        if ($primary && $primary->longitude !== null && $primary->latitude !== null) {
            $sitePointJson = json_encode([(float) $primary->longitude, (float) $primary->latitude]);
        }
        $siteLayout = $boundaryService->georeferencedLayoutFor($application);
        $unreferencedPlan = $siteLayout === null ? $boundaryService->unreferencedPlanImageFor($application) : null;
        if ($siteLayout !== null) {
            $siteLayoutJson = json_encode($siteLayout, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if ($value === null) {
            $value = $primary ? \Illuminate\Support\Facades\DB::selectOne('SELECT ST_AsGeoJSON(boundary) AS geojson FROM sites WHERE id = ? AND boundary IS NOT NULL', [$primary->id])?->geojson : null;
        }
        if (auth()->check() && $boundaryService->canSet(auth()->user(), $application)) {
            $nextReview = $boundaryService->nextNeedsReviewApplication(auth()->user(), $application);
        }
    }
@endphp
@if (! $forApplication || $boundaryService->canSet(auth()->user(), $application))
@if ($forApplication)
<form method="POST" action="{{ route('gis.applications.boundary', $application) }}" class="application-form boundary-form">
    @csrf
    <input type="hidden" name="expected_version" value="{{ $application->row_version }}">
@endif
<div class="boundary-field"
     data-boundary-field
     data-other-boundaries-url="{{ route('gis.applications.boundaries', $forApplication ? ['exclude' => $application->id] : []) }}"
     data-pick-lot-url="{{ route('gis.cadastral.pick') }}"
     data-cadastral-hierarchy-url="{{ route('gis.cadastral.hierarchy') }}"
     data-cadastral-search-url="{{ route('gis.cadastral.search') }}"
     data-union-lots-url="{{ route('gis.cadastral.union') }}"
     data-csrf-token="{{ csrf_token() }}"
     data-app-department="{{ $appDepartment }}"
     @if ($forApplication) data-app-reference="{{ $application->application_reference }}" @endif
     @if ($forApplication && $application->external_reference) data-app-external-reference="{{ $application->external_reference }}" @endif
     @if ($sitePointJson) data-site-point="{{ $sitePointJson }}" @endif
     @if ($siteLayoutJson) data-site-layout="{{ $siteLayoutJson }}" @endif>
    <div class="boundary-field-head">
        <div class="boundary-field-title-row">
            <h3 class="subsection-title">Sempadan tapak @if ($siteLayout)<span>Pelan tergeorujuk (.jgw)</span>@elseif ($value && $unreferencedPlan)<span>Sempadan direkodkan (tiada .jgw)</span>@elseif ($value)<span>Sempadan direkodkan</span>@elseif ($unreferencedPlan)<span>Titik lokasi (tiada .jgw)</span>@elseif ($sitePointJson)<span>Titik lokasi</span>@else<span>Pilihan</span>@endif</h3>
            @if ($primary && $primary->boundary_status && $primary->boundary_status !== \App\Models\Site::BOUNDARY_STATUS_UNVERIFIED)
                <span class="status-badge status-{{ $primary->boundaryStatusTone() }}">
                    {{ $primary->boundaryStatusLabel() }}@if ($primary->boundary_confidence !== null && $primary->boundary_status !== \App\Models\Site::BOUNDARY_STATUS_MISSING) ({{ $primary->boundary_confidence }}%)@endif
                </span>
            @endif
            @if ($primary && $primary->imagePlanVerdict() === 'plan_confirmed')
                <span class="status-badge status-info">{{ $primary->imagePlanVerdictLabel() }}</span>
            @endif
        </div>
        <p class="muted">
            @if ($siteLayout)
                Pelan susun atur tergeorujuk (<strong>{{ $siteLayout['name'] }}</strong>) dipaparkan di atas peta. Gunakan <strong>Pilih lot</strong> untuk klik lot kadaster atau laraskan bucu sempadan.
            @elseif ($value && $unreferencedPlan)
                Sempadan tapak dipaparkan di atas peta. Pelan <strong>{{ $unreferencedPlan['name'] }}</strong> tiada fail georujukan (<code>.jgw</code>) dalam folder pelan MJKP. <a href="{{ $unreferencedPlan['url'] }}" target="_blank" rel="noopener" class="text-link">Buka imej pelan</a>.
            @elseif ($value)
                Sempadan tapak dipaparkan di atas peta. Anda boleh klik <strong>Sahkan sempadan</strong>, gunakan <strong>Pilih lot</strong>, atau laraskan sempadan dan simpan.
            @elseif ($unreferencedPlan)
                Pelan <strong>{{ $unreferencedPlan['name'] }}</strong> tiada fail georujukan (<code>.jgw</code>) dalam folder pelan MJKP; peta memaparkan titik lokasi tapak. <a href="{{ $unreferencedPlan['url'] }}" target="_blank" rel="noopener" class="text-link">Buka imej pelan</a>.
            @elseif ($sitePointJson)
                Sempadan poligon belum dapat dijana secara automatik; peta memaparkan <strong>titik lokasi anggaran</strong>@if (! empty($primary?->boundary_checks['point_fallback_label'])) (<strong>{{ $primary->boundary_checks['point_fallback_label'] }}</strong>)@endif. Gunakan <strong>Pilih lot</strong> atau lukis sempadan tapak.
            @else
                Gunakan <strong>Pilih lot</strong> untuk klik lot kadaster atau lukis sempadan tapak di atas peta.
            @endif
        </p>
        @if ($boundaryFlags !== [])
            <div class="boundary-field-flags">
                <strong>Catatan pengesahan sempadan:</strong>
                <ul>
                    @foreach ($boundaryFlags as $flagLabel)
                        <li>{{ $flagLabel }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    </div>
    <div class="boundary-field-toolbar" role="group" aria-label="Alat sempadan" hidden>
        <button type="button" class="button button-secondary button-small" data-boundary-pick-lots aria-pressed="false"><x-icon name="crosshair" />Pilih lot</button>
        <button type="button" class="button button-secondary button-small" data-boundary-clear><x-icon name="x" />Padam</button>
        <button type="button" class="button button-secondary button-small" data-boundary-done><x-icon name="check" />Selesai</button>
        <output class="boundary-field-area" data-boundary-area aria-live="polite"></output>
    </div>
    <div class="boundary-field-stage" data-boundary-stage hidden>
        <div class="map-canvas" data-boundary-map role="application" aria-label="Peta sempadan tapak"></div>
        <div class="boundary-streetview-hint" data-streetview-hint role="status" aria-live="polite" hidden></div>
        <div class="boundary-streetview-ghost" data-streetview-ghost aria-hidden="true" hidden>
            <span class="boundary-streetview-ghost-badge"><x-icon name="person-standing" /></span>
            <span class="boundary-streetview-ghost-dot"></span>
        </div>
        <div class="boundary-map-controls" data-boundary-map-controls>
            <div class="boundary-map-icon-bar" role="toolbar" aria-label="Kawalan peta">
                <button type="button" class="boundary-map-icon-btn" data-boundary-layers-toggle aria-expanded="false" aria-label="Lapisan peta" title="Lapisan peta"><x-icon name="layers" /></button>
                <button type="button" class="boundary-map-icon-btn" data-boundary-basemap-toggle aria-expanded="false" aria-label="Tukar peta asas" title="Tukar peta asas"><x-icon name="map" /></button>
                <button type="button" class="boundary-map-icon-btn" data-boundary-zoom-location aria-label="Zoom ke lokasi" title="Zoom ke lokasi"><x-icon name="locate-fixed" /></button>
                <button type="button" class="boundary-map-icon-btn boundary-map-streetview-btn" data-boundary-streetview draggable="false" aria-pressed="false" aria-label="Seret ke lokasi pada peta untuk Google Street View" title="Seret ke lokasi pada peta untuk Google Street View"><x-icon name="person-standing" /></button>
                <button type="button" class="boundary-map-icon-btn" data-boundary-fullscreen aria-pressed="false" aria-label="Skrin penuh" title="Skrin penuh">
                    <x-icon name="maximize-2" data-fullscreen-enter-icon />
                    <x-icon name="minimize-2" data-fullscreen-exit-icon hidden />
                </button>
            </div>
            <div class="boundary-map-popover" data-boundary-layers-panel hidden>
                <div class="boundary-map-popover-title">Lapisan peta</div>
                <div class="boundary-map-popover-group">
                    <div class="boundary-map-layer-row">
                        <label class="boundary-map-check">
                            <input type="checkbox" checked data-layer-pkm-toggle data-layer-dept-toggle="perancang">
                            <span class="boundary-dept-swatch boundary-dept-perancang" aria-hidden="true"></span>
                            <span>Permohonan Kebenaran Merancang</span>
                        </label>
                        <button type="button" class="boundary-map-label-btn is-active" data-label-pkm-toggle aria-pressed="true" aria-label="Papar atau sembunyi label permohonan" title="Label permohonan"><x-icon name="tag" /></button>
                    </div>
                    <div class="boundary-map-layer-row">
                        <label class="boundary-map-check">
                            <input type="checkbox" checked data-layer-dept-toggle="bangunan">
                            <span class="boundary-dept-swatch boundary-dept-bangunan" aria-hidden="true"></span>
                            <span>Permohonan Bangunan</span>
                        </label>
                    </div>
                    <div class="boundary-map-layer-row">
                        <label class="boundary-map-check">
                            <input type="checkbox" checked data-layer-dept-toggle="kejuruteraan">
                            <span class="boundary-dept-swatch boundary-dept-kejuruteraan" aria-hidden="true"></span>
                            <span>Permohonan Kejuruteraan</span>
                        </label>
                    </div>
                    <div class="boundary-map-layer-row">
                        <label class="boundary-map-check">
                            <input type="checkbox" checked data-layer-dept-toggle="landskap">
                            <span class="boundary-dept-swatch boundary-dept-landskap" aria-hidden="true"></span>
                            <span>Permohonan Landskap</span>
                        </label>
                    </div>
                </div>
                <div class="boundary-map-popover-group">
                    <div class="boundary-map-layer-row">
                        <label class="boundary-map-check">
                            <input type="checkbox" checked data-layer-lots-toggle>
                            <span>Cadastral Lot</span>
                        </label>
                        <button type="button" class="boundary-map-label-btn is-active" data-label-lots-toggle aria-pressed="true" aria-label="Papar atau sembunyi label" title="Label"><x-icon name="tag" /></button>
                    </div>
                </div>
                <div class="boundary-map-popover-group">
                    <div class="boundary-map-layer-row">
                        <label class="boundary-map-check">
                            <input type="checkbox" checked data-layer-roads-toggle>
                            <span>Jalan</span>
                        </label>
                        <button type="button" class="boundary-map-label-btn is-active" data-label-roads-toggle aria-pressed="true" aria-label="Papar atau sembunyi label" title="Label"><x-icon name="tag" /></button>
                    </div>
                </div>
                @foreach (['dun' => 'Sempadan DUN', 'parlimen' => 'Sempadan Parlimen'] as $layerId => $layerLabel)
                    <div class="boundary-map-popover-group">
                        <label class="boundary-map-check"><input type="checkbox" data-layer-electoral-toggle="{{ $layerId }}"><span>{{ $layerLabel }}</span></label>
                    </div>
                @endforeach
                <div class="boundary-map-popover-group">
                    <div class="boundary-map-layer-row">
                        <label class="boundary-map-check">
                            <input type="checkbox" data-layer-drtsp-toggle>
                            <span>Zon DRTSP 2030</span>
                        </label>
                        <button type="button" class="boundary-map-label-btn is-active" data-label-drtsp-toggle aria-pressed="true" disabled aria-label="Papar atau sembunyi label no. lot zon DRTSP 2030" title="Label no. lot"><x-icon name="tag" /></button>
                    </div>
                    <label class="boundary-map-transparency">
                        <span class="boundary-map-transparency-head">
                            <span>Kelegapan</span>
                            <output data-drtsp-opacity-value>78%</output>
                        </span>
                        <input type="range" min="0" max="100" value="78" disabled data-layer-drtsp-opacity aria-label="Kelegapan Zon DRTSP 2030">
                    </label>
                    <details class="map-layer-legend" data-drtsp-legend>
                        <summary>Petunjuk warna (24 kelas)</summary>
                        <ul class="map-legend-list" data-drtsp-legend-list></ul>
                    </details>
                </div>
                <div class="boundary-map-popover-group">
                    <label class="boundary-map-check">
                        <input type="checkbox" @checked($siteLayout !== null) @disabled($siteLayout === null) data-boundary-layout-toggle>
                        <span>Pelan Susun Atur</span>
                    </label>
                    @if ($siteLayout)
                        <label class="boundary-map-transparency">
                            <span class="boundary-map-transparency-head">
                                <span>Transparency</span>
                                <output data-boundary-transparency-value>25%</output>
                            </span>
                            <input type="range" min="0" max="100" value="25" data-boundary-layout-transparency aria-label="Transparency Pelan Susun Atur">
                        </label>
                    @else
                        <span class="boundary-map-empty-note">Tiada pelan tergeorujuk (.jgw)</span>
                    @endif
                </div>
            </div>
            <div class="boundary-map-popover" data-boundary-basemap-panel hidden>
                <div class="boundary-map-popover-title">Peta asas (Basemap)</div>
                <div class="boundary-map-basemap-list" role="radiogroup" aria-label="Pilihan peta asas">
                    @foreach ($boundaryConfig['imagery'] as $basemap)
                        <label class="boundary-map-check">
                            <input type="radio" name="boundary_basemap_{{ $forApplication ? $application->id : 'form' }}" value="{{ $basemap['key'] }}" @checked($basemap['key'] === 'imagery') data-boundary-basemap-radio>
                            <span>{{ $basemap['label'] }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
        </div>
        <div class="boundary-map-draw-controls" data-boundary-draw-controls>
            <div class="boundary-map-popover boundary-map-draw-popover" data-boundary-draw-panel hidden>
                <div class="boundary-map-popover-title">Lukis sempadan</div>
                <div class="boundary-map-draw-actions">
                    <button type="button" class="boundary-map-menu-btn is-active" data-draw-select aria-pressed="true"><x-icon name="mouse-pointer" /><span>Select</span></button>
                    <button type="button" class="boundary-map-menu-btn" data-draw-add-polygon aria-pressed="false"><x-icon name="plus" /><span>Tambah Poligon</span></button>
                    <button type="button" class="boundary-map-menu-btn boundary-map-menu-btn-danger" data-draw-delete-polygon disabled title="Klik poligon pada peta dahulu untuk dibuang"><x-icon name="trash-2" /><span>Buang</span></button>
                    <button type="button" class="boundary-map-menu-btn" data-draw-undo disabled title="Undo (Ctrl+Z)"><x-icon name="undo-2" /><span>Undo</span></button>
                </div>
                <div class="boundary-map-popover-group boundary-map-snap-group">
                    <div class="boundary-map-layer-row">
                        <label class="boundary-map-check">
                            <input type="checkbox" checked data-draw-snap-toggle>
                            <x-icon name="magnet" />
                            <span>Snap</span>
                        </label>
                        <span class="boundary-map-snap-state" data-draw-snap-state>Aktif</span>
                    </div>
                </div>
            </div>
            <div class="boundary-map-popover boundary-map-search-popover" data-boundary-lot-search-panel hidden>
                <div class="boundary-map-popover-title">Carian Lot</div>
                <div class="boundary-lot-search-form" data-lot-search-form>
                    <label class="boundary-lot-search-field">
                        <span>Daerah</span>
                        <select data-lot-search-daerah>
                            <option value="">Semua Daerah</option>
                        </select>
                    </label>
                    <label class="boundary-lot-search-field">
                        <span>Mukim</span>
                        <select data-lot-search-mukim disabled>
                            <option value="">Pilih Daerah dahulu</option>
                        </select>
                    </label>
                    <label class="boundary-lot-search-field">
                        <span>Seksyen</span>
                        <select data-lot-search-seksyen disabled>
                            <option value="">Pilih Mukim dahulu</option>
                        </select>
                    </label>
                    <label class="boundary-lot-search-field">
                        <span>No. Lot</span>
                        <input type="text" data-lot-search-number placeholder="Contoh: 539" autocomplete="off">
                    </label>
                    <div class="boundary-lot-search-actions">
                        <button type="button" class="button button-primary button-small" data-lot-search-submit><x-icon name="search" />Cari</button>
                        <button type="button" class="button button-ghost button-small" data-lot-search-reset>Reset</button>
                    </div>
                </div>
                <div class="boundary-lot-search-status" data-lot-search-status hidden></div>
                <div class="boundary-lot-search-results" data-lot-search-results hidden></div>
            </div>
            <div class="boundary-map-icon-bar" role="toolbar" aria-label="Alat lukis sempadan">
                <button type="button" class="boundary-map-icon-btn is-active" data-boundary-select aria-pressed="true" aria-label="Select sempadan" title="Select"><x-icon name="mouse-pointer" /></button>
                <button type="button" class="boundary-map-icon-btn" data-boundary-draw-toggle aria-expanded="false" aria-label="Alat lukis sempadan" title="Alat lukis sempadan"><x-icon name="pencil" /></button>
                <button type="button" class="boundary-map-icon-btn" data-boundary-undo disabled aria-label="Undo" title="Undo (Ctrl+Z)"><x-icon name="undo-2" /></button>
                <button type="button" class="boundary-map-icon-btn" data-boundary-lot-search-toggle aria-expanded="false" aria-label="Carian Lot" title="Carian Lot"><x-icon name="search" /></button>
                <button type="button" class="boundary-map-cycle-btn" data-boundary-overlap-next hidden aria-label="Pilih poligon bertindih seterusnya" title="Pilih poligon bertindih seterusnya"><x-icon name="layers" /><span data-boundary-overlap-label>Seterusnya</span></button>
            </div>
        </div>
        <div class="map-popup map-popup-wide" data-boundary-popup hidden>
            <button type="button" class="icon-button map-popup-close" data-boundary-popup-close aria-label="Tutup"><x-icon name="x" /></button>
            <div class="map-popup-body" data-boundary-popup-body></div>
        </div>
    </div>
    <div class="boundary-field-picked" data-boundary-picked hidden></div>
    <input type="hidden" name="{{ $name }}" value="{{ $value ?? '' }}" data-boundary-input>
    <input type="hidden" name="picked_lot_fids" value="" data-boundary-picked-fids>
    <script type="application/json" data-boundary-config>{!! json_encode($boundaryConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>
</div>
@if ($forApplication)
    <div class="form-actions">
        <button type="submit" class="button button-primary">Simpan sempadan</button>
        @if ($nextReview['next'] !== null)
            <button type="submit" name="next_review" value="1" class="button button-secondary">Simpan &amp; seterusnya</button>
        @endif
        @if ($value && $primary && $primary->boundary_status !== \App\Models\Site::BOUNDARY_STATUS_OFFICER_VERIFIED)
            <button type="submit" formaction="{{ route('gis.applications.boundary.confirm', $application) }}" class="button button-secondary"><x-icon name="check" />Sahkan sempadan</button>
            @if ($nextReview['next'] !== null)
                <button type="submit" formaction="{{ route('gis.applications.boundary.confirm', $application) }}" name="next_review" value="1" class="button button-secondary"><x-icon name="check" />Sahkan &amp; seterusnya</button>
            @endif
        @endif
        @if ($nextReview['next'] !== null)
            <a href="{{ route('perancang.show', $nextReview['next']) }}" class="button button-ghost">Semakan seterusnya ({{ number_format($nextReview['remaining']) }}) <x-icon name="arrow-right" /></a>
        @endif
    </div>
</form>
@endif
@endif
@once
<link rel="stylesheet" href="{{ asset('vendor/openlayers/ol.css') }}">
<script src="{{ asset('vendor/openlayers/ol.js') }}" defer></script>
<script src="{{ asset('js/gis-map.js') }}" defer></script>
<script src="{{ asset('js/gis-draw.js') }}" defer></script>
@endonce
