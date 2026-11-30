{{-- KEJ-001: the owner and lots appear (masked) on the public verification page of the issued letter.
     Rendered for every draft and revealed when LJUP is chosen, like the lighting types. --}}
@php
    $districts = config('seberang_perai.mukims');
    $lotRows = old('lots', $draft->lots ?? []) ?: [['lot_number' => '', 'district' => '', 'mukim' => '']];
@endphp
<section class="form-card" id="pemilik-lot" {{ $showOwnerLots ? '' : 'hidden' }} data-show-for-type="LJUP">
    <div class="form-section-heading"><div><h2>Pemilik dan lot tanah</h2><p>Nama pemilik atau pemaju dan lot tanah dalam kawasan Seberang Perai. Maklumat ini dicetak pada surat keputusan dan dipaparkan (secara ringkas) pada halaman pengesahan surat.</p></div></div>
    <div class="form-grid">
        <div class="field field-span-2">
            <label for="owner_name">Nama pemilik / pemaju</label>
            <input id="owner_name" name="owner_name" type="text" maxlength="255" value="{{ old('owner_name', $draft->owner_name ?? '') }}" autocomplete="organization">
            @error('owner_name')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <fieldset class="field field-span-2" data-lot-rows><legend>Lot tanah</legend>
            @foreach ($lotRows as $i => $lot)
                <div class="form-grid" data-lot-row>
                    <div class="field">
                        <label for="lots-{{ $i }}-lot_number">Nombor lot</label>
                        <input id="lots-{{ $i }}-lot_number" name="lots[{{ $i }}][lot_number]" type="text" maxlength="50" value="{{ $lot['lot_number'] ?? '' }}">
                        @error("lots.$i.lot_number")<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="lots-{{ $i }}-district">Daerah</label>
                        <select id="lots-{{ $i }}-district" name="lots[{{ $i }}][district]">
                            <option value="">Pilih daerah</option>
                            @foreach (array_keys($districts) as $district)
                                <option value="{{ $district }}" @selected(($lot['district'] ?? '') === $district)>{{ $district }}</option>
                            @endforeach
                        </select>
                        @error("lots.$i.district")<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="lots-{{ $i }}-mukim">Mukim</label>
                        <select id="lots-{{ $i }}-mukim" name="lots[{{ $i }}][mukim]">
                            <option value="">Pilih mukim</option>
                            @foreach ($districts as $district => $mukims)
                                <optgroup label="{{ $district }}">
                                    @foreach ($mukims as $mukim)
                                        <option value="{{ $mukim }}" @selected(($lot['mukim'] ?? '') === $mukim && ($lot['district'] ?? '') === $district)>{{ $mukim }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        @error("lots.$i.mukim")<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                </div>
            @endforeach
            @error('lots')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            <button type="button" class="button button-secondary" data-add-lot>Tambah lot</button>
        </fieldset>
    </div>
</section>
<script>(() => {
    const section = document.getElementById('pemilik-lot');
    const type = section?.closest('form')?.querySelector('select[name="application_type_id"]');
    if (!section) return;
    if (type) {
        const sync = () => { section.hidden = type.value !== section.dataset.showForType; };
        type.addEventListener('change', sync);
    }
    const rows = section.querySelector('[data-lot-rows]');
    section.querySelector('[data-add-lot]')?.addEventListener('click', () => {
        const all = rows.querySelectorAll('[data-lot-row]');
        if (all.length >= 50) return;
        const next = all[all.length - 1].cloneNode(true);
        const index = all.length;
        next.querySelectorAll('[name]').forEach((el) => {
            el.name = el.name.replace(/lots\[\d+\]/, `lots[${index}]`);
            el.id = el.id.replace(/lots-\d+-/, `lots-${index}-`);
            el.value = '';
        });
        next.querySelectorAll('label[for]').forEach((el) => { el.htmlFor = el.htmlFor.replace(/lots-\d+-/, `lots-${index}-`); });
        next.querySelectorAll('.field-error').forEach((el) => el.remove());
        all[all.length - 1].after(next);
    });
})();</script>
