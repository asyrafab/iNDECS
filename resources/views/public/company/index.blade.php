@extends('layouts.portal')
@section('title', 'Syarikat')
@section('content')
@php($bag = $errors->getBag('company'))
    <h1>Syarikat</h1>
    <p>Sertai syarikat PSP atau pemaju anda untuk menguruskan permohonan bersama rakan sekerja. Seorang pengguna hanya boleh menyertai satu syarikat.</p>
    @if ($bag->any())<div class="alert alert-error" role="alert">{{ $bag->first() }}</div>@endif

    @if ($membership === null)
        <section class="public-section" aria-labelledby="daftar-syarikat">
            <h2 id="daftar-syarikat">Daftar syarikat</h2>
            <p>Anda akan menjadi pentadbir syarikat dan meluluskan rakan sekerja yang memohon untuk menyertai.</p>
            <form method="POST" class="public-form" action="{{ route('portal.company.register') }}">
                @csrf
                <fieldset class="addon-choices"><legend>Jenis syarikat</legend>
                    @foreach (\App\Models\Company::TYPE_LABELS as $value => $label)
                        <label class="checkbox-field"><input type="radio" name="type" value="{{ $value }}" @checked(old('type') === $value) required><span>{{ $label }}</span></label>
                    @endforeach
                </fieldset>
                <label class="field"><span>Nama syarikat</span><input name="name" maxlength="255" required value="{{ old('name') }}" autocomplete="organization"></label>
                <label class="field"><span>Nombor pendaftaran SSM</span><input name="ssm_number" maxlength="20" required value="{{ old('ssm_number') }}" placeholder="202001012345" autocomplete="off"></label>
                <button class="button button-primary">Daftar syarikat</button>
            </form>
        </section>
        <section class="public-section" aria-labelledby="sertai-syarikat">
            <h2 id="sertai-syarikat">Sertai syarikat</h2>
            <p>Masukkan nombor SSM syarikat anda. Pentadbir syarikat perlu meluluskan permohonan anda.</p>
            <form method="POST" class="public-form" action="{{ route('portal.company.join') }}">
                @csrf
                <label class="field"><span>Nombor pendaftaran SSM</span><input name="ssm_number" maxlength="20" required autocomplete="off"></label>
                <button class="button button-secondary">Mohon menyertai</button>
            </form>
        </section>
    @elseif ($membership->status === 'pending')
        <section class="public-section">
            <h2>{{ $membership->company->name }}</h2>
            <p>Menunggu kelulusan pentadbir {{ $membership->company->name }}.</p>
            <form method="POST" action="{{ route('portal.company.leave') }}">@csrf<button class="button button-secondary">Batalkan permohonan</button></form>
        </section>
    @else
        <section class="public-section">
            <h2>{{ $membership->company->name }}</h2>
            <dl class="public-details">
                <dt>Jenis</dt><dd>{{ $membership->company->typeLabel() }}</dd>
                <dt>Nombor SSM</dt><dd>{{ $membership->company->ssm_number }}</dd>
                <dt>Peranan anda</dt><dd>{{ $membership->role === 'admin' ? 'Pentadbir' : 'Ahli' }}</dd>
                <dt>Status</dt><dd>{{ \App\Models\Company::STATUS_LABELS[$membership->company->status] ?? $membership->company->status }}</dd>
            </dl>
        </section>
        <section class="public-section" aria-labelledby="ahli-syarikat">
            <h2 id="ahli-syarikat">Ahli</h2>
            <ul class="plain-list">
                @foreach ($members as $member)
                    <li class="panel-stack">
                        <div><strong>{{ $member->user->name }}</strong> · {{ $member->user->email }} ·
                            @if ($member->status === 'pending')<span class="status-badge status-pending">Menunggu kelulusan</span>
                            @else{{ $member->role === 'admin' ? 'Pentadbir' : 'Ahli' }}@endif
                        </div>
                        @if ($isAdmin)
                            <div>
                                @if ($member->status === 'pending')
                                    <form method="POST" action="{{ route('portal.company.approve', $member->id) }}" class="inline-form">@csrf<button class="button button-primary button-small">Luluskan</button></form>
                                    <form method="POST" action="{{ route('portal.company.reject', $member->id) }}" class="inline-form">@csrf<button class="button button-secondary button-small">Tolak</button></form>
                                @elseif ((int) $member->user_id !== (int) auth()->id())
                                    <form method="POST" action="{{ route('portal.company.role', $member->id) }}" class="inline-form">@csrf
                                        <input type="hidden" name="role" value="{{ $member->role === 'admin' ? 'member' : 'admin' }}">
                                        <button class="button button-ghost button-small">{{ $member->role === 'admin' ? 'Jadikan ahli' : 'Jadikan pentadbir' }}</button></form>
                                    <form method="POST" action="{{ route('portal.company.remove', $member->id) }}" class="inline-form">@csrf<button class="button button-ghost button-small">Keluarkan</button></form>
                                @endif
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
        <form method="POST" action="{{ route('portal.company.leave') }}">@csrf<button class="button button-secondary">Keluar daripada syarikat</button></form>
    @endif
@endsection
