@extends('layouts.verify')
@section('title', 'Sahkan dokumen')
@section('content')
<section class="content-card panel-stack" aria-labelledby="verify-title">
    <h1 id="verify-title">Sahkan dokumen</h1>
    <p>Masukkan kod pengesahan yang dicetak pada surat atau pelan yang dikeluarkan melalui iNDECS, atau imbas kod QR pada dokumen tersebut.</p>
    @include('public.verify.partials.lookup')
    <p class="muted">Pelayar web tidak memaparkan tandatangan digital. Buka fail dalam Adobe Acrobat Reader atau gunakan halaman ini untuk menyemak fail.</p>
</section>
@endsection
