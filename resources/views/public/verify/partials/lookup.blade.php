<form method="POST" action="{{ route('verify.lookup') }}" class="panel-stack" aria-label="Semak kod pengesahan">
    @csrf
    <label class="field"><span>Kod pengesahan (12 aksara)</span>
        <input name="code" required maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="ABCD-EFGH-JKMN" value="{{ old('code') }}">
    </label>
    <div><button class="button button-primary" type="submit"><x-icon name="search" />Semak</button></div>
</form>
