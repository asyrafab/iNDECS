<section class="content-card nadi-decision" data-decision-panel aria-labelledby="nadi-decision-heading" hidden>
    <div>
        <h2 id="nadi-decision-heading">Cadangan dan keputusan</h2>
        <p data-decision-item></p>
    </div>
    <p data-decision-message role="status" hidden></p>
    <form data-proposal-form hidden>
        <label class="field"><span>Cadangan keputusan</span>
            <select name="outcome" required>
                <option value="">Pilih keputusan</option>
                @foreach (\App\Enums\Osc\NadiOutcome::cases() as $outcome)
                    <option value="{{ $outcome->value }}">{{ $outcome->label() }}</option>
                @endforeach
            </select>
        </label>
        <label class="field"><span>Butiran cadangan</span><textarea name="text" rows="3" maxlength="10000"></textarea></label>
        <label class="field" data-conditions-field hidden><span>Syarat kelulusan</span><textarea name="conditions" rows="3" maxlength="10000"></textarea></label>
        <div class="nadi-decision-actions">
            <button type="submit" class="button button-secondary">Simpan cadangan</button>
            <button type="button" class="button button-primary" data-peraku disabled>Peraku</button>
        </div>
    </form>
    <div data-decision-review hidden>
        <strong data-review-outcome></strong>
        <p data-review-text class="nadi-decision-text"></p>
        <p data-review-conditions class="nadi-decision-text"></p>
    </div>
    <div data-chair-actions class="nadi-decision-actions" hidden>
        @foreach (\App\Enums\Osc\NadiOutcome::cases() as $outcome)
            <button type="button" class="button button-secondary" data-outcome="{{ $outcome->value }}" disabled>{{ $outcome->label() }}</button>
        @endforeach
    </div>
    <div data-confirm-decision class="nadi-decision-actions" hidden>
        <p>Semak perkara, keputusan dan syarat di atas sebelum mengesahkan.</p>
        <button type="button" class="button button-primary" data-confirm-submit>Sahkan keputusan</button>
        <button type="button" class="button button-secondary" data-confirm-cancel>Batal</button>
    </div>
</section>
