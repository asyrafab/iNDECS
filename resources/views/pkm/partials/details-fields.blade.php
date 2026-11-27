{{-- Workshop PRC-002: optional detail sections shared by registration and "Kemaskini butiran".
     $fields: PkmDetailFields, $pkm: ?PkmApplication, $groups: section definitions to show. --}}
@php
    $value = fn (string $name) => old('details.'.$name, $pkm?->getAttribute($name) instanceof \BackedEnum ? $pkm->getAttribute($name)->value : $pkm?->getAttribute($name));
    // After a validation error the posted rows win, even when the officer removed them all.
    $posted = old('directors_present') !== null;
    $directors = $posted ? old('directors', []) : ($pkm?->developer_director_list ?? []);
    $facilities = $posted ? old('facilities', []) : ($pkm ? $pkm->facilities->map(fn ($f) => $f->only(['id', 'name', 'facility_type', 'phase', 'units_required', 'units_provided', 'area_text']))->all() : []);
    $facilityTypes = \App\Services\Perancang\PkmDetailFields::FACILITY_TYPES;
@endphp

@foreach ($groups as $key => $group)
    <div class="detail-fields-group" id="butiran-{{ $key }}">
        <h3 class="subsection-title">{{ $group['title'] }} <span>Pilihan</span></h3>
        <p class="helper-text">{{ $group['help'] }}</p>
        <div class="form-grid">
            @foreach ($group['fields'] as $name => $field)
                <label class="field {{ $field['type'] === 'textarea' ? 'field-span-2' : '' }}">
                    <span>{{ $field['label'] }}</span>
                    @switch($field['type'])
                        @case('textarea')
                            <textarea name="details[{{ $name }}]" rows="2">{{ $value($name) }}</textarea>
                            @break
                        @case('select')
                            <select name="details[{{ $name }}]">
                                <option value="">Belum dinyatakan</option>
                                @foreach ($field['options'] as $option => $label)
                                    <option value="{{ $option }}" @selected((string) $value($name) === $option)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @break
                        @case('money')
                        @case('number')
                            <input type="number" step="0.01" min="0" name="details[{{ $name }}]" value="{{ $value($name) }}">
                            @break
                        @case('integer')
                            <input type="number" step="1" min="0" name="details[{{ $name }}]" value="{{ $value($name) }}">
                            @break
                        @default
                            <input name="details[{{ $name }}]" value="{{ $value($name) }}">
                    @endswitch
                </label>
            @endforeach
        </div>

        @if ($key === 'pemohon')
            <input type="hidden" name="directors_present" value="1">
            <div class="repeater-heading">
                <div>
                    <h3 class="subsection-title">Pengarah syarikat <span>Pilihan</span></h3>
                    <p class="helper-text">Nama dan alamat setiap pengarah seperti dalam Borang 49.</p>
                </div>
                <button type="button" class="button button-small button-secondary" data-repeater-add="directors"><x-icon name="plus" /> Tambah pengarah</button>
            </div>
            @if ($pkm?->developer_directors)
                <p class="helper-text">Rekod sedia ada (dibaca daripada brif): {{ $pkm->developer_directors }}</p>
            @endif
            <div data-repeater="directors">
                <div data-repeater-items>
                    @foreach ($directors as $index => $director)
                        <div class="repeater-row director-row" data-repeater-item>
                            <span class="row-number">{{ $loop->iteration }}</span>
                            <label class="field"><span>Nama pengarah</span><input name="directors[{{ $index }}][name]" value="{{ $director['name'] ?? '' }}"></label>
                            <label class="field"><span>Alamat pengarah</span><input name="directors[{{ $index }}][address]" value="{{ $director['address'] ?? '' }}"></label>
                            <button type="button" class="remove-row" data-repeater-remove aria-label="Buang pengarah"><x-icon name="x" /></button>
                        </div>
                    @endforeach
                </div>
                <template data-repeater-template>
                    <div class="repeater-row director-row" data-repeater-item>
                        <span class="row-number"></span>
                        <label class="field"><span>Nama pengarah</span><input name="directors[__INDEX__][name]"></label>
                        <label class="field"><span>Alamat pengarah</span><input name="directors[__INDEX__][address]"></label>
                        <button type="button" class="remove-row" data-repeater-remove aria-label="Buang pengarah"><x-icon name="x" /></button>
                    </div>
                </template>
            </div>
        @endif

        @if ($key === 'pembangunan')
            <input type="hidden" name="facilities_present" value="1">
            <div class="repeater-heading">
                <div>
                    <h3 class="subsection-title">Kemudahan awam &amp; tempat letak kenderaan <span>Pilihan</span></h3>
                    <p class="helper-text">Surau, taman permainan, TLK awam dan kemudahan lain yang disediakan.</p>
                </div>
                <button type="button" class="button button-small button-secondary" data-repeater-add="facilities"><x-icon name="plus" /> Tambah kemudahan</button>
            </div>
            <div data-repeater="facilities">
                <div data-repeater-items>
                    @foreach ($facilities as $index => $facility)
                        <div class="repeater-row facility-row" data-repeater-item>
                            <span class="row-number">{{ $loop->iteration }}</span>
                            @if (filled($facility['id'] ?? null))<input type="hidden" name="facilities[{{ $index }}][id]" value="{{ $facility['id'] }}">@endif
                            @if (filled($facility['phase'] ?? null))<input type="hidden" name="facilities[{{ $index }}][phase]" value="{{ $facility['phase'] }}">@endif
                            <label class="field"><span>Nama kemudahan</span><input name="facilities[{{ $index }}][name]" value="{{ $facility['name'] ?? '' }}"></label>
                            <label class="field"><span>Jenis</span>
                                <select name="facilities[{{ $index }}][facility_type]">
                                    @foreach ($facilityTypes + (filled($facility['facility_type'] ?? null) && ! isset($facilityTypes[$facility['facility_type']]) ? [$facility['facility_type'] => (string) str($facility['facility_type'])->replace('_', ' ')->title()] : []) as $type => $label)
                                        <option value="{{ $type }}" @selected(($facility['facility_type'] ?? '') === $type)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="field"><span>Diperlukan</span><input type="number" min="0" name="facilities[{{ $index }}][units_required]" value="{{ $facility['units_required'] ?? '' }}"></label>
                            <label class="field"><span>Disediakan</span><input type="number" min="0" name="facilities[{{ $index }}][units_provided]" value="{{ $facility['units_provided'] ?? '' }}"></label>
                            <label class="field"><span>Keluasan / butiran</span><input name="facilities[{{ $index }}][area_text]" value="{{ $facility['area_text'] ?? '' }}"></label>
                            <button type="button" class="remove-row" data-repeater-remove aria-label="Buang kemudahan"><x-icon name="x" /></button>
                        </div>
                    @endforeach
                </div>
                <template data-repeater-template>
                    <div class="repeater-row facility-row" data-repeater-item>
                        <span class="row-number"></span>
                        <label class="field"><span>Nama kemudahan</span><input name="facilities[__INDEX__][name]"></label>
                        <label class="field"><span>Jenis</span>
                            <select name="facilities[__INDEX__][facility_type]">
                                @foreach ($facilityTypes as $type => $label)<option value="{{ $type }}">{{ $label }}</option>@endforeach
                            </select>
                        </label>
                        <label class="field"><span>Diperlukan</span><input type="number" min="0" name="facilities[__INDEX__][units_required]"></label>
                        <label class="field"><span>Disediakan</span><input type="number" min="0" name="facilities[__INDEX__][units_provided]"></label>
                        <label class="field"><span>Keluasan / butiran</span><input name="facilities[__INDEX__][area_text]"></label>
                        <button type="button" class="remove-row" data-repeater-remove aria-label="Buang kemudahan"><x-icon name="x" /></button>
                    </div>
                </template>
            </div>
        @endif
    </div>
    @unless ($loop->last)<div class="form-divider"></div>@endunless
@endforeach
