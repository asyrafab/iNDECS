@extends('layouts.verify')
@section('title', 'Kod tidak dijumpai')
@section('content')
<section class="content-card panel-stack" aria-labelledby="verify-title">
    <h1 id="verify-title">Kod tidak dijumpai</h1>
    <p>Tiada dokumen rasmi iNDECS dengan kod <strong>{{ $code }}</strong>. Semak semula kod pada dokumen. Dokumen tanpa kod yang sah tidak boleh dianggap sebagai dokumen rasmi MBSP.</p>
    @include('public.verify.partials.lookup')
</section>
@endsection
