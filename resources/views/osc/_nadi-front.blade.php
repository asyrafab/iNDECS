@php
    $showLogin = $loginPage || $errors->any();
    $identifier = $localLogin ? old('staff_number') ?? old('email') : old('staff_number');
@endphp
<div class="nadi-front" data-nadi-front @if ($loginPage) data-login-page @endif>
    <div class="nadi-front-media" aria-hidden="true">
        <video data-nadi-video muted loop autoplay playsinline preload="auto"
            poster="{{ asset(config('nadi.front_poster')) }}"
            src="{{ asset(config('nadi.front_video')) }}"></video>
    </div>

    <header class="nadi-front-header">
        <a class="nadi-front-crest-link" href="https://www.mbsp.gov.my/" aria-label="Laman rasmi Majlis Bandaraya Seberang Perai">
            <img src="{{ asset('img/mbsp-logo.svg') }}" alt="Majlis Bandaraya Seberang Perai" class="nadi-front-crest">
        </a>
        {{-- Temporary: points at the local iNDECS portal until the production URL is confirmed. --}}
        <a class="nadi-front-parent-brand" href="http://localhost:8000/" aria-label="iNDECS">
            <x-mark class="mark-reversed" />
            <span>iNDECS</span>
        </a>
    </header>

    <main class="nadi-front-hero">
        <svg class="nadi-icon nadi-icon-animated" viewBox="0 0 256 256" width="256" height="256" aria-hidden="true" focusable="false">
            <defs>
                <mask id="nadi-hero-arc-notches">
                    <rect width="256" height="256" fill="white" />
                    <circle cx="59.5" cy="51.6" r="22.5" fill="black" />
                    <circle cx="111.3" cy="217.7" r="22.5" fill="black" />
                    <circle cx="211.8" cy="162.1" r="21.5" fill="black" />
                </mask>
            </defs>
            <rect class="nadi-mark-box nadi-mark-light" x="103" y="101" width="46.5" height="47.5" />
            <g class="nadi-mark-arcs" mask="url(#nadi-hero-arc-notches)">
                <path class="nadi-mark-light" d="M 43.0 145.2 A 85.5 85.5 0 0 1 130.5 39.1 L 128.9 70.1 A 54.5 54.5 0 0 0 73.1 137.7 Z" />
                <path class="nadi-mark-light" d="M 155.2 204.8 A 85.5 85.5 0 0 1 47.9 159.3 L 76.2 146.7 A 54.5 54.5 0 0 0 144.6 175.7 Z" />
                <path class="nadi-mark-mid" d="M 207.3 98.1 A 85.5 85.5 0 0 1 167.5 199.3 L 152.4 172.2 A 54.5 54.5 0 0 0 177.8 107.7 Z" />
            </g>
            <circle class="nadi-mark-dot nadi-mark-dot-1 nadi-mark-light" cx="59.5" cy="51.6" r="18" />
            <circle class="nadi-mark-dot nadi-mark-dot-2 nadi-mark-light" cx="111.3" cy="217.7" r="18" />
            <circle class="nadi-mark-dot nadi-mark-dot-3 nadi-mark-mid" cx="211.8" cy="162.1" r="17.2" />
        </svg>
        <div class="nadi-front-wordmark">
            <h1>NADI</h1>
            @unless ($loginPage)
                <span lang="en">by iNDECS</span>
            @endunless
        </div>
        <p class="nadi-front-acronym" lang="en">Navigation, Analysis, Decisions &amp; Intelligence</p>
        <h2>Ruang mesyuarat OSC</h2>
        <p class="nadi-front-description">Akses agenda, kertas pembentangan, pelan dan keputusan mesyuarat Jawatankuasa OSC.</p>
        <form class="nadi-login-launch" method="GET" action="{{ route('nadi.login') }}" data-nadi-login-launch>
            <button class="button nadi-front-action" type="submit" data-nadi-login-open>
                <span>Log masuk kakitangan</span>
                <x-icon name="arrow-right" />
            </button>
        </form>
    </main>

    <div class="nadi-front-veil" data-nadi-veil aria-hidden="true"></div>
    <dialog class="nadi-login-dialog" data-nadi-login aria-labelledby="nadi-login-heading" @if ($showLogin) open @endif>
        <header class="nadi-login-header">
            <div class="nadi-login-brand">
                <x-nadi-icon />
                <strong>NADI</strong>
            </div>
            <a class="button nadi-login-close" href="{{ route('nadi.home') }}" data-nadi-login-close aria-label="Tutup">
                <x-icon name="x" />
            </a>
        </header>
        <h2 id="nadi-login-heading">Log masuk kakitangan</h2>

        @if ($errors->any())
            <div class="alert alert-error nadi-login-errors" id="nadi-login-errors" role="alert">
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form class="nadi-login-form" method="POST" action="{{ route('nadi.login.store') }}">
            @csrf
            <label class="field">
                <span>{{ $localLogin ? 'ID pengguna atau emel' : 'Nombor kakitangan' }}</span>
                <input type="text" name="{{ $localLogin ? 'email' : 'staff_number' }}"
                    value="{{ is_string($identifier) ? $identifier : '' }}"
                    autocomplete="username" required autofocus
                    @if ($localLogin) maxlength="255" @else inputmode="numeric" pattern="[0-9]{1,30}" maxlength="30" @endif
                    @if ($errors->hasAny(['email', 'staff_number'])) aria-invalid="true" aria-describedby="nadi-login-errors" @endif>
            </label>
            <label class="field">
                <span>Kata laluan</span>
                <input type="password" name="password" autocomplete="current-password" required
                    @error('password') aria-invalid="true" aria-describedby="nadi-login-errors" @enderror>
            </label>
            <button class="button nadi-front-action" type="submit">
                <span>Log masuk NADI</span>
                <x-icon name="arrow-right" />
            </button>
        </form>
    </dialog>
</div>
