const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const vm = require('node:vm');

function fixture(saved, blocked = false) {
    const values = new Map(saved ? [['indecs.table-widths.test.v1', saved]] : []);
    function element(dataset = {}) {
        return {dataset, style: {}, attrs: {}, events: {}, textContent: 'Test',
            classList: {add() {}, remove() {}},
            addEventListener(name, fn) { this.events[name] = fn; },
            setAttribute(name, value) { this.attrs[name] = String(value); },
            append(child) { this.handle = child; }, focus() {},
            setPointerCapture(id) {this.capture = id;}, hasPointerCapture(id) {return this.capture === id;},
            releasePointerCapture() {this.capture = null;},
            fire(name, props = {}) {this.events[name]?.({preventDefault() {}, ...props});},
        };
    }
    const columns = ['reference', 'title'].map((key, i) => ({...element({column: key}), getBoundingClientRect: () => ({width: i ? 480 : 220})}));
    const headers = [element(), element()];
    const table = element({resizableTable: 'test'});
    table.querySelectorAll = selector => selector.startsWith('col') ? columns : headers;
    const reset = element({tableWidthReset: 'test'});
    const controls = element({tableControls: 'test'}); controls.hidden = true;
    const document = {readyState: 'complete', createElement: () => element(), querySelectorAll(selector) {
        if (selector === '[data-resizable-table]') return [table];
        if (selector === '[data-table-width-reset]') return [reset];
        if (selector === '[data-table-controls]') return [controls];
        return [];
    }};
    vm.runInNewContext(readFileSync('public/js/table-columns.js', 'utf8'), {document,
        getComputedStyle: () => ({getPropertyValue: name => ({'--width-list-column-max':'1200px','--space-4':'16px','--column-min':'128px'})[name]}),
        localStorage: {getItem(key) {if (blocked) throw Error('blocked'); return values.get(key) ?? null;},
            setItem(key,value) {if (blocked) throw Error('blocked'); values.set(key,value);},
            removeItem(key) {if (blocked) throw Error('blocked'); values.delete(key);}},
    });
    return {columns, headers, table, reset, controls, values};
}

test('restores valid saved widths, rejects invalid values, and resets both layout and storage', () => {
    const f = fixture(JSON.stringify({reference: 320, title: -1}));
    assert.equal(f.columns[0].style.width, '320px');
    assert.equal(f.columns[1].style.width, '480px');
    assert.equal(f.controls.hidden, false);
    f.reset.fire('click');
    assert.equal(f.columns[0].style.width, '220px');
    assert.equal(f.values.size, 0);
});

test('keyboard resizing and clamping work even when browser storage is blocked', () => {
    const f = fixture(null, true); const handle = f.headers[0].handle;
    handle.fire('keydown', {key:'ArrowRight'});
    assert.equal(f.columns[0].style.width, '236px');
    for (let i=0; i<30; i++) handle.fire('keydown', {key:'ArrowLeft'});
    assert.equal(f.columns[0].style.width, '128px');
    handle.fire('keydown', {key:'Home'});
    assert.equal(handle.attrs['aria-valuenow'], '220');
});

test('cancelled pointer drags restore the prior width without persisting the cancelled value', () => {
    const f = fixture(); const handle = f.headers[1].handle;
    handle.fire('pointerdown', {button:0,pointerId:1,clientX:400});
    handle.fire('pointermove', {pointerId:1,clientX:600});
    assert.equal(f.columns[1].style.width, '680px');
    handle.fire('pointercancel', {pointerId:1});
    assert.equal(f.columns[1].style.width, '480px');
    assert.equal(f.values.size, 0);
});
