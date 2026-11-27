/* Guided start (ADR-414): AMIRA's scripted questions in her panel. Clickable answers, "Langkau" on every step,
   typed answers through AMIRA's chat (she proposes, the PSP confirms), and files dropped at any point. Answers stay
   in this browser (sessionStorage) until a draft is created; nothing is saved without the PSP's own action. */
(function () {
    'use strict';
    const STORE = 'indecs.amira.intake';
    const PREFILL_KEYS = ['application_type', 'work_type', 'building_category', 'storeys', 'floor_area', 'site_conditions', 'lighting_types'];
    const CHECKLIST_KEYS = ['work_type', 'building_category', 'storeys', 'floor_area', 'site_conditions', 'lighting_types'];
    const BUILDING_KEYS = ['work_type', 'building_category', 'storeys', 'floor_area', 'site_conditions'];

    // ---- Pure engine (tested in tests/Js/amira-intake.test.cjs) ----
    const has = (answers, key) => Object.prototype.hasOwnProperty.call(answers, key);

    function optionsFor(script, step, state) {
        if (!step.options_by_branch) return step.options || [];
        const branch = state.answers.branch;
        if (branch && step.options_by_branch[branch]) return step.options_by_branch[branch];
        return Object.values(step.options_by_branch).flat();
    }

    function nextStep(script, state) {
        for (const step of script.steps) {
            if (step.when && step.when !== state.answers.branch) continue;
            if (has(state.answers, step.key) || state.skipped.includes(step.key)) continue;
            if (!step.input && optionsFor(script, step, state).length === 0) continue;
            return step;
        }
        return null;
    }

    function valid(script, key, value) {
        const step = script.steps.find(s => s.key === key);
        if (!step || value === null || value === undefined) return false;
        if (key === 'storeys') return Number.isInteger(Number(value)) && Number(value) >= 1 && Number(value) <= 100;
        if (key === 'floor_area') return Number(value) >= 1 && Number(value) <= 1000000;
        const allowed = (step.options_by_branch ? Object.values(step.options_by_branch).flat() : step.options || []).map(o => o.value);
        return Array.isArray(value) ? value.every(v => allowed.includes(v)) : allowed.includes(String(value));
    }

    /** AMIRA's proposal for a typed answer: the answers it gives (only offered values), or null when it does not answer this step. */
    function applyProposal(script, step, proposal) {
        if (!proposal || typeof proposal !== 'object') return null;
        const answers = {};
        for (const key of PREFILL_KEYS) {
            if (has(proposal, key) && valid(script, key, proposal[key])) answers[key] = key === 'storeys' ? Number(proposal[key]) : proposal[key];
        }
        if (step.key === 'branch' || !has(answers, 'branch')) {
            const lighting = answers.application_type === 'LJUP' || has(answers, 'lighting_types');
            const building = BUILDING_KEYS.some(key => has(answers, key));
            if (lighting) answers.branch = 'lighting'; else if (building) answers.branch = 'building';
        }
        return has(answers, step.key) ? answers : null;
    }

    function encode(pairs) {
        return pairs.map(([key, value]) => `${encodeURIComponent(key)}=${encodeURIComponent(value)}`).join('&');
    }

    function prefillQuery(answers) {
        const pairs = [];
        for (const key of PREFILL_KEYS) {
            if (!has(answers, key)) continue;
            if (Array.isArray(answers[key])) answers[key].forEach(value => pairs.push([`prefill[${key}][]`, value]));
            else pairs.push([`prefill[${key}]`, answers[key]]);
        }
        return encode(pairs);
    }

    function checklistQuery(answers) {
        const pairs = [['a', 1]];
        for (const key of CHECKLIST_KEYS) {
            if (!has(answers, key)) continue;
            if (key === 'site_conditions' && answers[key].length === 0) pairs.push([key, 'tiada']);
            else if (Array.isArray(answers[key])) answers[key].forEach(value => pairs.push([`${key}[]`, value]));
            else pairs.push([key, answers[key]]);
        }
        return encode(pairs);
    }

    /** "Teruskan" on a multiple-choice step: nothing chosen is a skip (null), never "none apply" — that is the "Tiada" chip. */
    function multipleAnswer(step, chosen) {
        return chosen.length === 0 ? null : chosen;
    }

    window.AmiraIntake = { nextStep, optionsFor, applyProposal, prefillQuery, checklistQuery, multipleAnswer, currentStep: null };

    // ---- Panel UI ----
    const source = document.querySelector('#amira-intake-script');
    const host = document.querySelector('[data-amira-intake]');
    if (!source || !host) return;
    const script = JSON.parse(source.textContent);
    const draftData = host.dataset.intakeDraft ? JSON.parse(host.dataset.intakeDraft) : null;
    const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
    let state = load();

    function fresh(mode) { return { active: true, mode, answers: {}, skipped: [], log: [], pending: null }; }
    function load() {
        try { return JSON.parse(sessionStorage.getItem(draftData ? `${STORE}.${draftData.id}` : STORE)) || null; } catch { return null; }
    }
    function save() {
        try { sessionStorage.setItem(draftData ? `${STORE}.${draftData.id}` : STORE, JSON.stringify(state)); } catch { /* This page only. */ }
    }
    const labelOf = (step, value) => {
        if (Array.isArray(value)) return value.length ? value.map(v => labelOf(step, v)).join(', ') : (step.none || 'Tiada');
        const option = optionsFor(script, step, state).find(o => o.value === String(value));
        return option ? option.label : String(value);
    };
    const el = (tag, className, text) => { const node = document.createElement(tag); if (className) node.className = className; if (text !== undefined) node.textContent = text; return node; };
    const scrollDown = () => { const scroll = host.closest('[data-amira-scroll]'); if (scroll) scroll.scrollTop = scroll.scrollHeight; };

    function answer(step, value) {
        state.answers[step.key] = value;
        state.log.push({ q: step.question, a: labelOf(step, value) });
        state.pending = null;
        save();
        render();
    }
    function skip(step) {
        state.skipped.push(step.key);
        state.log.push({ q: step.question, a: 'Langkau' });
        state.pending = null;
        save();
        render();
    }

    function chips(step) {
        const group = el('div', 'amira-intake-chips');
        group.setAttribute('role', 'group');
        group.setAttribute('aria-label', step.question);
        const options = optionsFor(script, step, state);
        const chosen = new Set();
        options.forEach(option => {
            const chip = el('button', 'amira-chip', option.label);
            chip.type = 'button';
            if (step.multiple) {
                chip.setAttribute('aria-pressed', 'false');
                chip.addEventListener('click', () => {
                    if (chosen.has(option.value)) chosen.delete(option.value); else chosen.add(option.value);
                    chip.setAttribute('aria-pressed', String(chosen.has(option.value)));
                });
            } else {
                chip.addEventListener('click', () => answer(step, step.key === 'storeys' ? Number(option.value) : option.value));
            }
            group.append(chip);
        });
        if (step.multiple) {
            const done = el('button', 'button button-primary button-small', 'Teruskan');
            done.type = 'button';
            done.addEventListener('click', () => {
                const value = multipleAnswer(step, [...chosen]);
                if (value === null) skip(step); else answer(step, value);
            });
            group.append(done);
            if (step.none) {
                const none = el('button', 'amira-chip', step.none);
                none.type = 'button';
                none.addEventListener('click', () => answer(step, []));
                group.append(none);
            }
        }
        if (step.input === 'number') {
            const form = el('form', 'amira-intake-number');
            const input = el('input');
            Object.assign(input, { type: 'number', min: step.min, max: step.max, step: step.key === 'storeys' ? 1 : 'any', required: true });
            input.setAttribute('aria-label', step.question);
            const ok = el('button', 'button button-secondary button-small', 'OK');
            form.append(input, ok);
            form.addEventListener('submit', event => {
                event.preventDefault();
                const value = Number(input.value);
                if (value >= step.min && value <= step.max) answer(step, step.key === 'storeys' ? Math.round(value) : value);
            });
            group.append(form);
        }
        const skipButton = el('button', 'amira-intake-skip', 'Langkau');
        skipButton.type = 'button';
        skipButton.addEventListener('click', () => skip(step));
        group.append(skipButton);
        return group;
    }

    function dropTarget() {
        const label = el('label', 'amira-intake-drop');
        const input = el('input');
        Object.assign(input, { type: 'file', multiple: true, accept: '.pdf,.jpg,.jpeg,.png,.zip', className: 'sr-only' });
        label.append(input, el('span', '', 'Hantar fail yang saya ada'));
        input.addEventListener('change', () => upload([...input.files]));
        return label;
    }

    async function upload(files) {
        if (!files.length) return;
        const data = new FormData();
        files.slice(0, 10).forEach(file => data.append('files[]', file));
        if (state.answers.application_type) data.append('application_type_id', state.answers.application_type);
        for (const key of PREFILL_KEYS.slice(1)) {
            if (!has(state.answers, key)) continue;
            if (Array.isArray(state.answers[key])) {
                if (key === 'site_conditions' && state.answers[key].length === 0) data.append('answers[site_conditions]', 'tiada');
                state.answers[key].forEach(value => data.append(`answers[${key}][]`, value));
            } else data.append(`answers[${key}]`, state.answers[key]);
        }
        notice('Memuat naik fail anda…');
        try {
            const response = await fetch(script.urls.drop, { method: 'POST', body: data, credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf() } });
            const body = await response.json().catch(() => ({}));
            if (!response.ok) { notice(body.message || 'Fail tidak dapat dimuat naik. Cuba lagi.'); return; }
            try { sessionStorage.removeItem(STORE); } catch { /* Nothing saved. */ }
            window.location.href = body.draft_url;
        } catch {
            notice('Tiada sambungan. Cuba lagi.');
        }
    }

    function notice(text) {
        const box = host.querySelector('[data-amira-intake-notice]');
        if (box) { box.textContent = text; box.hidden = false; }
    }

    async function finish(body) {
        const answers = state.answers;
        if (state.mode === 'draft') {
            fillDraftForm(answers);
            body.append(el('p', 'amira-counter-message', 'Butiran diisi dalam borang. Semak, kemudian simpan draf.'));
            return;
        }
        if (!answers.application_type) {
            const card = el('div', 'amira-counter-message amira-intake-end');
            card.append(el('p', '', 'Jenis permohonan belum dipilih. Hantar fail yang anda ada, dan sistem akan mencadangkan jenisnya.'));
            const go = el('a', 'button button-primary button-small', 'Hantar fail sekarang');
            go.href = `${script.urls.create}?mula=dokumen&${prefillQuery(answers)}`;
            card.append(go);
            body.append(card);
            return;
        }
        const card = el('div', 'amira-counter-message amira-intake-end');
        card.append(el('p', '', 'Ini senarai dokumen untuk projek anda.'));
        body.append(card);
        try {
            const response = await fetch(`${script.urls.checklist.replace('__TYPE__', encodeURIComponent(answers.application_type))}?${checklistQuery(answers)}`,
                { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) throw new Error('checklist');
            const sheet = await response.json();
            const groups = [['Wajib', item => item.is_required && item.status !== 'maybe'], ['Mungkin diperlukan', item => item.status === 'maybe'], ['Pilihan', item => !item.is_required && item.status !== 'maybe']];
            groups.forEach(([title, test]) => {
                const items = sheet.items.filter(test);
                if (!items.length) return;
                card.append(el('strong', 'amira-intake-group', title));
                const list = el('ul', 'amira-intake-list');
                items.forEach(item => list.append(el('li', '', item.status === 'maybe' ? `${item.name} — ${item.condition}` : item.name)));
                card.append(list);
            });
            const actions = el('div', 'amira-intake-actions');
            const print = el('a', 'button button-secondary button-small', 'Muat turun senarai semak');
            Object.assign(print, { href: sheet.print_url, target: '_blank', rel: 'noopener' });
            const start = el('a', 'button button-primary button-small', 'Mulakan draf');
            start.href = `${script.urls.create}?type=${encodeURIComponent(answers.application_type)}&${prefillQuery(answers)}`;
            const send = el('a', 'button button-secondary button-small', 'Saya ada dokumen ini — hantar sekarang');
            send.href = `${script.urls.create}?type=${encodeURIComponent(answers.application_type)}&mula=dokumen&${prefillQuery(answers)}`;
            actions.append(print, start, send);
            card.append(actions);
        } catch {
            card.append(el('p', '', 'Senarai semak tidak dapat dimuatkan sekarang. Cuba lagi sebentar.'));
        }
        scrollDown();
    }

    function fillDraftForm(answers) {
        const form = document.querySelector('.application-form');
        if (!form) return;
        for (const key of BUILDING_KEYS) {
            if (!has(answers, key)) continue;
            if (key === 'site_conditions') {
                form.querySelectorAll('[name="site_conditions[]"]').forEach(box => { box.checked = answers[key].includes(box.value); });
                continue;
            }
            const field = form.querySelector(`[name="${key}"]`);
            if (field) { field.value = String(answers[key]); field.dispatchEvent(new Event('change', { bubbles: true })); }
        }
        form.querySelector('button[type="submit"]')?.focus({ preventScroll: true });
    }

    function render() {
        host.replaceChildren();
        if (!state || !state.active) {
            host.hidden = !draftData?.offer;
            if (draftData?.offer) {
                const offer = el('button', 'amira-chip', 'Lengkapkan butiran dengan AMIRA');
                offer.type = 'button';
                offer.addEventListener('click', () => startDraft());
                host.append(offer);
            }
            window.AmiraIntake.currentStep = null;
            return;
        }
        host.hidden = false;
        const head = el('div', 'amira-intake-head');
        head.append(el('span', 'eyebrow', state.mode === 'draft' ? 'Lengkapkan butiran' : 'Bantuan memulakan permohonan'));
        const restart = el('button', 'amira-intake-skip', 'Mula semula');
        restart.type = 'button';
        restart.addEventListener('click', () => (state.mode === 'draft' ? startDraft() : start()));
        const close = el('button', 'amira-intake-skip', 'Tutup');
        close.type = 'button';
        close.addEventListener('click', () => { state.active = false; save(); render(); });
        head.append(restart, close);
        host.append(head);
        state.log.forEach(entry => {
            host.append(el('p', 'amira-counter-message', entry.q), el('p', 'amira-counter-user', entry.a));
        });
        const body = el('div', 'amira-intake-body');
        host.append(body);
        const notice = el('p', 'amira-counter-error', '');
        notice.dataset.amiraIntakeNotice = '';
        notice.setAttribute('role', 'status');
        notice.hidden = true;
        const step = nextStep(script, state);
        window.AmiraIntake.currentStep = step ? { key: step.key, question: step.question, options: optionsFor(script, step, state) } : null;
        if (step) {
            body.append(el('p', 'amira-counter-message', step.question));
            if (state.pending) body.append(confirmProposal(step, state.pending));
            body.append(chips(step));
            if (document.querySelector('[data-amira-chat]')) body.append(el('small', 'amira-intake-hint', 'Jawapan tiada dalam senarai? Taip di ruang Tanya AMIRA.'));
            if (state.mode !== 'draft') body.append(dropTarget());
            body.append(notice);
        } else {
            finish(body);
            if (state.mode !== 'draft') body.append(dropTarget(), notice);
        }
        scrollDown();
    }

    function confirmProposal(step, proposal) {
        const box = el('div', 'amira-counter-message amira-intake-confirm');
        const keys = Object.keys(proposal).filter(key => key !== 'branch');
        const described = keys.map(key => labelOf(script.steps.find(s => s.key === key) || step, proposal[key])).join(' · ');
        box.append(el('p', '', `Saya faham: ${described || labelOf(step, proposal[step.key])} — betul?`));
        const yes = el('button', 'button button-primary button-small', 'Ya');
        yes.type = 'button';
        yes.addEventListener('click', () => {
            Object.assign(state.answers, proposal);
            state.log.push({ q: step.question, a: described || labelOf(step, proposal[step.key]) });
            state.pending = null;
            save();
            render();
        });
        const no = el('button', 'button button-secondary button-small', 'Tidak');
        no.type = 'button';
        no.addEventListener('click', () => { state.pending = null; save(); render(); });
        box.append(yes, no);
        return box;
    }

    function start() {
        document.querySelector('#portal-new')?.close?.();
        state = fresh('start');
        save();
        openPanel();
        render();
    }

    function startDraft() {
        state = fresh('draft');
        state.answers = { branch: 'building', application_type: draftData.type, ...draftData.answers };
        save();
        openPanel();
        render();
    }

    function openPanel() {
        if (window.matchMedia('(max-width: 900px)').matches) document.querySelector('.amira-counter-bar')?.click();
    }

    // Typed answers (Task 5): AMIRA's reply with a proposal becomes "Saya faham … — betul?".
    document.addEventListener('amira:reply', event => {
        if (!state?.active) return;
        const step = nextStep(script, state);
        if (!step) return;
        const applied = applyProposal(script, step, event.detail?.proposal || null);
        if (applied) { state.pending = applied; save(); render(); }
        else notice('Pilih daripada jawapan di atas.');
    });

    document.addEventListener('click', event => {
        if (event.target.closest('[data-amira-intake-start]')) { event.preventDefault(); start(); }
    });
    if (new URLSearchParams(location.search).get('mula') === 'amira' && !draftData) start(); else render();
})();
