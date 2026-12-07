@extends('osc.nadi-shell')
@section('title', $screen === 'login' ? 'Log masuk' : 'Ruang mesyuarat')
@if ($screen === 'login' || ! $actor)
    @section('nadi-body-class', '')
    @section('assets')
        <link rel="stylesheet" href="{{ asset('css/nadi-front.css') }}">
        <script src="{{ asset('js/nadi-front.js') }}" defer></script>
    @endsection
@endif
@section('content')
@if ($screen === 'login' || ! $actor)
    @include('osc._nadi-front', ['loginPage' => $screen === 'login'])
@else
<main class="nadi-entry">
    <header class="nadi-entry-header">
        @include('osc._nadi-brand')
        <form method="POST" action="{{ route('nadi.logout') }}">
            @csrf
            <button type="submit" class="button button-secondary">Log keluar</button>
        </form>
    </header>

    @if (! $access)
        <section class="content-card">
            <h1>Akses NADI</h1>
            <p>Akaun ini belum diberikan akses kepada mesyuarat NADI.</p>
        </section>
    @else
        <section class="content-card nadi-entry-meetings" aria-labelledby="nadi-meetings-heading">
            <div><h1 id="nadi-meetings-heading">Mesyuarat OSC</h1><p class="muted">{{ $actor->name }}</p></div>
            <ul class="nadi-meeting-list">
                @forelse ($meetings as $meeting)
                    <li>
                        <div>
                            <h2>{{ $meeting->number }}</h2>
                            <p class="muted">{{ \App\Services\Osc\OscTime::format($meeting->scheduled_at) }} · {{ $meeting->venue }}</p>
                        </div>
                        <div class="nadi-decision-actions">
                            <a href="{{ route('nadi.hall.show', $meeting) }}" class="button button-secondary">Buka mesyuarat</a>
                            @if ($manager && $meeting->members->contains('role', $secretaryRole))
                                <a href="{{ route('nadi.hall.show', ['meeting' => $meeting, 'mode' => 'kawalan']) }}" class="button button-secondary">Kawalan dewan</a>
                            @endif
                            @if ($meeting->members->contains('role', $stenoRole))
                                <a href="{{ route('nadi.minutes.show', $meeting) }}" class="button button-primary">Draf minit STENO</a>
                            @endif
                        </div>
                    </li>
                @empty
                    <li>Tiada mesyuarat dengan agenda diterbitkan untuk akaun ini.</li>
                @endforelse
            </ul>
            @if ($meetings->hasPages())
                <nav class="nadi-decision-actions" aria-label="Halaman mesyuarat">
                    @if ($meetings->previousPageUrl())<a class="button button-secondary" href="{{ $meetings->previousPageUrl() }}">Sebelumnya</a>@endif
                    @if ($meetings->nextPageUrl())<a class="button button-secondary" href="{{ $meetings->nextPageUrl() }}">Seterusnya</a>@endif
                </nav>
            @endif
        </section>
    @endif
</main>
@endif
@endsection
