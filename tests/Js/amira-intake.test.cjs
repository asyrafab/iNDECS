const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const vm = require('node:vm');

// Guided start (ADR-414): the pure question engine behind AMIRA's scripted questions.
const source = readFileSync(resolve(__dirname, '../../public/js/amira-intake.js'), 'utf8');

function engine() {
    const window = {};
    const document = { readyState: 'complete', querySelector: () => null, querySelectorAll: () => [], addEventListener() {} };
    vm.runInNewContext(source, { window, document, sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} },
        location: { search: '' }, URLSearchParams, JSON, console });
    return window.AmiraIntake;
}

const opts = values => values.map(value => ({ value, label: value }));
const script = {
    steps: [
        { key: 'branch', question: 'Apa yang anda rancang?', options: opts(['building', 'lighting', 'other']) },
        { key: 'work_type', when: 'building', options: opts(['baharu', 'tambahan']) },
        { key: 'storeys', when: 'building', options: opts(['1', '2', '3', '4', '5']), input: 'number', min: 1, max: 100 },
        { key: 'site_conditions', when: 'building', multiple: true, none: 'Tiada', options: opts(['lereng_bukit', 'warisan']) },
        { key: 'lighting_types', when: 'lighting', multiple: true, options: opts(['BESI', 'SOLAR']) },
        { key: 'application_type', options_by_branch: { building: opts(['PB', 'TEL']), lighting: [], other: opts(['PKM']) } },
    ],
};

test('next_step_follows_branch', () => {
    const I = engine();
    assert.equal(I.nextStep(script, { answers: {}, skipped: [] }).key, 'branch');
    assert.equal(I.nextStep(script, { answers: { branch: 'building' }, skipped: [] }).key, 'work_type');
    assert.equal(I.nextStep(script, { answers: { branch: 'lighting' }, skipped: [] }).key, 'lighting_types');
    assert.equal(I.nextStep(script, { answers: { branch: 'other' }, skipped: [] }).key, 'application_type');
});

test('a type step with no options for the branch is not asked', () => {
    const I = engine();
    assert.equal(I.nextStep(script, { answers: { branch: 'lighting', lighting_types: ['SOLAR'] }, skipped: [] }), null);
});

test('skipped_steps_are_not_asked_again', () => {
    const I = engine();
    const state = { answers: { branch: 'building' }, skipped: ['work_type'] };
    assert.equal(I.nextStep(script, state).key, 'storeys');
    state.skipped.push('storeys', 'site_conditions');
    assert.equal(I.nextStep(script, state).key, 'application_type');
    assert.deepEqual(I.optionsFor(script, I.nextStep(script, state), state).map(o => o.value), ['PB', 'TEL']);
});

test('prefill_query_encodes_answers', () => {
    const I = engine();
    const query = I.prefillQuery({ branch: 'building', application_type: 'PB', work_type: 'tambahan', storeys: 3, site_conditions: ['lereng_bukit'] });
    assert.equal(query, 'prefill%5Bapplication_type%5D=PB&prefill%5Bwork_type%5D=tambahan&prefill%5Bstoreys%5D=3&prefill%5Bsite_conditions%5D%5B%5D=lereng_bukit');
    assert.equal(I.checklistQuery({ storeys: 2, site_conditions: [] }), 'a=1&storeys=2&site_conditions=tiada');
});

test('typed_answer_without_proposal_keeps_step', () => {
    const I = engine();
    const step = script.steps[1];
    assert.equal(I.applyProposal(script, step, null), null);
    assert.equal(I.applyProposal(script, step, { building_category: 'teres' }), null, 'nothing for this step');
    assert.equal(I.applyProposal(script, step, { work_type: 'istana' }), null, 'not one of the options');
});

test('proposal_for_step_is_applied', () => {
    const I = engine();
    const applied = I.applyProposal(script, script.steps[1], { work_type: 'tambahan', storeys: 3, application_type: 'PB' });
    assert.equal(applied.work_type, 'tambahan');
    assert.equal(applied.storeys, 3);
    assert.equal(applied.application_type, 'PB');
    const branch = I.applyProposal(script, script.steps[0], { work_type: 'baharu' });
    assert.equal(branch.branch, 'building', 'building details imply the building branch');
});

test('continuing a multiple-choice step with nothing chosen is a skip, not "none apply"', () => {
    const I = engine();
    const step = script.steps[3];
    assert.equal(I.multipleAnswer(step, []), null, 'skip: a conditional document must not be dropped');
    assert.deepEqual([...I.multipleAnswer(step, ['warisan'])], ['warisan']);
});
