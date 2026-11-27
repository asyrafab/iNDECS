@extends('layouts.app')

@section('title', $record->reference.' · Rekod luar MBSP')

@section('content')
    <div class="page-heading">
        <a href="{{ route('perancang.external.index') }}" class="back-link"><x-icon name="arrow-left" /> Kembali ke senarai</a>
        <span class="eyebrow">{{ $record->kindLabel() }}</span>
        <h1>{{ $record->reference }}</h1>
        <p>{{ $record->title }}</p>
    </div>

    <section class="content-card detail-card">
        <div class="card-heading">
            <div>
                <span class="eyebrow">Rekod luar MBSP</span>
                <h2>Maklumat rekod</h2>
            </div>
        </div>
        <dl class="detail-grid">
            <div><dt>Jenis rekod</dt><dd>{{ $record->kindLabel() }}</dd></div>
            <div><dt>No. rujukan</dt><dd>{{ $record->reference }}</dd></div>
            <div><dt>Pihak berkuasa / agensi</dt><dd>{{ $record->issuing_body ?: '—' }}</dd></div>
            <div><dt>Tarikh keputusan / surat</dt><dd>{{ $record->decision_date?->format('d/m/Y') ?? '—' }}</dd></div>
            <div class="detail-span-2"><dt>Lokasi / lot</dt><dd>{{ $record->location ?: '—' }}</dd></div>
            <div><dt>Mukim</dt><dd>{{ $record->mukim ?: '—' }}</dd></div>
            <div><dt>Surat</dt><dd>
                @if ($record->letter_path)
                    <a href="{{ route('perancang.external.letter', $record) }}">{{ $record->letter_original_name }}</a>
                @else
                    Tiada surat dimuat naik
                @endif
            </dd></div>
            <div class="detail-span-2"><dt>Catatan</dt><dd>{{ $record->notes ?: '—' }}</dd></div>
            <div><dt>Didaftarkan oleh</dt><dd>{{ $record->creator?->name ?? '—' }}</dd></div>
            <div><dt>Tarikh didaftarkan</dt><dd>{{ $record->created_at->format('d/m/Y H:i') }}</dd></div>
        </dl>
    </section>
@endsection
