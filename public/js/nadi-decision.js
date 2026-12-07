(function () {
    'use strict';

    const root = document.querySelector('[data-nadi-hall]');
    const panel = root?.querySelector('[data-decision-panel]');
    if (!panel) return;
    const { decisionUrl } = JSON.parse(document.getElementById('nadi-hall-config').textContent);
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const find = selector => panel.querySelector(selector);
    const form = find('[data-proposal-form]');
    const outcomes = [...find('[data-chair-actions]').querySelectorAll('button')];
    const labels = new Map(outcomes.map(button => [button.dataset.outcome, button.textContent]));
    const fields = form.elements;

    let scope = null;
    let data = null;
    let selectedOutcome = null;
    let loading = false;
    let saving = false;
    let requestId = 0;

    function message(text = '') {
        const el = find('[data-decision-message]');
        el.hidden = !text;
        el.textContent = text;
    }

    function draft() {
        return {
            outcome: fields.outcome.value, text: fields.text.value.trim() || null,
            conditions: fields.outcome.value === 'approved_with_conditions' ? fields.conditions.value.trim() || null : null,
        };
    }

    function draftChanged() {
        const saved = data?.proposal;
        const pending = draft();
        return !saved || saved.outcome !== pending.outcome || saved.text !== pending.text || saved.conditions !== pending.conditions;
    }

    function render() {
        panel.hidden = data === null;
        if (!data) return;
        const locked = loading || saving;
        find('[data-decision-item]').textContent = data.item_label;
        form.hidden = !data.can_propose;
        const conditional = fields.outcome.value === 'approved_with_conditions';
        fields.conditions.required = conditional;
        find('[data-conditions-field]').hidden = !conditional;
        form.querySelector('button[type="submit"]').disabled = locked || !draftChanged();
        find('[data-peraku]').disabled = locked || !data.can_propose || !!data.peraku_id || draftChanged();

        const review = data.decision || (data.is_chair ? data.proposal : null);
        find('[data-decision-review]').hidden = !review;
        find('[data-review-outcome]').textContent = review ? (review.outcome_label || labels.get(review.outcome)) : '';
        find('[data-review-text]').textContent = review?.text || '';
        find('[data-review-conditions]').textContent = review?.conditions || '';
        find('[data-chair-actions]').hidden = !data.is_chair || !data.is_open;
        outcomes.forEach(button => { button.disabled = locked || !data.can_decide; });
        find('[data-confirm-decision]').hidden = !selectedOutcome;
        find('[data-confirm-submit]').disabled = locked || !data.can_decide || !data.peraku_id;
    }

    async function request(url, body) {
        const options = { cache: 'no-store', credentials: 'same-origin', headers: { Accept: 'application/json' } };
        if (body) {
            options.method = 'POST';
            options.headers['Content-Type'] = 'application/json';
            options.headers['X-CSRF-TOKEN'] = csrf;
            options.body = JSON.stringify(body);
        }
        const response = await fetch(url, options);
        const result = await response.json();
        if (!response.ok) throw new Error(result.message || 'Cadangan atau keputusan tidak dapat dimuatkan.');
        return result;
    }

    async function refresh(target) {
        const id = ++requestId;
        loading = true;
        selectedOutcome = null;
        render();
        try {
            const next = await request(decisionUrl);
            if (id !== requestId) return;
            if (next.item !== target) {
                data = null;
                return;
            }
            if (!data || data.item !== next.item || data.presentation_revision !== next.presentation_revision
                || data.proposal?.revision !== next.proposal?.revision) {
                fields.outcome.value = next.proposal?.outcome || '';
                fields.text.value = next.proposal?.text || '';
                fields.conditions.value = next.proposal?.conditions || '';
            }
            data = next;
        } catch {
            if (id === requestId) {
                data = null;
                scope = null;
            }
        } finally {
            if (id === requestId) {
                loading = false;
                render();
            }
        }
    }

    async function send(action, details = {}) {
        if (loading || saving || !data) return;
        const target = data.item;
        const presentation = data.presentation_revision;
        saving = true;
        message();
        render();
        try {
            await request(`${decisionUrl}/${action}`, {
                ...details, item: target, presentation_revision: presentation, proposal_revision: data.proposal?.revision || 0,
            });
        } catch (error) {
            if (data?.item === target && data.presentation_revision === presentation) message(error.message);
        } finally {
            saving = false;
            if (data?.item === target && data.presentation_revision === presentation) await refresh(target);
            else render();
        }
    }

    root.addEventListener('nadi:decision-state', event => {
        const hall = event.detail;
        if (!hall?.item || !hall.decision?.can_review) {
            ++requestId;
            scope = data = selectedOutcome = null;
            loading = false;
            render();
            return;
        }
        const nextScope = `${hall.item}:${hall.decision.stamp}`;
        if (scope === nextScope) return;
        if (data?.item !== hall.item) data = null;
        scope = nextScope;
        refresh(hall.item);
    });

    form.addEventListener('input', render);
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (data?.can_propose && draftChanged()) send('proposal', draft());
    });
    find('[data-peraku]').addEventListener('click', () => {
        if (data?.can_propose && !draftChanged()) send('peraku');
    });
    outcomes.forEach(button => button.addEventListener('click', () => {
        if (!data?.can_decide || !data.peraku_id || loading || saving) return;
        selectedOutcome = null;
        if (data.proposal.outcome === button.dataset.outcome) {
            selectedOutcome = button.dataset.outcome;
            message();
        } else {
            message('Minta pembentang mengemas kini cadangan dan membuat Peraku sekali lagi.');
        }
        render();
    }));
    find('[data-confirm-submit]').addEventListener('click', () => {
        if (selectedOutcome && data?.can_decide && data.peraku_id) send('confirm', { outcome: selectedOutcome, peraku_id: data.peraku_id });
    });
    find('[data-confirm-cancel]').addEventListener('click', () => {
        selectedOutcome = null;
        render();
    });
})();
