(function () {
    'use strict';

    const root = document.querySelector('[data-nadi-minutes]');
    const decision = root?.querySelector('[data-minute-decision-url]');
    if (!decision) return;

    const form = root.querySelector('[data-minute-form]');
    const actions = root.querySelector('[data-minute-actions]');
    const add = root.querySelector('[data-add-minute-action]');
    const template = root.querySelector('[data-minute-action-template]');
    const pending = decision.querySelector('[data-minute-pending]');
    const confirmed = decision.querySelector('[data-minute-confirmed]');
    const refresh = decision.querySelector('[data-refresh-minute-decision]');
    const note = decision.querySelector('[data-minute-decision-note]');
    let nextIndex = actions.children.length;
    let dirty = false;
    let busy = false;
    let accessLost = false;

    function syncAddButton() {
        if (add) add.disabled = actions.children.length >= 30;
    }

    add?.addEventListener('click', () => {
        if (actions.children.length >= 30) return;
        const row = template.content.firstElementChild.cloneNode(true);
        row.querySelectorAll('[name]').forEach(field => { field.name = field.name.replace('__INDEX__', String(nextIndex)); });
        nextIndex++;
        actions.append(row);
        row.querySelector('textarea').focus();
        syncAddButton();
    });

    actions.addEventListener('click', event => {
        const button = event.target.closest('[data-remove-minute-action]');
        if (!button) return;
        button.closest('[data-minute-action]').remove();
        dirty = true;
        syncAddButton();
        add?.focus();
    });

    form.addEventListener('input', () => { dirty = true; });
    form.addEventListener('submit', () => { dirty = false; });
    window.addEventListener('beforeunload', event => {
        if (dirty) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    function showDecision(record) {
        decision.querySelector('[data-minute-outcome]').textContent = record.outcome_label;
        decision.querySelector('[data-minute-confirmed-at]').textContent = record.confirmed_at;
        decision.querySelector('[data-minute-decision-id]').textContent = record.id;
        decision.querySelector('[data-minute-text]').textContent = record.text ?? '';
        decision.querySelector('[data-minute-text-row]').hidden = record.text === null;
        decision.querySelector('[data-minute-conditions]').textContent = record.conditions ?? '';
        decision.querySelector('[data-minute-conditions-row]').hidden = record.conditions === null;
        pending.hidden = true;
        confirmed.hidden = false;
        note.textContent = 'Keputusan Pengerusi telah direkodkan.';
        note.hidden = false;
    }

    async function checkDecision() {
        if (busy || accessLost || pending.hidden) return;
        busy = true;
        refresh.disabled = true;
        try {
            const response = await fetch(decision.dataset.minuteDecisionUrl, {
                credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' },
                signal: AbortSignal.timeout?.(8000),
            });
            if (!response.ok) {
                if ([401, 403, 404, 409].includes(response.status)) {
                    accessLost = true;
                    form.querySelector('fieldset').disabled = true;
                    note.textContent = 'Akses atau agenda telah berubah. Muat semula draf.';
                    note.hidden = false;
                    return;
                }
                throw new Error('Semakan keputusan gagal.');
            }
            const { decision: record } = await response.json();
            note.hidden = true;
            if (record) showDecision(record);
        } catch {
            note.textContent = 'Keputusan tidak dapat disemak buat masa ini.';
            note.hidden = false;
        } finally {
            busy = false;
            refresh.disabled = accessLost;
        }
    }

    async function poll() {
        if (!document.hidden) await checkDecision();
        if (!pending.hidden && !accessLost) window.setTimeout(poll, 3000);
    }

    syncAddButton();
    refresh.addEventListener('click', checkDecision);
    if (!pending.hidden) window.setTimeout(poll, 3000);
})();
