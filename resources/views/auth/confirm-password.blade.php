@extends('layouts.app')
@section('title', 'Sahkan kata laluan')
@section('content')
<article class="content-card panel-stack" aria-labelledby="confirm-password-title">
    <header>
        <h1 id="confirm-password-title">Sahkan kata laluan</h1>
        <p>Sahkan kata laluan anda untuk meneruskan. Tindakan ini mengeluarkan atau membatalkan dokumen rasmi.</p>
    </header>
    <form method="POST" action="{{ route('password.confirm.store') }}" class="panel-stack">
        @csrf
        <label class="field"><span>{{ $usesMbsp ? 'Kata laluan MBSP' : 'Kata laluan' }}</span>
            <input type="password" name="password" required autocomplete="current-password" autofocus>
        </label>
        @error('password')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        <div><button class="button button-primary" type="submit"><x-icon name="check" />Sahkan</button></div>
    </form>
</article>
@endsection
