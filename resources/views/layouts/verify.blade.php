{{-- KEJ-001: public verification pages. No login, no assistant panel, no referrer leakage. --}}
<!DOCTYPE html>
<html lang="ms">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><meta name="robots" content="noindex">
    <title>@yield('title', 'Sahkan dokumen') · iNDECS MBSP</title>
    <link rel="icon" href="{{ asset('img/indecs-mark.svg') }}" type="image/svg+xml">
    <script src="{{ asset('js/theme.js') }}"></script><link rel="stylesheet" href="{{ asset('css/indecs.css') }}">
</head>
<body class="public-page">
    <a class="skip-link" href="#main-content">Langkau ke kandungan</a>
    <header class="public-header">
        <a href="{{ route('verify.index') }}" class="public-brand" aria-label="Pengesahan dokumen iNDECS"><img src="{{ asset('img/mbsp-logo.svg') }}" alt="Majlis Bandaraya Seberang Perai" class="public-crest"><span class="public-wordmark"><x-mark /><span>iNDECS<small>Pengesahan dokumen</small></span></span></a>
        <div class="public-header-actions">@include('partials.theme-control')</div>
    </header>
    <div class="public-workspace"><main class="public-shell" id="main-content" tabindex="-1">
        @if ($errors->any())<div class="alert alert-error" role="alert">{{ $errors->first() }}</div>@endif
        @yield('content')
        <footer class="workspace-footer"><x-mark class="mark-small" /><span>Majlis Bandaraya Seberang Perai · iNDECS</span></footer>
    </main></div>
    @stack('scripts')
</body>
</html>
