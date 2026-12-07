<!doctype html>
<html lang="ms">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title') · NADI</title>
    <link rel="icon" type="image/png" sizes="64x64" href="{{ asset('img/nadi-favicon.png') }}">
    <script src="{{ asset('js/theme.js') }}"></script>
    <link rel="stylesheet" href="{{ asset('css/indecs.css') }}">
    <link rel="stylesheet" href="{{ asset('css/nadi-hall.css') }}">
    @yield('assets')
</head>
<body class="@yield('nadi-body-class', 'nadi-workspace-theme')">
    @yield('content')
</body>
</html>
