@php
    $exportRoute ??= $department.'.export';
    $exportFilters ??= ['search', 'type', 'status', 'category', 'year', 'boundary_status', 'sort', 'direction'];
@endphp
<details class="catalogue-tools" @if ($errors->has('columns') || $errors->has('columns.*')) open @endif>
    <summary><x-icon name="download" />Muat turun Excel · pilih lajur<x-icon name="chevron-down" /></summary>
    <form method="GET" action="{{ route($exportRoute) }}" class="application-form">
        <p class="muted">Semua rekod mengikut penapis dan skop akses anda. Pilih lajur yang hendak dipaparkan; butiran berulang disimpan dalam sel yang sama. Butiran yang panjang disambung dalam helaian Butiran lanjutan. Data yang tidak direkodkan dibiarkan kosong. Koordinat tidak dijana daripada nombor lot.</p>
        @foreach (request()->only($exportFilters) as $filter => $value)
            @if (is_scalar($value))<input type="hidden" name="{{ $filter }}" value="{{ $value }}">@endif
        @endforeach
        <input type="hidden" name="choose_columns" value="1">
        <div class="action-links">
            <a class="button button-ghost button-small" href="{{ route($exportRoute, request()->only($exportFilters)) }}">Muat turun semua lajur</a>
        </div>
        @error('columns')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        @if ($errors->has('columns.*'))<p class="field-error" role="alert">{{ $errors->first('columns.*') }}</p>@endif
        <div class="catalogue-condition-groups">
            @foreach (app(\App\Services\ApplicationExportColumns::class)->groups($department) as $group => $columns)
                <fieldset>
                    <legend>{{ $group }}</legend>
                    @foreach ($columns as $key => $column)
                        <label class="checkbox-field"><input type="checkbox" name="columns[]" value="{{ $key }}" @checked(in_array($key, (array) old('columns', request()->input('columns', [])), true))><span>{{ $column['label'] }}</span></label>
                    @endforeach
                </fieldset>
            @endforeach
        </div>
        <button type="submit" class="button button-secondary"><x-icon name="download" />Muat turun lajur dipilih</button>
    </form>
</details>
