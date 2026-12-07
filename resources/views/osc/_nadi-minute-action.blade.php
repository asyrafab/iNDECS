<fieldset class="nadi-action-row" data-minute-action>
    <legend>Tindakan susulan</legend>
    <label class="field nadi-action-description"><span>Arahan</span><textarea name="actions[{{ $index }}][description]" rows="2" maxlength="2000">{{ is_string($action['description'] ?? null) ? $action['description'] : '' }}</textarea></label>
    <label class="field"><span>Jabatan atau pegawai</span><input name="actions[{{ $index }}][responsible_party]" maxlength="255" value="{{ is_string($action['responsible_party'] ?? null) ? $action['responsible_party'] : '' }}"></label>
    <label class="field"><span>Tarikh akhir</span><input name="actions[{{ $index }}][due_on]" type="date" value="{{ is_string($action['due_on'] ?? null) ? $action['due_on'] : '' }}"></label>
    @unless ($locked)
        <button type="button" class="button button-secondary button-small" data-remove-minute-action>Buang tindakan</button>
    @endunless
</fieldset>
