@php
    // Register, one-time email access and password reset share the home login card's look (owner, 2026-11-20).
    $title = match ($page) { 'register' => 'Daftar akaun awam', 'email' => 'Akses tanpa pendaftaran', 'forgot' => 'Tetapkan semula kata laluan', default => 'Log masuk awam' };
    $intro = match ($page) {
        'register' => 'Daftar dengan emel yang boleh diakses. Pautan pengesahan akan dihantar ke emel tersebut.',
        'email' => 'Masukkan emel untuk menerima pautan akses sekali guna.',
        'forgot' => 'Masukkan emel akaun anda untuk menerima pautan tetapan semula kata laluan.',
        default => 'Log masuk dengan akaun awam anda.',
    };
@endphp
<!DOCTYPE html>
<html lang="ms">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title }} · iNDECS</title>
    <link rel="icon" href="{{ asset('img/indecs-mark.svg') }}" type="image/svg+xml">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <script src="{{ asset('js/theme.js') }}"></script>
    <link rel="stylesheet" href="{{ asset('css/indecs.css') }}">
</head>
<body class="welcome-access-page">
    <a class="skip-link" href="#main-content">Langkau ke kandungan</a>
    @include('partials.welcome-topography')
    <main class="welcome-login-dialog welcome-login-card" id="main-content" tabindex="-1" data-login-tab="public">
        <div class="welcome-login-layout">
            <div class="welcome-login-content">
                <a class="icon-button welcome-panel-close" href="{{ route('home') }}" aria-label="Kembali ke laman utama"><x-icon name="x" /></a>
                <span class="eyebrow">Akses iNDECS</span>
                <h1>{{ $title }}</h1>
                <p class="welcome-login-intro">{{ $intro }}</p>
                @if ($errors->any())
                    <div class="alert alert-error" role="alert">{{ $errors->first() }}</div>
                @elseif (session('status'))
                    <div class="alert alert-success" role="status">{{ session('status') }}</div>
                @endif
                <form class="public-form" method="POST" action="{{ match ($page) { 'register' => route('portal.register.store'), 'email' => route('portal.email.send', 'login'), 'forgot' => route('portal.email.send', 'reset'), default => route('portal.login.store') } }}">
                    @csrf
                    @if ($page === 'register')
                        <label class="field" for="access-name"><span>Nama penuh</span><input id="access-name" name="name" value="{{ old('name') }}" autocomplete="name" maxlength="255" required></label>
                    @endif
                    <label class="field" for="access-email"><span>Emel</span><input id="access-email" type="email" name="email" value="{{ old('email') }}" autocomplete="email" maxlength="255" required autofocus></label>
                    @if ($page === 'register')
                        <label class="field" for="access-password"><span>Kata laluan (minimum 12 aksara)</span><input id="access-password" type="password" name="password" autocomplete="new-password" minlength="12" required></label>
                        <label class="field" for="access-password-confirmation"><span>Sahkan kata laluan</span><input id="access-password-confirmation" type="password" name="password_confirmation" autocomplete="new-password" minlength="12" required></label>
                    @endif
                    <button class="button button-primary" type="submit">{{ $page === 'register' ? 'Daftar' : 'Hantar pautan emel' }} <x-icon name="arrow-right" /></button>
                    <div class="welcome-login-links">
                        <a href="{{ route('portal.login') }}">Sudah ada akaun? Log masuk</a>
                        @if ($page === 'email')
                            <a href="{{ route('portal.register') }}">Daftar pengguna</a>
                        @else
                            <a href="{{ route('portal.email') }}">Akses sekali melalui emel</a>
                        @endif
                    </div>
                </form>
            </div>
            <div class="welcome-login-portrait" aria-hidden="true">
                <img src="{{ asset('img/login/public-users-v2.png') }}" alt="" width="793" height="1983" decoding="async">
            </div>
        </div>
    </main>
</body>
</html>
