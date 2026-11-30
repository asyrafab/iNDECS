{{-- PRC-001: who handles a company draft; personal drafts can be moved into the user's company before payment. --}}
@php
    $access = app(\App\Services\Portal\DraftAccess::class);
    $me = auth()->user();
    $membership = $me->activeMembership();
    $handlerBag = $errors->getBag('handlers');
@endphp
@if ($draft->company_id !== null)
    @php
        $handlers = $draft->handlers()->with('user:id,name')->orderBy('id')->get();
        $canManage = $access->can($me, $draft, 'manage_handlers');
        $candidates = $canManage
            ? \App\Models\CompanyMember::query()->with('user:id,name')->where('company_id', $draft->company_id)->where('status', 'active')
                ->whereNotIn('user_id', $handlers->pluck('user_id'))->get()
            : collect();
    @endphp
    <section class="form-card" id="pengendali" aria-labelledby="pengendali-title">
        <div class="form-section-heading"><div><h2 id="pengendali-title">Pengendali draf</h2>
            <p>Draf ini milik {{ $draft->company?->name }}. Pentadbir syarikat dan pengendali di bawah boleh membuka dan mengurus draf ini.</p></div></div>
        <ul class="plain-list">
            @foreach ($handlers as $handler)
                <li>{{ $handler->user?->name }}
                    @if ($canManage)
                        <form method="POST" action="{{ route('portal.drafts.handlers.destroy', [$draft, $handler->user_id]) }}" class="inline-form">@csrf @method('DELETE')<button class="button button-ghost button-small">Keluarkan</button></form>
                    @endif
                </li>
            @endforeach
        </ul>
        @if ($canManage && $candidates->isNotEmpty())
            <form method="POST" action="{{ route('portal.drafts.handlers.store', $draft) }}" class="public-form">
                @csrf
                <label class="field"><span>Tambah pengendali</span>
                    <select name="user_id" required><option value="">Pilih ahli syarikat</option>
                        @foreach ($candidates as $candidate)<option value="{{ $candidate->user_id }}">{{ $candidate->user?->name }}</option>@endforeach
                    </select></label>
                @if ($handlerBag->has('user_id'))<p class="field-error" role="alert">{{ $handlerBag->first('user_id') }}</p>@endif
                <button class="button button-secondary button-small">Tambah</button>
            </form>
        @endif
    </section>
@elseif ($membership !== null && (int) $draft->user_id === (int) $me->id && ! \App\Models\CheckPayment::query()->where('draft_id', $draft->id)->whereIn('status', ['pending', 'paid'])->exists())
    <section class="form-card" id="pengendali">
        <div class="form-section-heading"><div><h2>Draf peribadi</h2>
            <p>Pindahkan draf ini ke {{ $membership->company->name }} supaya pentadbir dan rakan sekerja yang diserahkan boleh membantu. Pemindahan dibuat sebelum bayaran sahaja dan tidak boleh dibatalkan.</p></div></div>
        <form method="POST" action="{{ route('portal.drafts.move', $draft) }}">@csrf<button class="button button-secondary">Pindahkan ke syarikat</button></form>
    </section>
@endif
