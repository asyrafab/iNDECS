@extends('layouts.app')

@section('title', 'Kemaskini butiran · '.$application->application_reference)

@section('content')
    <div class="page-heading">
        <a href="{{ route('perancang.show', $application) }}" class="back-link"><x-icon name="arrow-left" /> Kembali ke rekod</a>
        <span class="eyebrow">{{ $application->application_reference }}</span>
        <h1>Kemaskini butiran permohonan</h1>
        <p>{{ $application->title }}. Semua bahagian adalah pilihan; perubahan direkodkan dalam jejak audit.</p>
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

    <form method="POST" action="{{ route('perancang.details.update', $application) }}" class="application-form">
        @csrf
        @method('PUT')

        <section class="form-card">
            <div class="section-number">01</div>
            <div class="form-section-heading">
                <div>
                    <h2>Tambahan permohonan</h2>
                    <p>Kategori KM: {{ $application->pkm->permission_category ?: '—' }}{{ $application->pkm->amendment_scope ? ' · '.$application->pkm->amendment_scope->label() : '' }}</p>
                </div>
            </div>
            @php $addons = (array) (old('directors_present') !== null ? old('pkm.additional_applications', []) : ($application->pkm->additional_applications ?? [])); @endphp
            <fieldset class="addon-choices">
                <legend>Pilih semua yang dipohon bersama</legend>
                @foreach (\App\Services\Perancang\PkmDetailFields::ADDITIONAL_APPLICATIONS as $code => $label)
                    <label class="checkbox-field"><input type="checkbox" name="pkm[additional_applications][]" value="{{ $code }}" @checked(in_array($code, $addons, true))><span>{{ $label }}</span></label>
                @endforeach
            </fieldset>
        </section>

        <section class="form-card">
            <div class="section-number">02</div>
            <div class="form-section-heading">
                <div>
                    <h2>Butiran permohonan</h2>
                    <p>Pemohon, data pembangunan, perihal tanah, zoning dan caj pemajuan.</p>
                </div>
            </div>
            @include('pkm.partials.details-fields', ['fields' => $fields, 'pkm' => $application->pkm,
                'groups' => $fields->groupsFor($application->pkm->permission_category)])
        </section>

        <div class="form-actions">
            <a href="{{ route('perancang.show', $application) }}" class="button button-ghost">Batal</a>
            <div>
                <button type="submit" class="button button-primary button-large">Simpan butiran <span><x-icon name="arrow-right" /></span></button>
            </div>
        </div>
    </form>
@endsection
