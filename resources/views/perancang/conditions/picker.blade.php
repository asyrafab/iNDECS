{{-- Bank Tunai Syarat JPBD (Bengkel URS iNDECS). --}}
@php
    $conditionService = app(\App\Services\Perancang\PkmConditionService::class);
    $classifications = $conditionService->classifications();
    $selectedClassification = is_string(request()->query('syarat_klasifikasi')) && array_key_exists(request()->query('syarat_klasifikasi'), $classifications)
        ? request()->query('syarat_klasifikasi')
        : $conditionService->defaultClassificationFor($application);
    $catalogueClauses = $conditionService->clauses($selectedClassification);
    $conditionErrors = $errors->getBag('pkmConditions');
@endphp

@if ($conditionErrors->any())
    <div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div>@foreach ($conditionErrors->all() as $error)<p>{{ $error }}</p>@endforeach</div></div>
@endif

@if ($canManageConditions)
    <div class="subsection-block">
        <details class="public-details" @if ($conditionErrors->any() || request()->has('syarat_klasifikasi')) open @endif>
            <summary>Tambah syarat daripada Bank Tunai Syarat JPBD ({{ count($catalogueClauses) }} klausa bagi {{ $classifications[$selectedClassification] ?? $selectedClassification }})</summary>

            <form method="GET" action="{{ route('perancang.show', $application) }}#perakuan-syarat" class="application-form inline-fields">
                <label class="field">
                    <span>Klasifikasi pembangunan</span>
                    <select name="syarat_klasifikasi">
                        @foreach ($classifications as $code => $label)
                            <option value="{{ $code }}" @selected($selectedClassification === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <button type="submit" class="button button-secondary button-small">Tapis klausa</button>
            </form>

            <form method="POST" action="{{ route('perancang.conditions.catalogue', $application) }}" class="application-form">
                @csrf
                <div class="completeness-list">
                    @foreach ($catalogueClauses as $clause)
                        <label class="checkbox-row">
                            <input type="checkbox" name="codes[]" value="{{ $clause['code'] }}">
                            <span>
                                <strong>{{ $clause['code'] }} · {{ $clause['topic'] }}</strong>
                                <small class="block muted">{{ \Illuminate\Support\Str::limit($clause['text'], 260) }}</small>
                            </span>
                        </label>
                    @endforeach
                </div>
                <div class="action-row">
                    <button type="submit" class="button button-primary button-small">Tambah syarat dipilih</button>
                </div>
            </form>

            <div class="form-divider"></div>

            <form method="POST" action="{{ route('perancang.conditions.store', $application) }}" class="application-form">
                @csrf
                <label class="field">
                    <span>Tambah syarat khusus pegawai</span>
                    <textarea name="condition_text" rows="3" maxlength="10000" required placeholder="Masukkan teks syarat perakuan khusus bagi permohonan ini">{{ old('condition_text') }}</textarea>
                </label>
                <div class="action-row">
                    <button type="submit" class="button button-secondary button-small">Simpan syarat khusus</button>
                </div>
            </form>
        </details>
    </div>
@endif
