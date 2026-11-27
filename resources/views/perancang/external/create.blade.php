@extends('layouts.app')

@section('title', 'Daftar rekod luar MBSP')

@section('content')
    <div class="page-heading">
        <a href="{{ route('perancang.external.index') }}" class="back-link"><x-icon name="arrow-left" /> Kembali ke senarai</a>
        <span class="eyebrow">Rekod luar MBSP</span>
        <h1>Daftar Rundingan 20A / Pengecualian PKM</h1>
        <p>Rekod keputusan yang dibuat di luar MBSP. Tiada rujukan PKM, aliran kerja atau bayaran dijana.</p>
    </div>

    @if ($errors->any())
        <div class="alert alert-error validation-summary" role="alert">
            <x-icon name="circle-alert" />
            <div>
                <strong>Sila semak maklumat yang dimasukkan.</strong>
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    <form method="POST" action="{{ route('perancang.external.store') }}" enctype="multipart/form-data" class="application-form">
        @csrf
        <section class="form-card">
            <div class="section-number">01</div>
            <div class="form-section-heading">
                <div>
                    <h2>Maklumat rekod</h2>
                    <p>Salin daripada surat keputusan atau rundingan.</p>
                </div>
                <span class="required-note">* Wajib diisi</span>
            </div>
            <div class="form-grid">
                <label class="field">
                    <span>Jenis rekod <b>*</b></span>
                    <select name="kind" required>
                        <option value="">Pilih jenis</option>
                        @foreach (\App\Models\ExternalPlanningRecord::KINDS as $value => $label)
                            <option value="{{ $value }}" @selected(old('kind') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="field">
                    <span>No. rujukan <b>*</b></span>
                    <input name="reference" value="{{ old('reference') }}" required maxlength="160">
                </label>
                <label class="field field-span-2">
                    <span>Tajuk cadangan <b>*</b></span>
                    <input name="title" value="{{ old('title') }}" required maxlength="500">
                </label>
                <label class="field">
                    <span>Pihak berkuasa / agensi</span>
                    <input name="issuing_body" value="{{ old('issuing_body') }}" placeholder="Contoh: Kementerian, PBN, JPBD Negeri">
                </label>
                <label class="field">
                    <span>Tarikh keputusan / surat</span>
                    <input type="date" name="decision_date" value="{{ old('decision_date') }}">
                </label>
                <label class="field field-span-2">
                    <span>Lokasi / lot</span>
                    <textarea name="location" rows="2">{{ old('location') }}</textarea>
                </label>
                <label class="field">
                    <span>Mukim</span>
                    <input name="mukim" value="{{ old('mukim') }}">
                </label>
                <label class="field">
                    <span>Surat (PDF / imej, maks. 20 MB)</span>
                    <input type="file" name="letter" accept=".pdf,.jpg,.jpeg,.png">
                </label>
                <label class="field field-span-2">
                    <span>Catatan</span>
                    <textarea name="notes" rows="3">{{ old('notes') }}</textarea>
                </label>
            </div>
        </section>

        <div class="form-actions">
            <a href="{{ route('perancang.external.index') }}" class="button button-ghost">Batal</a>
            <div>
                <button type="submit" class="button button-primary button-large">Simpan rekod <span><x-icon name="arrow-right" /></span></button>
            </div>
        </div>
    </form>
@endsection
