'use strict';
// Tests the actual extracted editor script in a minimal DOM harness.
// It tests behavior, not real browser rendering or server authorization.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const staff = fs.readFileSync(path.join(__dirname, '..', 'staff_management.php'), 'utf8');
const start = staff.indexOf('const nodeForms =');
const end = staff.indexOf("DocubizConfirm.guardForm(document.getElementById('staffForm')", start);
assert(start >= 0 && end > start);
const source = staff.slice(start, end);

function element(props = {}) {
    return Object.assign({
        disabled: false, hidden: false, handlers: {},
        addEventListener(type, fn) { (this.handlers[type] ||= []).push(fn); },
        async fire(type, event = {}) {
            for (const fn of this.handlers[type] || []) await fn(event);
        }
    }, props);
}
function form(name, initiallyChecked) {
    const checks = ['inventory_manage', 'finances', 'documents'].map((value, i) =>
        element({value, checked: i === 0 && initiallyChecked, defaultChecked: i === 0 && initiallyChecked}));
    const save = element({disabled: true}), discard = element({disabled: true});
    return element({
        dataset: {account: name}, checks, save, discard,
        querySelectorAll() { return checks; },
        querySelector(selector) { return selector.includes('submit') ? save : discard; },
        reset() { checks.forEach(check => { check.checked = check.defaultChecked; }); }
    });
}
const forms = [form('Test Alice', false), form('Test Bob', true)];
const accounts = forms.map(f => element({dataset: {search: f.dataset.account}}));
const search = element({value: ''}), noMatches = element({hidden: true});
const window = element();
let confirmDiscard = false;
let lastRequest;
const submit = [];
const context = {
    document: {
        querySelectorAll(selector) { return selector === '.node-assignment-form' ? forms : accounts; },
        getElementById(id) { return id === 'nodeAccountSearch' ? search : noMatches; }
    },
    window,
    DocubizConfirm: {
        guardForm(f, prompt) {
            f.prompt = prompt;
            f.addEventListener('submit', event => {
                if (!event.confirmed) event.preventDefault();
            });
        },
        async request(...args) { lastRequest = args; return confirmDiscard; }
    }
};
vm.runInNewContext(source, context);
function event(confirmed = false) {
    return { confirmed, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
}
async function set(check, value) { check.checked = value; await check.fire('change'); }
async function run() {
    const [a, b] = forms;
    assert(a.save.disabled && a.discard.disabled && b.save.disabled);
    await set(a.checks[0], true); await set(a.checks[1], true);
    assert(!a.save.disabled && !a.discard.disabled);
    assert(a.prompt()[1].includes('2 additional permission(s)'));
    const cancelled = event(); await a.fire('submit', cancelled);
    assert(cancelled.defaultPrevented);
    await a.discard.fire('click'); assert(lastRequest[0] === 'Discard changes?');
    assert(a.checks[0].checked && a.checks[1].checked);
    confirmDiscard = true; await a.discard.fire('click');
    assert(a.save.disabled && !a.checks.some(c => c.checked));
    await set(a.checks[0], true); await set(a.checks[1], true);
    await set(b.checks[0], false);
    assert(a.prompt()[1].includes('other accounts will be discarded'));
    const leaving = event(); await window.fire('beforeunload', leaving); assert(leaving.defaultPrevented);
    const accepted = event(true); await a.fire('submit', accepted);
    assert(!accepted.defaultPrevented);
    submit.push(a.checks.filter(c => c.checked).map(c => c.value));
    assert.deepEqual(submit, [['inventory_manage', 'finances']]);
    const leavingAfterSave = event(); await window.fire('beforeunload', leavingAfterSave);
    assert(!leavingAfterSave.defaultPrevented);
    assert(!b.save.disabled && b.prompt()[1].includes('0 additional permission(s)'));
    search.value = 'bob'; await search.fire('input'); assert(accounts[0].hidden && !accounts[1].hidden && noMatches.hidden);
    search.value = 'none'; await search.fire('input'); assert(!noMatches.hidden);
    console.log('PASS: node editor multi-selection, save/cancel guard wiring, discard/reset, unsaved-change warning, zero-node submission and search (simulated DOM).');
}
run().catch(error => { console.error(error); process.exitCode = 1; });
