{{-- KEJ-001: LJUP refusal letter, template v1. Wording awaits JKEJ approval (config signing.templates.ljup-tolak-v1.approved). --}}
@extends('letters.partials.layout')
@section('body')
<p>Dengan hormatnya perkara di atas adalah dirujuk.</p>
<p>2. Dukacita dimaklumkan bahawa Pelan Lampu Jalan bagi permohonan di atas <strong>TIDAK DILULUSKAN</strong> atas sebab-sebab berikut:</p>
@if (filled($letter['body'] ?? null))<div class="pre">{{ $letter['body'] }}</div>@endif
@endsection
