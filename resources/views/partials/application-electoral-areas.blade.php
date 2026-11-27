<section class="content-card detail-card" id="kawasan-pilihan-raya">
    <div class="card-heading"><h2>DUN dan Parlimen</h2></div>
    <p class="muted">Padanan automatik berdasarkan koordinat tapak (WGS84) dan lapisan sempadan GIS semasa.</p>
    @forelse ($application->electoralSites as $electoralSite)
        @if ($application->electoralSites->count() > 1)<h3>{{ $electoralSite->development_address }}</h3>@endif
        <dl class="detail-grid">
            <div><dt>Koordinat tapak (latitud, longitud)</dt><dd>{{ $electoralSite->latitude !== null && $electoralSite->longitude !== null ? $electoralSite->latitude.', '.$electoralSite->longitude : 'Tiada koordinat tapak' }}</dd></div>
            <div><dt>DUN</dt><dd>{{ $electoralSite->electoralAreaLabel('dun') }}</dd></div>
            <div><dt>Parlimen</dt><dd>{{ $electoralSite->electoralAreaLabel('parlimen') }}</dd></div>
        </dl>
    @empty
        <p>Tiada tapak direkodkan. DUN dan Parlimen belum dapat dikenal pasti.</p>
    @endforelse
</section>
