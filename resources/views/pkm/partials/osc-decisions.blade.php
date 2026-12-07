<section class="content-card detail-card" id="keputusan" aria-labelledby="pkm-osc-decisions">
    <div class="card-heading"><h2 id="pkm-osc-decisions">Keputusan OSC</h2></div>
    @forelse ($oscDecisions as $decision)
        <article class="content-card" aria-labelledby="osc-decision-{{ $decision->decision_id }}">
            <div class="card-heading">
                <div>
                    <p class="muted">{{ $decision->meeting_number }} · Agenda v{{ $decision->agenda_version }} · Item {{ $decision->item_position }}</p>
                    <h3 id="osc-decision-{{ $decision->decision_id }}">{{ $decision->outcome->label() }}</h3>
                </div>
            </div>
            <dl class="detail-grid">
                @if ($decision->proposal !== null)
                    <div class="detail-span-2"><dt>Butiran keputusan</dt><dd class="osc-decision-text">{{ $decision->proposal }}</dd></div>
                @endif
                @if ($decision->conditions !== null)
                    <div class="detail-span-2"><dt>Syarat kelulusan</dt><dd class="osc-decision-text">{{ $decision->conditions }}</dd></div>
                @endif
                <div><dt>Disahkan oleh Pengerusi</dt><dd>{{ \App\Services\Osc\OscTime::format($decision->confirmed_at) }}</dd></div>
                <div><dt>Disahkan oleh iNDECS</dt><dd>{{ \App\Services\Osc\OscTime::format($decision->acknowledged_at) }}</dd></div>
                <div class="detail-span-2"><dt>Rujukan keputusan NADI</dt><dd>{{ $decision->decision_id }}</dd></div>
            </dl>
        </article>
    @empty
        <p class="muted">Belum ada keputusan NADI diterima untuk permohonan ini.</p>
    @endforelse
</section>
