/**
 * @jest-environment jsdom
 */

/**
 * Acceptance tests A1 to A7 of docs/work/fee-sheet-scenario-check-reliable/plan.md: choosing a demo scenario
 * and pressing "Check with OmniSyn" must be reliable. The whole script is loaded the way the existing
 * omnisyn-fee-sheet.test.js does it and driven only through the DOM: change events on the dropdown, clicks on the
 * buttons, the fetch calls and the form fields. No export of the script is used.
 *
 * Assumptions about names (the plan fixes them, the markup here mirrors them):
 *  - the toolbar carries the attribute data-msg-scenario-busy with the busy text;
 *  - busy is signalled by aria-busy="true" on #omnisyn-toolbar, a disabled .omnisyn-check-button and a disabled
 *    .omnisyn-demo-scenario;
 *  - the page's own strike function is window.toggleDeleteStrike(checkbox), as in interface/forms/fee_sheet/new.php.
 *
 * Run with: npm run test:js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const SCRIPT_PATH = path.resolve(
    path.dirname(module.filename),
    '../../interface/modules/custom_modules/oe-module-omnisyn/public/js/omnisyn-fee-sheet.js'
);
const SOURCE = fs.readFileSync(SCRIPT_PATH, 'utf8');

const BUSY_TEXT = 'Adding scenario lines...';
const DEMO_CLEANUP_MS = 120000;

const SCENARIO_YZ = {
    id: 'SYZ',
    claimType: '',
    careSetting: 'OUTPATIENT',
    gross: '123',
    extra: {},
    lines: [],
    codes: [{ type: 'CPT4', code: 'Y' }, { type: 'CPT4', code: 'Z' }]
};
const SCENARIO_Y = {
    id: 'SY',
    claimType: '',
    careSetting: 'OUTPATIENT',
    gross: '77',
    extra: {},
    lines: [],
    codes: [{ type: 'CPT4', code: 'Y' }]
};

// The gross the toolbar starts with: a check or Save without a gross never reaches the server (except for ONCOLOGY),
// so the fixture starts with an amount and the one test that needs an empty field blanks it.
let toolbarGross = '100';

function toolbarHtml() {
    const fills = [SCENARIO_YZ, SCENARIO_Y].map((fill) =>
        "<option value='" + fill.id + "' data-fill='" + JSON.stringify(fill) + "'>" + fill.id + '</option>'
    ).join('');
    return `
<div id="omnisyn-toolbar" class="omnisyn-toolbar"
     data-msg-not-checked="OmniSyn: not checked"
     data-msg-checking="OmniSyn: checking"
     data-msg-scenario-busy="${BUSY_TEXT}">
    <button type="button" class="btn btn-secondary omnisyn-check-button">Check with OmniSyn</button>
    <select class="omnisyn-claim-type"><option value="">Claim type</option><option value="DAY_SURGERY">DAY_SURGERY</option></select>
    <select class="omnisyn-care-setting"><option value="">Care setting</option><option value="OUTPATIENT">OUTPATIENT</option></select>
    <input type="text" class="omnisyn-gross" value="${toolbarGross}">
    <select id="omnisyn-demo-scenario" class="omnisyn-demo-scenario"
            data-msg-confirm="ADD" data-msg-confirm-fill="FILL" data-msg-confirm-nostore="NOSTORE">
        <option value="">none</option>${fills}
    </select>
</div>
<div id="omnisyn-status" class="omnisyn-status" aria-live="polite"></div>`;
}

// Rows: 0 = CPT4|X saved (has id), 1 = CPT4|Y saved (has id), 2 = CPT4|W billed (no del box). A saved row carries a
// bill[n][id] input, as new.php renders it; an unsaved row has none and is removed, not ticked, by a scenario choice.
const FORM_HTML = `
<form id="fee_sheet_form" method="post" action="/fee_sheet.php">
    <input type="hidden" name="csrf_token_form" value="csrf-unit-test">
    <input type="hidden" name="newcodes" value="">
    <input type="hidden" name="bill[0][code_type]" value="CPT4">
    <input type="hidden" name="bill[0][code]" value="X">
    <input type="hidden" name="bill[0][id]" value="10">
    <input type="checkbox" name="bill[0][del]" value="1">
    <input type="hidden" name="bill[1][code_type]" value="CPT4">
    <input type="hidden" name="bill[1][code]" value="Y">
    <input type="hidden" name="bill[1][id]" value="11">
    <input type="checkbox" name="bill[1][del]" value="1">
    <input type="hidden" name="bill[2][code_type]" value="CPT4">
    <input type="hidden" name="bill[2][code]" value="W">
    <input type="hidden" name="bill[2][id]" value="12">
    <div class="form-group">
        <button type="submit" name="bn_save" value="Save">Save</button>
        <button type="submit" name="bn_save_close" value="Save and Close">Save and close</button>
        <button type="submit" name="bn_save_stay" value="Save and Stay">Save and stay</button>
    </div>
</form>`;

const registered = [];
let form;

function respond(body, ok = true) {
    return Promise.resolve({ ok, json: () => Promise.resolve(body) });
}

function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

function checked(html) {
    return { state: 'checked', blocks: false, needs_confirm: false, html: html || '<div class="omnisyn-panel">OK</div>' };
}

function deferred() {
    const d = {};
    d.promise = new Promise((resolve) => {
        d.resolve = resolve;
    });
    return d;
}

function router(handlers = {}) {
    const all = Object.assign({
        init: () => respond({ state: 'init', html: toolbarHtml(), encounter_key: 'enc1' }),
        check: () => respond(checked())
    }, handlers);
    return jest.fn((url, opts) => all[opts.body.get('action')](url, opts));
}

function posts() {
    return global.fetch.mock.calls.map(([url, opts]) => ({
        url,
        signal: opts.signal,
        entries: Array.from(opts.body.entries()),
        data: Object.fromEntries(opts.body.entries())
    }));
}

function checkPosts() {
    return posts().filter((p) => p.data.action === 'check');
}

function loadScript() {
    const realDocAdd = document.addEventListener.bind(document);
    jest.spyOn(document, 'addEventListener').mockImplementation((type, fn, opts) => {
        registered.push([document, type, fn, opts]);
        realDocAdd(type, fn, opts);
    });
    const realWinAdd = window.addEventListener.bind(window);
    jest.spyOn(window, 'addEventListener').mockImplementation((type, fn, opts) => {
        registered.push([window, type, fn, opts]);
        realWinAdd(type, fn, opts);
    });
    new Function(SOURCE)();
}

async function ready(handlers = {}) {
    global.fetch = router(handlers);
    loadScript();
    await flush();
}

function click(element) {
    const event = new MouseEvent('click', { bubbles: true, cancelable: true });
    element.dispatchEvent(event);
    return event;
}

const checkButton = () => document.querySelector('.omnisyn-check-button');
const dropdown = () => document.querySelector('.omnisyn-demo-scenario');
const toolbar = () => document.getElementById('omnisyn-toolbar');
const statusEl = () => document.getElementById('omnisyn-status');
const del = (n) => form.elements['bill[' + n + '][del]'];
const saveButton = (name) => form.querySelector('button[name="' + name + '"]');

function choose(id) {
    dropdown().value = id;
    dropdown().dispatchEvent(new Event('change', { bubbles: true }));
}

function billFieldCount() {
    return Array.from(form.elements).filter((el) => el.name && el.name.indexOf('bill[') === 0).length;
}

function expectReleased() {
    expect(checkButton().disabled).toBe(false);
    expect(dropdown().disabled).toBe(false);
    expect(toolbar().getAttribute('aria-busy')).not.toBe('true');
    expect(statusEl().textContent).not.toContain(BUSY_TEXT);
}

beforeEach(() => {
    document.body.innerHTML = FORM_HTML;
    form = document.getElementById('fee_sheet_form');
    form.addEventListener('submit', (e) => e.preventDefault());
    form.requestSubmit = jest.fn();
    form.submit = jest.fn();
    window.sessionStorage.clear();
    window.name = '';
    window.confirm = jest.fn(() => true);
    window.top.restoreSession = jest.fn();
});

afterEach(() => {
    registered.splice(0).forEach(([target, type, fn, opts]) => target.removeEventListener(type, fn, opts));
    jest.useRealTimers();
    jest.restoreAllMocks();
    delete global.fetch;
    delete window.toggleDeleteStrike;
    document.body.innerHTML = '';
    window.sessionStorage.clear();
    window.name = '';
});

describe('A1 busy state after a confirmed change that needs new codes', () => {
    test('Check and the dropdown are disabled, Save clicks are stopped, the toolbar is busy and the busy text replaces the old result', async () => {
        await ready();
        click(checkButton());
        await flush();
        expect(statusEl().textContent).toBe('OK');

        choose('SYZ');

        expect(form.submit).toHaveBeenCalledTimes(1);
        expect(checkButton().disabled).toBe(true);
        expect(dropdown().disabled).toBe(true);
        expect(toolbar().getAttribute('aria-busy')).toBe('true');
        expect(statusEl().textContent).toBe(BUSY_TEXT);
        expect(statusEl().textContent).not.toContain('OK');

        const checksBefore = checkPosts().length;
        ['bn_save', 'bn_save_close', 'bn_save_stay'].forEach((name) => {
            const event = click(saveButton(name));
            expect(event.defaultPrevented).toBe(true);
        });
        expect(checkPosts()).toHaveLength(checksBefore);
        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('the lock is set synchronously, before any promise settles', async () => {
        await ready();
        choose('SYZ');
        // No await between the change event and the assertions.
        expect(checkButton().disabled).toBe(true);
        expect(toolbar().getAttribute('aria-busy')).toBe('true');
    });

    test('a declined confirm locks nothing and ticks nothing', async () => {
        await ready();
        window.confirm = jest.fn(() => false);
        choose('SYZ');
        expect(form.submit).not.toHaveBeenCalled();
        expectReleased();
        expect(del(0).checked).toBe(false);
        expect(del(1).checked).toBe(false);
        expect(statusEl().textContent).toBe('');
    });
});

describe('A2 Check while the page is busy', () => {
    test('a click on the Check button does not call fetch', async () => {
        await ready();
        choose('SYZ');
        const callsBefore = global.fetch.mock.calls.length;

        click(checkButton());
        await flush();

        expect(global.fetch.mock.calls).toHaveLength(callsBefore);
        expect(checkPosts()).toHaveLength(0);
    });
});

describe('A3 rows not in the scenario are marked for deletion', () => {
    test('unsaved other row ticked, saved scenario row not ticked, newcodes is the missing code only, billed row untouched', async () => {
        await ready();
        const rowsBefore = billFieldCount();

        choose('SYZ');

        expect(del(0).checked).toBe(true);
        expect(del(1).checked).toBe(false);
        expect(form.elements.newcodes.value).toBe('CPT4|Z|');
        expect(form.elements['bill[2][del]']).toBeUndefined();
        expect(form.elements['bill[2][code]'].value).toBe('W');
        expect(billFieldCount()).toBe(rowsBefore);
    });

    test('a scenario row that was ticked is unticked', async () => {
        await ready();
        del(1).checked = true;
        del(0).checked = false;

        choose('SYZ');

        expect(del(1).checked).toBe(false);
        expect(del(0).checked).toBe(true);
        expect(form.elements.newcodes.value).toBe('CPT4|Z|');
    });

    test('the page strike function is called for each ticked box when it exists', async () => {
        window.toggleDeleteStrike = jest.fn();
        await ready();

        choose('SYZ');

        expect(del(0).checked).toBe(true);
        expect(window.toggleDeleteStrike).toHaveBeenCalledWith(del(0));
    });

    test('ticking works when the page has no strike function', async () => {
        await ready();
        expect(window.toggleDeleteStrike).toBeUndefined();
        choose('SYZ');
        expect(del(0).checked).toBe(true);
    });
});

describe('A4 every scenario code already present', () => {
    function addZRow() {
        form.insertAdjacentHTML('afterbegin',
            '<input type="hidden" name="bill[3][code_type]" value="CPT4">' +
            '<input type="hidden" name="bill[3][code]" value="Z">' +
            '<input type="checkbox" name="bill[3][del]" value="1" checked>');
    }

    test('no submit, ticks applied in place, toolbar filled, lock released', async () => {
        addZRow();
        await ready();
        // Row Y is ticked from an earlier scenario: it belongs to this one and must come back.
        del(1).checked = true;

        choose('SYZ');

        expect(form.submit).not.toHaveBeenCalled();
        expect(form.elements.newcodes.value).toBe('');
        expect(del(0).checked).toBe(true);
        expect(del(1).checked).toBe(false);
        expect(form.elements['bill[3][del]'].checked).toBe(false);
        expect(document.querySelector('.omnisyn-care-setting').value).toBe('OUTPATIENT');
        expect(document.querySelector('.omnisyn-gross').value).toBe('123');
        expectReleased();
    });
});

describe('A5 the later Check posts the ticks', () => {
    function delEntries(call) {
        return call.entries.filter(([name]) => /^bill\[\d+\]\[del\]$/.test(name));
    }

    test('in place: the check carries bill[0][del]=1 and no del for the unticked row', async () => {
        form.insertAdjacentHTML('afterbegin',
            '<input type="hidden" name="bill[3][code_type]" value="CPT4">' +
            '<input type="hidden" name="bill[3][code]" value="Z">');
        await ready();
        const rowsBefore = billFieldCount();

        choose('SYZ');
        click(checkButton());
        await flush();

        const calls = checkPosts();
        expect(calls).toHaveLength(1);
        expect(delEntries(calls[0])).toEqual([['bill[0][del]', '1']]);
        expect(billFieldCount()).toBe(rowsBefore);
        expect(form.elements['bill[0][code]']).not.toBeNull();
    });

    test('after a reload that did not happen (pageshow persisted) the ticks stay and are posted', async () => {
        await ready();
        choose('SYZ');
        const event = new Event('pageshow');
        event.persisted = true;
        window.dispatchEvent(event);

        click(checkButton());
        await flush();

        const calls = checkPosts();
        expect(calls).toHaveLength(1);
        expect(delEntries(calls[0])).toEqual([['bill[0][del]', '1']]);
        expect(del(0).checked).toBe(true);
    });
});

describe('A6 stale results are dropped', () => {
    test('a Check answered after a later choice does not paint the status area', async () => {
        const pending = deferred();
        await ready({ check: () => pending.promise });
        click(checkButton());
        expect(checkPosts()).toHaveLength(1);

        choose('SYZ');
        pending.resolve({ ok: true, json: () => Promise.resolve(checked('<div class="omnisyn-panel">STALE RESULT</div>')) });
        await flush();

        expect(statusEl().textContent).not.toContain('STALE RESULT');
        expect(statusEl().textContent).toBe(BUSY_TEXT);
    });

    test('a Save check answered after a later choice does not proceed', async () => {
        const pending = deferred();
        await ready({ check: () => pending.promise });
        click(saveButton('bn_save'));
        expect(checkPosts()).toHaveLength(1);

        choose('SYZ');
        pending.resolve({ ok: true, json: () => Promise.resolve(checked()) });
        await flush();

        expect(form.requestSubmit).not.toHaveBeenCalled();
        // The only submit is the scenario's own.
        expect(form.submit).toHaveBeenCalledTimes(1);
        expect(statusEl().textContent).not.toContain('OK');
    });

    test('a stale answer is also dropped when the choice needed no reload', async () => {
        form.insertAdjacentHTML('afterbegin',
            '<input type="hidden" name="bill[3][code_type]" value="CPT4">' +
            '<input type="hidden" name="bill[3][code]" value="Z">');
        const pending = deferred();
        await ready({ check: () => pending.promise });
        click(checkButton());

        choose('SYZ');
        pending.resolve({ ok: true, json: () => Promise.resolve(checked('<div class="omnisyn-panel">STALE RESULT</div>')) });
        await flush();

        expect(statusEl().textContent).not.toContain('STALE RESULT');
    });

    test('a check in flight at the moment of the choice is aborted', async () => {
        await ready({ check: () => new Promise(() => {}) });
        click(checkButton());
        const signal = checkPosts()[0].signal;
        expect(signal.aborted).toBe(false);

        choose('SYZ');

        expect(signal.aborted).toBe(true);
    });

    test('a Check pressed after the page is ready again paints its own answer', async () => {
        await ready();
        choose('SYZ');
        const event = new Event('pageshow');
        event.persisted = true;
        window.dispatchEvent(event);

        click(checkButton());
        await flush();

        expect(statusEl().textContent).toBe('OK');
    });
});

describe('A7 failure paths release the lock', () => {
    test('form.submit() throwing', async () => {
        await ready();
        let lockedAtSubmit = null;
        form.submit = jest.fn(() => {
            lockedAtSubmit = checkButton().disabled;
            throw new Error('submit blocked');
        });
        // The script may rethrow: keep jsdom from reporting it as an uncaught error.
        window.addEventListener('error', (e) => e.preventDefault());

        choose('SYZ');

        expect(form.submit).toHaveBeenCalledTimes(1);
        expect(lockedAtSubmit).toBe(true);
        expectReleased();
        click(checkButton());
        expect(checkPosts()).toHaveLength(1);
    });

    test('DEMO_CLEANUP_MS elapsing', async () => {
        await ready();
        jest.useFakeTimers();

        choose('SYZ');
        expect(checkButton().disabled).toBe(true);
        expect(statusEl().textContent).toBe(BUSY_TEXT);

        jest.advanceTimersByTime(DEMO_CLEANUP_MS + 1);

        expectReleased();
        click(checkButton());
        expect(checkPosts()).toHaveLength(1);
    });

    test('pageshow with persisted true', async () => {
        await ready();
        choose('SYZ');
        expect(checkButton().disabled).toBe(true);

        const event = new Event('pageshow');
        event.persisted = true;
        window.dispatchEvent(event);

        expectReleased();
        click(checkButton());
        expect(checkPosts()).toHaveLength(1);
    });

    test('a pageshow that is not persisted keeps the lock', async () => {
        await ready();
        choose('SYZ');

        const event = new Event('pageshow');
        event.persisted = false;
        window.dispatchEvent(event);

        expect(checkButton().disabled).toBe(true);
        expect(toolbar().getAttribute('aria-busy')).toBe('true');
    });
});

// ---------------------------------------------------------------------------------------------------------------
// Round 2 of the plan: Save is locked with the scenario, the lock has its own shorter timer, and rows of every
// kind are ticked or unticked by the choice.
// ---------------------------------------------------------------------------------------------------------------

const LOCK_RELEASE_MS = 30000;
const FLAG_KEY = 'omnisyn.demoscenario.enc1';

function persistedPageshow() {
    const event = new Event('pageshow');
    event.persisted = true;
    window.dispatchEvent(event);
}

function delEntriesOf(call) {
    return call.entries.filter(([name]) => /^bill\[\d+\]\[del\]$/.test(name));
}

async function flushFake() {
    await jest.advanceTimersByTimeAsync(0);
}

describe('R2a Save while the scenario lock holds', () => {
    test.each(['bn_save', 'bn_save_stay', 'bn_save_close'])('%s is default-prevented with no fetch and no requestSubmit', async (name) => {
        await ready();
        choose('SYZ');
        const fetchesBefore = global.fetch.mock.calls.length;

        const event = click(saveButton(name));
        await flush();

        expect(event.defaultPrevented).toBe(true);
        expect(global.fetch.mock.calls).toHaveLength(fetchesBefore);
        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('the Enter-key case (a click on the first submit button) is stopped too', async () => {
        await ready();
        choose('SYZ');
        const first = form.querySelector('button[type="submit"]');
        expect(first.name).toBe('bn_save');
        const fetchesBefore = global.fetch.mock.calls.length;

        const event = click(first);
        await flush();

        expect(event.defaultPrevented).toBe(true);
        expect(global.fetch.mock.calls).toHaveLength(fetchesBefore);
        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('after the lock is released a Save click checks first and then submits with that button', async () => {
        await ready();
        choose('SYZ');
        persistedPageshow();
        expectReleased();
        const button = saveButton('bn_save_stay');

        const event = click(button);
        expect(event.defaultPrevented).toBe(true);
        expect(checkPosts()).toHaveLength(1);
        expect(form.requestSubmit).not.toHaveBeenCalled();
        await flush();

        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(form.requestSubmit).toHaveBeenCalledWith(button);
    });

    test('a blocking result stops the Save after the lock is released', async () => {
        await ready({ check: () => respond(Object.assign(checked('<div class="omnisyn-panel">NO</div>'), { blocks: true })) });
        choose('SYZ');
        persistedPageshow();

        click(saveButton('bn_save'));
        await flush();

        expect(checkPosts()).toHaveLength(1);
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(statusEl().textContent).toBe('NO');
    });

    test('needs_confirm waits for the acknowledgement and Continue after the lock is released', async () => {
        const html = '<div class="omnisyn-advisory-banner">'
            + '<label><input type="checkbox" class="omnisyn-confirm"> reviewed</label>'
            + '<button type="button" class="omnisyn-continue" disabled>Continue</button></div>';
        await ready({ check: () => respond(Object.assign(checked(html), { needs_confirm: true })) });
        choose('SYZ');
        persistedPageshow();
        const button = saveButton('bn_save');

        click(button);
        await flush();

        const confirmBox = statusEl().querySelector('.omnisyn-confirm');
        const next = statusEl().querySelector('.omnisyn-continue');
        expect(checkPosts()).toHaveLength(1);
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(next.disabled).toBe(true);

        confirmBox.checked = true;
        confirmBox.dispatchEvent(new Event('change', { bubbles: true }));
        expect(form.requestSubmit).not.toHaveBeenCalled();
        click(next);

        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(form.requestSubmit).toHaveBeenCalledWith(button);
    });
});

describe('R2b the lock has its own shorter timer', () => {
    test('after 31 s the lock is released: Check and dropdown enabled, busy text gone, Save runs a check', async () => {
        jest.useFakeTimers();
        global.fetch = router();
        loadScript();
        await flushFake();

        choose('SYZ');
        expect(checkButton().disabled).toBe(true);
        jest.advanceTimersByTime(LOCK_RELEASE_MS - 1000);
        expect(checkButton().disabled).toBe(true);
        expect(statusEl().textContent).toBe(BUSY_TEXT);
        jest.advanceTimersByTime(2000);

        expectReleased();
        const event = click(saveButton('bn_save'));
        expect(event.defaultPrevented).toBe(true);
        expect(checkPosts()).toHaveLength(1);
    });

    async function scenarioThenWait(ms) {
        jest.useFakeTimers();
        global.fetch = router();
        loadScript();
        await flushFake();
        choose('SYZ');
        jest.advanceTimersByTime(ms);
    }

    test('the pending flag is still in storage at 100 s and a reload then fills the toolbar', async () => {
        await scenarioThenWait(100000);
        expect(window.sessionStorage.getItem(FLAG_KEY)).not.toBeNull();
        expect(JSON.parse(window.sessionStorage.getItem(FLAG_KEY)).id).toBe('SYZ');

        // The submit's navigation commits: pagehide refreshes the flag, then the new page loads.
        window.dispatchEvent(new Event('pagehide'));
        registered.splice(0).forEach(([target, type, fn, opts]) => target.removeEventListener(type, fn, opts));
        document.addEventListener.mockRestore();
        window.addEventListener.mockRestore();
        document.body.innerHTML = FORM_HTML;
        form = document.getElementById('fee_sheet_form');
        form.addEventListener('submit', (e) => e.preventDefault());
        form.requestSubmit = jest.fn();
        form.submit = jest.fn();
        loadScript();
        await flushFake();

        expect(document.querySelector('.omnisyn-gross').value).toBe('123');
        expect(document.querySelector('.omnisyn-care-setting').value).toBe('OUTPATIENT');
    });

    test('the pending flag is gone at 121 s and a reload fills nothing', async () => {
        await scenarioThenWait(121000);
        expect(window.sessionStorage.getItem(FLAG_KEY)).toBeNull();

        registered.splice(0).forEach(([target, type, fn, opts]) => target.removeEventListener(type, fn, opts));
        document.addEventListener.mockRestore();
        window.addEventListener.mockRestore();
        document.body.innerHTML = FORM_HTML;
        form = document.getElementById('fee_sheet_form');
        form.addEventListener('submit', (e) => e.preventDefault());
        toolbarGross = '';
        loadScript();
        await flushFake();
        toolbarGross = '100';

        expect(document.querySelector('.omnisyn-gross').value).toBe('');
    });

    test('the pending flag outlives the lock: present at 31 s', async () => {
        await scenarioThenWait(LOCK_RELEASE_MS + 1000);
        expectReleased();
        expect(window.sessionStorage.getItem(FLAG_KEY)).not.toBeNull();
    });
});

describe('R2c the Delete boxes of every kind of row', () => {
    function addRows(html) {
        form.insertAdjacentHTML('afterbegin', html);
    }
    const row = (n, type, code, checkedBox) =>
        '<input type="hidden" name="bill[' + n + '][id]" value="' + (20 + n) + '">' +
        '<input type="hidden" name="bill[' + n + '][code_type]" value="' + type + '">' +
        '<input type="hidden" name="bill[' + n + '][code]" value="' + code + '">' +
        '<input type="checkbox" name="bill[' + n + '][del]" value="1"' + (checkedBox ? ' checked' : '') + '>';

    test('a scenario row ticked earlier is unticked by the choice and the later Check carries no del for it', async () => {
        await ready();
        del(1).checked = true;

        choose('SYZ');
        persistedPageshow();
        click(checkButton());
        await flush();

        expect(del(1).checked).toBe(false);
        const calls = checkPosts();
        expect(calls).toHaveLength(1);
        const names = delEntriesOf(calls[0]).map(([name]) => name);
        expect(names).not.toContain('bill[1][del]');
        expect(names).toEqual(['bill[0][del]']);
    });

    test('an ICD row and a manually added row are ticked by the choice and the Check carries their del', async () => {
        addRows(row(3, 'ICD10', 'J45.909', false) + row(4, 'CPT4', 'MANUAL', false));
        await ready();

        choose('SYZ');
        persistedPageshow();
        click(checkButton());
        await flush();

        expect(del(3).checked).toBe(true);
        expect(del(4).checked).toBe(true);
        expect(del(1).checked).toBe(false);
        const calls = checkPosts();
        expect(calls).toHaveLength(1);
        expect(delEntriesOf(calls[0]).map((e) => e[0]).sort()).toEqual(['bill[0][del]', 'bill[3][del]', 'bill[4][del]']);
        expect(delEntriesOf(calls[0]).every((e) => e[1] === '1')).toBe(true);
    });

    test('an ICD row and a manual row already ticked stay ticked and are posted', async () => {
        addRows(row(3, 'ICD10', 'J45.909', true) + row(4, 'CPT4', 'MANUAL', true));
        await ready();

        choose('SYZ');
        persistedPageshow();
        click(checkButton());
        await flush();

        expect(del(3).checked).toBe(true);
        expect(del(4).checked).toBe(true);
        const names = delEntriesOf(checkPosts()[0]).map((e) => e[0]).sort();
        expect(names).toEqual(['bill[0][del]', 'bill[3][del]', 'bill[4][del]']);
    });

    test('a manual row whose code equals a scenario code is not ticked, an ICD row with the same code under another type is', async () => {
        addRows(row(3, 'CPT4', 'Z', true) + row(4, 'ICD10', 'Z', false));
        await ready();

        choose('SYZ');

        expect(del(3).checked).toBe(false);
        expect(del(4).checked).toBe(true);
    });
});

describe('R2c2 unsaved rows of every kind are removed by the choice instead of ticked', () => {
    // As new.php renders it, every row is a table row.
    const unsaved = (n, type, code, checkedBox) =>
        '<table><tbody><tr><td><input type="hidden" name="bill[' + n + '][code_type]" value="' + type + '">' +
        '<input type="hidden" name="bill[' + n + '][code]" value="' + code + '">' +
        '<input type="checkbox" name="bill[' + n + '][del]" value="1"' + (checkedBox ? ' checked' : '') + '></td></tr></tbody></table>';

    test('an unsaved ICD row and an unsaved manual row are gone from the form and from the Check payload', async () => {
        form.insertAdjacentHTML('afterbegin', unsaved(3, 'ICD10', 'J45.909', false) + unsaved(4, 'CPT4', 'MANUAL', true));
        await ready();

        choose('SYZ');
        persistedPageshow();
        click(checkButton());
        await flush();

        [3, 4].forEach((n) => {
            expect(form.elements['bill[' + n + '][code]']).toBeUndefined();
            expect(form.elements['bill[' + n + '][code_type]']).toBeUndefined();
            expect(form.elements['bill[' + n + '][del]']).toBeUndefined();
        });
        const calls = checkPosts();
        expect(calls).toHaveLength(1);
        expect(calls[0].entries.filter(([name]) => /^bill\[[34]\]/.test(name))).toEqual([]);
        expect(delEntriesOf(calls[0]).map((e) => e[0])).toEqual(['bill[0][del]']);
    });

    test('an unsaved row whose code equals a scenario code stays and is not ticked, an unsaved ICD row with the same code is removed', async () => {
        form.insertAdjacentHTML('afterbegin', unsaved(3, 'CPT4', 'Z', true) + unsaved(4, 'ICD10', 'Z', false));
        await ready();

        choose('SYZ');

        expect(form.elements['bill[3][code]'].value).toBe('Z');
        expect(del(3).checked).toBe(false);
        expect(form.elements['bill[4][code]']).toBeUndefined();
        expect(form.elements['bill[4][del]']).toBeUndefined();
    });
});

describe('G1 a toolbar without the demo scenario dropdown (a real patient)', () => {
    const NO_DROPDOWN = () => toolbarHtml().replace(/<select id="omnisyn-demo-scenario"[\s\S]*?<\/select>/, '');
    const allDel = () => Array.from(form.querySelectorAll('input[type="checkbox"][name$="[del]"]'));

    function plainHandlers() {
        return { init: () => respond({ state: 'init', html: NO_DROPDOWN(), encounter_key: 'enc1' }) };
    }

    function sessionKeys() {
        const keys = [];
        for (let i = 0; i < window.sessionStorage.length; i++) {
            keys.push(window.sessionStorage.key(i));
        }
        return keys;
    }

    test('the fixture really has no scenario element', async () => {
        await ready(plainHandlers());
        expect(document.getElementById('omnisyn-demo-scenario')).toBeNull();
        expect(dropdown()).toBeNull();
        expect(checkButton()).not.toBeNull();
    });

    test('Check posts the saved lines, shows the result and ticks no Delete box', async () => {
        await ready(plainHandlers());

        click(checkButton());
        await flush();

        const calls = checkPosts();
        expect(calls).toHaveLength(1);
        expect(delEntriesOf(calls[0])).toEqual([]);
        expect(statusEl().textContent).toBe('OK');
        expect(allDel().map((box) => box.checked)).toEqual([false, false]);
        expect(checkButton().disabled).toBe(false);
        expect(toolbar().getAttribute('aria-busy')).not.toBe('true');
    });

    test('ticked Delete boxes the user set are left as they are and are posted by Check', async () => {
        await ready(plainHandlers());
        del(1).checked = true;

        click(checkButton());
        await flush();

        expect(allDel().map((box) => box.checked)).toEqual([false, true]);
        expect(delEntriesOf(checkPosts()[0])).toEqual([['bill[1][del]', '1']]);
    });

    test('a Save click runs the normal check, then submits the form, with no lock and no Delete box ticked', async () => {
        await ready(plainHandlers());

        click(saveButton('bn_save'));
        await flush();

        expect(checkPosts()).toHaveLength(1);
        expect(delEntriesOf(checkPosts()[0])).toEqual([]);
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(toolbar().getAttribute('aria-busy')).not.toBe('true');
        expect(checkButton().disabled).toBe(false);
        expect(allDel().map((box) => box.checked)).toEqual([false, false]);
    });

    test('a form submission after the check passes is not cancelled again and ticks nothing', async () => {
        await ready(plainHandlers());
        click(checkButton());
        await flush();
        const callsBefore = global.fetch.mock.calls.length;

        const submitted = new Event('submit', { bubbles: true, cancelable: true });
        form.dispatchEvent(submitted);
        await flush();

        expect(global.fetch.mock.calls.length - callsBefore).toBeLessThanOrEqual(1);
        expect(form.submit).not.toHaveBeenCalled();
        expect(allDel().map((box) => box.checked)).toEqual([false, false]);
        expect(toolbar().getAttribute('aria-busy')).not.toBe('true');
        expect(sessionKeys().filter((key) => /demo/i.test(key))).toEqual([]);
    });

    test('no demo pending flag is written to sessionStorage or window.name at any step', async () => {
        await ready(plainHandlers());

        click(checkButton());
        await flush();
        click(saveButton('bn_save_stay'));
        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        persistedPageshow();
        await flush();

        expect(sessionKeys().filter((key) => /demo/i.test(key))).toEqual([]);
        expect(window.name).toBe('');
        expect(sessionKeys().filter((key) => /pending/i.test(key))).toEqual([]);
    });

    test('a page restored from the cache with no dropdown ticks nothing and writes no storage', async () => {
        await ready(plainHandlers());
        persistedPageshow();
        await flush();
        expect(allDel().map((box) => box.checked)).toEqual([false, false]);
        expect(window.sessionStorage.length).toBe(0);
    });
});
