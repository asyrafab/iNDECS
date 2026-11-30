@extends('layouts.app')

@section('title', 'Tetapan Perancang')

@section('content')
    <div class="page-heading">
        <span class="eyebrow">iNDECS Planning · Jabatan Perancang Bandar</span>
        <h1>Tetapan Perancang</h1>
        <p>Giliran PIC mengikut daerah dan tempoh pemasa yang digunakan apabila Unit OSC mengaktifkan permohonan PKM.</p>
    </div>

    @if ($errors->any())
        <div class="alert alert-error validation-summary" role="alert">
            <x-icon name="circle-alert" />
            <div><strong>Sila semak maklumat yang dimasukkan.</strong><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        </div>
    @endif

    <section class="content-card detail-card">
        <div class="card-heading">
            <div>
                <span class="eyebrow">Giliran PIC</span>
                <h2>Pegawai PIC mengikut daerah</h2>
            </div>
        </div>
        <p class="helper-text">Setiap pengaktifan diberikan kepada pegawai seterusnya mengikut susunan dan kembali kepada pegawai pertama selepas pegawai terakhir. Pegawai yang tidak aktif dilangkau. Tambah pegawai dengan nombor kakitangan MBSP: hanya pegawai Jabatan Perancang Bandar yang masih berkhidmat boleh ditambah, dan akaun iNDECS didaftarkan jika belum ada.</p>

        <div class="rotation-grid">
            @foreach ($districts as $key => $district)
                @php
                    $rows = $members->get($district, collect());
                    $lookup = session('staff_lookup');
                    $lookup = ($lookup['district'] ?? null) === $key ? $lookup : null;
                    $staffNumber = old('district_key') === $key ? old('staff_number') : ($lookup['staff_number'] ?? '');
                @endphp
                <div class="rotation-card">
                    <h3 class="subsection-title">{{ $district }}</h3>
                    <p class="helper-text">Seterusnya: <strong>{{ $next[$key]?->name ?? 'tiada pegawai aktif' }}</strong></p>
                    <form method="POST" action="{{ route('perancang.settings.rotation', $key) }}" class="application-form rotation-members">
                        @csrf
                        @method('PUT')
                        @forelse ($rows as $index => $row)
                            <div class="rotation-row">
                                <input type="hidden" name="members[{{ $index }}][user_id]" value="{{ $row->user_id }}">
                                <label class="field rotation-order"><span>Susunan</span><input type="number" min="0" max="999" name="members[{{ $index }}][sort_order]" value="{{ $row->sort_order }}"></label>
                                <span class="rotation-name">{{ $names[$row->user_id] ?? 'Pegawai #'.$row->user_id }}</span>
                                <label class="checkbox-field"><input type="hidden" name="members[{{ $index }}][is_active]" value="0"><input type="checkbox" name="members[{{ $index }}][is_active]" value="1" @checked($row->is_active)><span>Aktif</span></label>
                                <button type="submit" class="button button-ghost button-small" name="remove" value="{{ $row->user_id }}" data-remove-member="{{ $index }}">Buang</button>
                            </div>
                        @empty
                            <p class="muted">Belum ada pegawai. Pengaktifan bagi daerah ini akan disekat.</p>
                        @endforelse
                        @if ($rows->isNotEmpty())
                            <button type="submit" class="button button-secondary">Simpan giliran</button>
                        @endif
                    </form>

                    <form method="POST" action="{{ route('perancang.settings.rotation.lookup', $key) }}" class="application-form rotation-lookup">
                        @csrf
                        <input type="hidden" name="district_key" value="{{ $key }}">
                        <label class="field">
                            <span>Tambah pegawai: No. kakitangan MBSP</span>
                            <input type="text" name="staff_number" value="{{ $staffNumber }}" inputmode="numeric" pattern="[0-9]*" maxlength="30" autocomplete="off" required>
                        </label>
                        <button type="submit" class="button button-ghost">Semak</button>
                    </form>
                    @if (old('district_key') === $key)
                        @error('staff_number')<p class="staff-lookup-refused" role="alert">{{ $message }}</p>@enderror
                    @endif

                    @if ($lookup)
                        <div class="staff-lookup" aria-live="polite">
                            <dl class="staff-lookup-details">
                                <dt>Nama</dt><dd>{{ $lookup['name'] }}</dd>
                                <dt>Jawatan</dt><dd>{{ $lookup['post'] ?: '-' }}</dd>
                                <dt>Jabatan MBSP</dt><dd>{{ $lookup['department'] ?: '-' }}</dd>
                                <dt>Status</dt><dd>{{ $lookup['status'] ?: '-' }}</dd>
                                <dt>Akaun iNDECS</dt><dd>{{ $lookup['has_account'] ? 'Sudah ada' : 'Akan didaftarkan sebagai Pegawai Perancang' }}</dd>
                                @unless ($lookup['has_account'])<dt>E-mel</dt><dd>{{ ($lookup['needs_email'] ?? false) ? 'Tiada dalam MBSP' : 'Daripada MBSP' }}</dd>@endunless
                            </dl>
                            @if ($lookup['eligible'])
                                <form method="POST" action="{{ route('perancang.settings.rotation.add', $key) }}">
                                    @csrf
                                    <input type="hidden" name="district_key" value="{{ $key }}">
                                    <input type="hidden" name="staff_number" value="{{ $lookup['staff_number'] }}">
                                    @if ($lookup['needs_email'] ?? false)
                                        <label class="field">
                                            <span>E-mel rasmi pegawai <small>(tiada dalam MBSP)</small></span>
                                            <input type="email" name="email" value="{{ old('email') }}" placeholder="nama{{ \App\Services\Perancang\RotationStaffRegistrar::OFFICIAL_EMAIL_DOMAIN }}" maxlength="255" autocomplete="off" required>
                                        </label>
                                    @endif
                                    <button type="submit" class="button button-secondary">Tambah ke giliran</button>
                                </form>
                            @else
                                <p class="staff-lookup-refused" role="status">{{ $lookup['reason'] }}</p>
                            @endif
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    </section>

    <section class="content-card detail-card">
        <div class="card-heading">
            <div>
                <span class="eyebrow">Pemasa</span>
                <h2>Tempoh sasaran (hari bekerja)</h2>
            </div>
        </div>
        <p class="helper-text">Bagi setiap permohonan, tempoh paling panjang antara Kategori KM dan tambahan permohonannya digunakan. Cuti umum dalam kalendar iNDECS tidak dikira. Nilai yang belum disahkan ialah nilai sementara.</p>
        <form method="POST" action="{{ route('perancang.settings.timers') }}" class="application-form">
            @csrf
            @method('PUT')
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Jenis</th><th>Nama</th><th>Hari bekerja</th><th>Disahkan</th></tr></thead>
                    <tbody>
                        @foreach ($timers as $timer)
                            <tr>
                                <td>{{ $timer->scope === 'category' ? 'Kategori KM' : 'Tambahan permohonan' }}</td>
                                <td>{{ $timer->label }}</td>
                                <td><input type="number" min="1" max="730" name="timers[{{ $timer->id }}][working_days]" value="{{ old('timers.'.$timer->id.'.working_days', $timer->working_days) }}" aria-label="Hari bekerja {{ $timer->label }}" class="timer-days"></td>
                                <td>
                                    <label class="checkbox-field">
                                        <input type="hidden" name="timers[{{ $timer->id }}][is_confirmed]" value="0">
                                        <input type="checkbox" name="timers[{{ $timer->id }}][is_confirmed]" value="1" @checked($timer->is_confirmed)>
                                        <span>{{ $timer->is_confirmed ? 'Disahkan' : 'Belum disahkan' }}</span>
                                    </label>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <button type="submit" class="button button-primary">Simpan tempoh</button>
        </form>
    </section>
@endsection
