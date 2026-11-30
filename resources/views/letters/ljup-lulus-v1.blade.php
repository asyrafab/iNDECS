{{-- KEJ-001: LJUP approval letter, template v1. Wording awaits JKEJ approval (config signing.templates.ljup-lulus-v1.approved). --}}
@extends('letters.partials.layout')
@section('body')
<p>Dengan hormatnya perkara di atas adalah dirujuk.</p>
<p>2. Dimaklumkan bahawa Pelan Lampu Jalan bagi permohonan di atas telah <strong>DILULUSKAN</strong>.</p>
@if (filled($letter['body'] ?? null))<div class="pre">{{ $letter['body'] }}</div>@endif
@if (filled($letter['conditions'] ?? null))
    <h2>Syarat kelulusan</h2>
    <div class="pre">{{ $letter['conditions'] }}</div>
@endif
@if (! empty($letter['plans']))
    <h2>Pelan dan dokumen yang diluluskan</h2>
    <table class="plans">
        <tr><th>Fail</th><th>Kod pengesahan</th><th>Catatan</th></tr>
        @foreach ($letter['plans'] as $plan)
            <tr><td>{{ $plan['file_name'] }}</td><td>{{ $plan['code'] ? \App\Services\Signing\VerificationCode::format($plan['code']) : '[Dijana semasa dikeluarkan]' }}</td><td>{{ $plan['kind'] === 'approved_plan' ? 'Ditandatangani secara digital' : 'Disenaraikan' }}</td></tr>
        @endforeach
    </table>
@endif
@endsection
