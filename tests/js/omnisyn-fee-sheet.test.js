/**
 * @jest-environment jsdom
 */

/**
 * Tests for the OmniSyn fee sheet hook (omnisyn-fee-sheet.js): save interception, fail-open,
 * blocking, advisory confirmation, resubmit through requestSubmit(submitter), verbatim amounts and
 * text-only insertion of escaped API content, the check timeout from init, the not-checked marker kept in
 * sessionStorage, and the Continue button that only exists while a Save is waiting.
 *
 * Run with: npm run test:js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

// module.filename is a CommonJS global the ESLint config knows (unlike __dirname).
const SCRIPT_PATH = path.resolve(
    path.dirname(module.filename),
    '../../interface/modules/custom_modules/oe-module-omnisyn/public/js/omnisyn-fee-sheet.js'
);
const SOURCE = fs.readFileSync(SCRIPT_PATH, 'utf8');

const NOT_CHECKED = 'OmniSyn: not checked';

// The same structure as templates/omnisyn/toolbar.html.twig.
const TOOLBAR_HTML = `
<div id="omnisyn-toolbar" class="omnisyn-toolbar"
     data-msg-not-checked="${NOT_CHECKED}"
     data-msg-checking="OmniSyn: checking">
    <button type="button" class="btn btn-secondary omnisyn-check-button">Check with OmniSyn</button>
    <span class="omnisyn-optional small">
        <select class="omnisyn-claim-type">
            <option value="">Claim type</option>
            <option value="DAY_SURGERY">DAY_SURGERY</option>
        </select>
        <select class="omnisyn-care-setting">
            <option value="">Care setting</option>
            <option value="OUTPATIENT">OUTPATIENT</option>
        </select>
        <input type="text" class="omnisyn-gross" inputmode="decimal" placeholder="Gross SGD" value="100">
    </span>
</div>
<div id="omnisyn-status" class="omnisyn-status" aria-live="polite"></div>`;

const FORM_HTML = `
<form id="fee_sheet_form" method="post" action="/fee_sheet.php">
    <input type="hidden" name="csrf_token_form" value="csrf-unit-test">
    <input type="hidden" name="bill[0][code_type]" value="TOSP">
    <input type="hidden" name="bill[0][code]" value="1B">
    <input type="hidden" name="bill[0][price]" value="0.10">
    <input type="checkbox" name="bill[0][del]" value="1">
    <input type="checkbox" name="bill[1][del]" value="1" checked>
    <input type="hidden" name="bill[2][code]" value="DISABLED" disabled>
    <input type="hidden" name="unrelated_field" value="must-not-be-sent">
    <div class="form-group">
        <button type="submit" name="bn_save" value="Save">Save</button>
        <button type="submit" name="bn_save_close" value="Save and Close">Save and close</button>
        <button type="submit" name="bn_save_stay" value="Save and Stay">Save and stay</button>
        <button type="submit" name="bn_other" value="Other">Other</button>
    </div>
</form>`;

const registered = [];
let form;
let submitEvents;

function respond(body, ok = true) {
    return Promise.resolve({ ok, json: () => Promise.resolve(body) });
}

function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

function checked(overrides = {}) {
    return Object.assign({ state: 'checked', blocks: false, needs_confirm: false, html: '<div class="omnisyn-panel">OK</div>' }, overrides);
}

// Routes every post by its "action" field, as the module endpoints do.
function router(overrides = {}) {
    const handlers = Object.assign({
        init: () => respond({ state: 'init', html: TOOLBAR_HTML }),
        check: () => respond(checked()),
        claim: () => respond({ state: 'checked', html: '<div>claim</div>' }),
        tasks: () => respond({ state: 'tasks', html: '<ul><li>task</li></ul>' })
    }, overrides);
    return jest.fn((url, opts) => handlers[opts.body.get('action')](url, opts));
}

function posts() {
    return global.fetch.mock.calls.map(([url, opts]) => ({
        url,
        method: opts.method,
        entries: Array.from(opts.body.entries()),
        data: Object.fromEntries(opts.body.entries())
    }));
}

function actions() {
    return posts().map((p) => p.data.action);
}

function loadScript() {
    // Every listener the script adds to the document is tracked so the next test starts clean.
    const realAdd = document.addEventListener.bind(document);
    jest.spyOn(document, 'addEventListener').mockImplementation((type, fn, opts) => {
        registered.push([type, fn, opts]);
        realAdd(type, fn, opts);
    });
    new Function(SOURCE)();
}

function click(element) {
    const event = new MouseEvent('click', { bubbles: true, cancelable: true });
    element.dispatchEvent(event);
    return event;
}

async function ready(handlers = {}) {
    global.fetch = router(handlers);
    loadScript();
    await flush();
}

const button = (name) => form.querySelector('button[name="' + name + '"]');
const status = () => document.getElementById('omnisyn-status');

beforeEach(() => {
    document.body.innerHTML = FORM_HTML;
    form = document.getElementById('fee_sheet_form');
    submitEvents = 0;
    // A submit is counted and cancelled so jsdom never tries to navigate.
    form.addEventListener('submit', (e) => {
        submitEvents += 1;
        e.preventDefault();
    });
    form.requestSubmit = jest.fn();
    form.submit = jest.fn();
    window.sessionStorage.clear();
});

afterEach(() => {
    registered.splice(0).forEach(([type, fn, opts]) => document.removeEventListener(type, fn, opts));
    jest.restoreAllMocks();
    delete global.fetch;
    document.body.innerHTML = '';
    window.sessionStorage.clear();
});

describe('omnisyn-fee-sheet.js fail-open', () => {
    test('save interception is registered synchronously: a Save before init completes proceeds with the not-checked badge', async () => {
        global.fetch = jest.fn(() => new Promise(() => {})); // init never answers
        loadScript();

        const event = click(button('bn_save'));

        expect(event.defaultPrevented).toBe(false);
        expect(status()).not.toBeNull();
        expect(status().textContent).toContain(NOT_CHECKED);
        expect(form.requestSubmit).not.toHaveBeenCalled();
        // Only the init post was made: no check was attempted.
        expect(actions()).toEqual(['init']);
        await flush();
        expect(submitEvents).toBe(1);
    });

    test.each([
        ['network failure', () => Promise.reject(new Error('offline'))],
        ['HTTP error', () => respond({ state: 'bogus' }, false)],
        ['wrong state', () => respond({ state: 'bogus', html: '<p>x</p>' })],
        ['missing html', () => respond({ state: 'init' })]
    ])('Save proceeds with the not-checked badge when init failed (%s)', async (name, init) => {
        await ready({ init });

        expect(document.getElementById('omnisyn-toolbar')).toBeNull();
        const event = click(button('bn_save'));

        expect(event.defaultPrevented).toBe(false);
        expect(status().textContent).toContain(NOT_CHECKED);
        expect(actions()).toEqual(['init']);
        await flush();
        expect(submitEvents).toBe(1);
    });

    test('a failed check request fails open: not-checked badge and the save goes ahead', async () => {
        await ready({ check: () => Promise.reject(new Error('timeout')) });

        const saveButton = button('bn_save');
        const event = click(saveButton);
        expect(event.defaultPrevented).toBe(true);
        await flush();

        expect(status().textContent).toContain(NOT_CHECKED);
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(form.requestSubmit).toHaveBeenCalledWith(saveButton);
    });

    test.each([
        ['HTTP 500', () => respond({ state: 'x', html: '<p>ignored</p>' }, false)],
        ['non-string html', () => respond({ state: 'checked', blocks: true, needs_confirm: false, html: 42 })]
    ])('an unusable check response fails open and never blocks (%s)', async (name, check) => {
        await ready({ check });

        click(button('bn_save'));
        await flush();

        expect(status().textContent).toContain(NOT_CHECKED);
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
    });

    test.each([
        ['a null JSON body', () => Promise.resolve({ ok: true, json: () => Promise.resolve(null) })],
        ['a body whose html getter throws', () => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ state: 'checked', get html() { throw new Error('boom'); } })
        })],
        ['unparseable JSON', () => Promise.resolve({ ok: true, json: () => Promise.reject(new SyntaxError('bad json')) })]
    ])('a success handler that fails (%s) fails open and the next Save click is not swallowed', async (name, check) => {
        await ready({ check });

        const saveButton = button('bn_save');
        const first = click(saveButton);
        expect(first.defaultPrevented).toBe(true);
        await flush();

        expect(status().textContent).toContain(NOT_CHECKED);
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(form.requestSubmit).toHaveBeenLastCalledWith(saveButton);

        // Busy was reset: the second click runs a fresh check instead of being ignored.
        const second = click(saveButton);
        expect(second.defaultPrevented).toBe(true);
        await flush();

        expect(actions().filter((a) => a === 'check')).toHaveLength(2);
        expect(form.requestSubmit).toHaveBeenCalledTimes(2);
    });

    test('a Save after a blocked check is not swallowed either: busy is reset on the blocking path', async () => {
        let blocked = true;
        await ready({
            check: () => (blocked ? respond(checked({ blocks: true, html: '<div class="omnisyn-blocking-dialog"></div>' })) : respond(checked()))
        });

        click(button('bn_save'));
        await flush();
        expect(form.requestSubmit).not.toHaveBeenCalled();

        blocked = false;
        click(button('bn_save'));
        await flush();

        expect(actions().filter((a) => a === 'check')).toHaveLength(2);
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
    });

    test('the not-checked text from the toolbar is inserted as text, never as markup', async () => {
        const hostile = '<img src=x onerror="window.__omnisynXss=1">';
        const toolbar = TOOLBAR_HTML.replace('data-msg-not-checked="' + NOT_CHECKED + '"', 'data-msg-not-checked="&lt;img src=x onerror=&quot;window.__omnisynXss=1&quot;&gt;"');
        await ready({ init: () => respond({ state: 'init', html: toolbar }), check: () => Promise.reject(new Error('down')) });

        click(button('bn_save'));
        await flush();

        expect(status().querySelector('img')).toBeNull();
        expect(status().textContent).toBe(hostile);
        expect(window.__omnisynXss).toBeUndefined();
    });
});

describe('omnisyn-fee-sheet.js blocking and confirmation', () => {
    test('BLOCKED shows the blocking dialog and keeps the form from submitting', async () => {
        const dialog = '<div class="omnisyn-blocking-dialog" role="alertdialog"><button type="button" class="omnisyn-go-back">Go back</button></div>';
        await ready({ check: () => respond(checked({ blocks: true, html: dialog })) });

        const event = click(button('bn_save'));
        expect(event.defaultPrevented).toBe(true);
        await flush();

        expect(status().querySelector('.omnisyn-blocking-dialog')).not.toBeNull();
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(form.submit).not.toHaveBeenCalled();
        expect(submitEvents).toBe(0);

        // Go back clears the dialog and still does not submit.
        click(status().querySelector('.omnisyn-go-back'));
        expect(status().children.length).toBe(0);
        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('blocks=true wins even when needs_confirm is also true', async () => {
        await ready({ check: () => respond(checked({ blocks: true, needs_confirm: true })) });

        click(button('bn_save'));
        await flush();

        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('REFERRED (blocks=false) does not block: the form is resubmitted with the clicked button', async () => {
        const html = '<div class="omnisyn-panel omnisyn-status-REFERRED"><li class="omnisyn-blocking-item">Referred item</li></div>';
        await ready({ check: () => respond(checked({ html })) });

        const saveClose = button('bn_save_close');
        const event = click(saveClose);
        expect(event.defaultPrevented).toBe(true);
        await flush();

        expect(status().textContent).toContain('Referred item');
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(form.requestSubmit).toHaveBeenCalledWith(saveClose);
    });

    test.each(['bn_save', 'bn_save_close', 'bn_save_stay'])('requestSubmit receives the submitter %s', async (name) => {
        await ready();

        const submitter = button(name);
        click(submitter);
        await flush();

        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(form.requestSubmit.mock.calls[0][0]).toBe(submitter);
    });

    test('without requestSubmit the submitter is mirrored into a hidden field before form.submit()', async () => {
        await ready();
        form.requestSubmit = undefined;

        click(button('bn_save_stay'));
        await flush();

        const mirror = form.querySelector('input[type="hidden"][name="bn_save_stay"]');
        expect(mirror).not.toBeNull();
        expect(mirror.value).toBe('Save and Stay');
        expect(form.submit).toHaveBeenCalledTimes(1);
    });

    test('an advisory needs the confirm checkbox before Continue resubmits', async () => {
        const html = '<div class="omnisyn-advisory-banner">'
            + '<label><input type="checkbox" class="omnisyn-confirm"> reviewed</label>'
            + '<button type="button" class="omnisyn-continue" disabled>Continue</button></div>';
        await ready({ check: () => respond(checked({ needs_confirm: true, html })) });

        const saveButton = button('bn_save');
        click(saveButton);
        await flush();

        const confirm = status().querySelector('.omnisyn-confirm');
        const next = status().querySelector('.omnisyn-continue');
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(next.disabled).toBe(true);

        confirm.checked = true;
        confirm.dispatchEvent(new Event('change', { bubbles: true }));
        expect(next.disabled).toBe(false);

        confirm.checked = false;
        confirm.dispatchEvent(new Event('change', { bubbles: true }));
        expect(next.disabled).toBe(true);
        expect(form.requestSubmit).not.toHaveBeenCalled();

        confirm.checked = true;
        confirm.dispatchEvent(new Event('change', { bubbles: true }));
        click(next);
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(form.requestSubmit).toHaveBeenCalledWith(saveButton);
    });

    test('an advisory panel with no items still lets the clerk tick confirm and Continue resubmits', async () => {
        // The shape the server renders when OmniSyn reports ADVISORY with an empty advisories list.
        const html = '<div class="omnisyn-confirm-block">'
            + '<div class="omnisyn-advisory">OmniSyn reported an advisory for this claim.</div>'
            + '<label class="omnisyn-confirm-label"><input type="checkbox" class="omnisyn-confirm"> I have reviewed this advisory</label>'
            + '<button type="button" class="omnisyn-continue" disabled>Continue</button></div>';
        await ready({ check: () => respond(checked({ needs_confirm: true, html })) });

        const saveButton = button('bn_save_close');
        const event = click(saveButton);
        expect(event.defaultPrevented).toBe(true);
        await flush();

        const confirm = status().querySelector('.omnisyn-confirm');
        const next = status().querySelector('.omnisyn-continue');
        expect(status().textContent).toContain('OmniSyn reported an advisory for this claim.');
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(next.disabled).toBe(true);

        confirm.checked = true;
        confirm.dispatchEvent(new Event('change', { bubbles: true }));
        expect(next.disabled).toBe(false);
        click(next);

        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(form.requestSubmit).toHaveBeenCalledWith(saveButton);
    });

    test('Go back after an advisory forgets the pending save', async () => {
        const html = '<div><input type="checkbox" class="omnisyn-confirm">'
            + '<button type="button" class="omnisyn-continue">Continue</button>'
            + '<button type="button" class="omnisyn-go-back">Back</button></div>';
        await ready({ check: () => respond(checked({ needs_confirm: true, html })) });

        click(button('bn_save'));
        await flush();
        click(status().querySelector('.omnisyn-go-back'));
        // Continue is gone with the panel, and a stray click on a re-created one must not submit.
        status().innerHTML = '<button type="button" class="omnisyn-continue">Continue</button>';
        click(status().querySelector('.omnisyn-continue'));

        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('a second click while a check is running sends no second request', async () => {
        let release;
        await ready({ check: () => new Promise((resolve) => { release = () => resolve({ ok: true, json: () => Promise.resolve(checked()) }); }) });

        click(button('bn_save'));
        click(button('bn_save'));
        await flush();
        expect(actions().filter((a) => a === 'check')).toHaveLength(1);

        release();
        await flush();
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
    });

    test('buttons that are not save buttons, and clicks outside the fee sheet form, are not intercepted', async () => {
        await ready();
        const outside = document.createElement('button');
        outside.name = 'bn_save';
        document.body.appendChild(outside);

        const other = click(button('bn_other'));
        const stray = click(outside);
        await flush();

        expect(other.defaultPrevented).toBe(false);
        expect(stray.defaultPrevented).toBe(false);
        expect(actions()).toEqual(['init']);
        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('the toolbar check button runs a check without submitting the form', async () => {
        await ready({ check: () => respond(checked({ html: '<p class="omnisyn-panel">Panel</p>' })) });

        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(actions()).toEqual(['init', 'check']);
        expect(status().textContent).toContain('Panel');
        expect(form.requestSubmit).not.toHaveBeenCalled();
    });
});

describe('omnisyn-fee-sheet.js request content', () => {
    test('the check posts to check.php with the csrf token, the checked bill lines and the optional inputs verbatim', async () => {
        await ready();
        document.querySelector('.omnisyn-claim-type').value = 'DAY_SURGERY';
        document.querySelector('.omnisyn-care-setting').value = 'OUTPATIENT';
        document.querySelector('.omnisyn-gross').value = '1234.50';

        click(button('bn_save'));
        await flush();

        const check = posts().filter((p) => p.data.action === 'check');
        expect(check).toHaveLength(1);
        expect(check[0].url).toBe('check.php');
        expect(check[0].method).toBe('POST');
        expect(check[0].entries).toEqual([
            ['csrf_token_form', 'csrf-unit-test'],
            ['action', 'check'],
            ['source', 'post'],
            ['bill[0][code_type]', 'TOSP'],
            ['bill[0][code]', '1B'],
            ['bill[0][price]', '0.10'],
            ['bill[1][del]', '1'],
            ['omnisyn_claim_type', 'DAY_SURGERY'],
            ['omnisyn_care_setting', 'OUTPATIENT'],
            ['omnisyn_gross_sgd', '1234.50']
        ]);
    });

    test('amounts in the returned fragment are shown exactly as the API gave them, as strings', async () => {
        const html = '<table class="omnisyn-settlement"><tr><td class="omnisyn-amount">2200.10</td></tr>'
            + '<tr><td class="omnisyn-amount">0.30</td></tr>'
            + '<tr><td class="omnisyn-amount">1e3</td></tr>'
            + '<tr><td class="omnisyn-amount"><span class="omnisyn-not-assessed">Not assessed</span></td></tr></table>';
        await ready({ check: () => respond(checked({ html })) });

        click(button('bn_save'));
        await flush();

        const cells = Array.from(status().querySelectorAll('.omnisyn-amount')).map((c) => c.textContent);
        expect(cells).toEqual(['2200.10', '0.30', '1e3', 'Not assessed']);
    });

    test('the script contains no arithmetic or number parsing on amounts', () => {
        expect(SOURCE).not.toMatch(/parseFloat|parseInt|toFixed|toPrecision|Math\.|Number\(|\+\s*\d+\.\d|\*\s*100/);
    });

    test('escaped API text in the fragment stays text: no element is created from it', async () => {
        const html = '<div class="omnisyn-reason">&lt;img src=x onerror="window.__omnisynXss=1"&gt; &lt;script&gt;window.__omnisynXss=2&lt;/script&gt;</div>';
        await ready({ check: () => respond(checked({ html })) });

        click(button('bn_save'));
        await flush();

        expect(status().querySelector('img')).toBeNull();
        expect(status().querySelector('script')).toBeNull();
        expect(status().textContent).toContain('<img src=x onerror="window.__omnisynXss=1">');
        expect(window.__omnisynXss).toBeUndefined();
    });
});

describe('omnisyn-fee-sheet.js refresh buttons', () => {
    const PANEL = '<div class="omnisyn-hitl">'
        + '<button type="button" class="omnisyn-refresh-tasks" data-claim-ref="CLM-DEMO-0001">Refresh tasks</button>'
        + '<div class="omnisyn-tasks"></div></div>'
        + '<button type="button" class="omnisyn-refresh-claim" data-claim-ref="CLM-DEMO-0001">Refresh</button>';

    test('Refresh tasks posts to tasks.php with the claim ref and fills only the task list', async () => {
        await ready({ check: () => respond(checked({ html: PANEL })) });
        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        click(status().querySelector('.omnisyn-refresh-tasks'));
        await flush();

        const refresh = posts().filter((p) => p.url === 'tasks.php');
        expect(refresh).toHaveLength(1);
        expect(refresh[0].data).toEqual({ csrf_token_form: 'csrf-unit-test', action: 'tasks', claim_ref: 'CLM-DEMO-0001' });
        expect(status().querySelector('.omnisyn-tasks').textContent).toBe('task');
        expect(status().querySelector('.omnisyn-refresh-claim')).not.toBeNull();
        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('Refresh claim posts action=claim and replaces the panel; a failed refresh changes nothing', async () => {
        await ready({ check: () => respond(checked({ html: PANEL })) });
        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        click(status().querySelector('.omnisyn-refresh-claim'));
        await flush();
        expect(posts().filter((p) => p.url === 'tasks.php')[0].data.action).toBe('claim');
        expect(status().textContent).toBe('claim');

        global.fetch = router({ claim: () => respond({ state: 'invalid' }, false) });
        status().innerHTML = PANEL;
        click(status().querySelector('.omnisyn-refresh-claim'));
        await flush();
        expect(status().querySelector('.omnisyn-refresh-claim')).not.toBeNull();
    });
});

const ENC_KEY = 'ENC-0123456789abcdef01234567';
const MARKER_KEY = 'omnisyn.notchecked.' + ENC_KEY;

function initWithKey(extra = {}) {
    return () => respond(Object.assign({ state: 'init', html: TOOLBAR_HTML, encounter_key: ENC_KEY, check_timeout_ms: 19000 }, extra));
}

function skippedBody(reasonHtml, overrides = {}) {
    const html = '<div class="omnisyn-panel omnisyn-badge"><span class="badge badge-warning">' + NOT_CHECKED + '</span>'
        + reasonHtml + '</div>';
    return Object.assign({ state: 'skipped', blocks: false, needs_confirm: false, html }, overrides);
}

function storedMarker(key = MARKER_KEY) {
    const raw = window.sessionStorage.getItem(key);
    return raw === null ? null : JSON.parse(raw);
}

describe('omnisyn-fee-sheet.js not-checked marker in sessionStorage', () => {
    test('a skipped check stores the skipped state and its reason code, and the save still goes ahead', async () => {
        await ready({
            init: initWithKey(),
            check: () => respond(skippedBody('<span class="omnisyn-skip-reason">TIMEOUT</span>'))
        });

        click(button('bn_save'));
        await flush();

        expect(storedMarker()).toEqual({ state: 'skipped', reason: 'TIMEOUT' });
        expect(window.sessionStorage.length).toBe(1);
        expect(status().textContent).toContain(NOT_CHECKED);
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
    });

    test.each([
        ['lower case', 'timeout'],
        ['too long', 'X'.repeat(33)],
        ['markup', '<b>X</b>'],
        ['inner blank', 'HAS SPACE'],
        ['empty', '']
    ])('a skip reason that is not a plain code is stored as an empty reason (%s)', async (name, reason) => {
        const reasonHtml = '<span class="omnisyn-skip-reason">' + reason.replace(/</g, '&lt;').replace(/>/g, '&gt;') + '</span>';
        await ready({ init: initWithKey(), check: () => respond(skippedBody(reasonHtml)) });

        click(button('bn_save'));
        await flush();

        expect(storedMarker()).toEqual({ state: 'skipped', reason: '' });
    });

    test('a reason of exactly 32 allowed characters is kept', async () => {
        const reason = 'A_1'.repeat(10) + 'ZZ';
        expect(reason).toHaveLength(32);
        await ready({ init: initWithKey(), check: () => respond(skippedBody('<span class="omnisyn-skip-reason">' + reason + '</span>')) });

        click(button('bn_save'));
        await flush();

        expect(storedMarker()).toEqual({ state: 'skipped', reason });
    });

    test('a skipped fragment without a reason element stores an empty reason', async () => {
        await ready({ init: initWithKey(), check: () => respond(skippedBody('')) });

        click(button('bn_save'));
        await flush();

        expect(storedMarker()).toEqual({ state: 'skipped', reason: '' });
    });

    test('a failed check request (fail open) stores the skipped state with no reason', async () => {
        await ready({ init: initWithKey(), check: () => Promise.reject(new Error('timeout')) });

        click(button('bn_save'));
        await flush();

        expect(storedMarker()).toEqual({ state: 'skipped', reason: '' });
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
    });

    test('a Save pressed while the toolbar is not usable stores the skipped state with no reason', async () => {
        // The init answer carries a key but no toolbar markup, so init stops before the page is ready.
        await ready({ init: initWithKey({ html: '<p>no toolbar here</p>' }) });
        expect(document.getElementById('omnisyn-toolbar')).toBeNull();

        const event = click(button('bn_save'));
        await flush();

        expect(event.defaultPrevented).toBe(false);
        expect(status().textContent).toContain(NOT_CHECKED);
        expect(storedMarker()).toEqual({ state: 'skipped', reason: '' });
        expect(actions()).toEqual(['init']);
    });

    test.each([
        ['no key in the init answer', {}, undefined],
        ['an empty key', { encounter_key: '' }, ''],
        ['a key with a blank', { encounter_key: 'bad key' }, 'bad key'],
        ['a key with markup', { encounter_key: '<b>' }, '<b>'],
        ['a key longer than 64 characters', { encounter_key: 'K'.repeat(65) }, 'K'.repeat(65)],
        ['a key that is not a string', { encounter_key: 12345 }, 12345]
    ])('nothing is stored without a usable encounter key (%s)', async (name, extra) => {
        const init = () => respond(Object.assign({ state: 'init', html: TOOLBAR_HTML, check_timeout_ms: 19000 }, extra));
        await ready({ init, check: () => Promise.reject(new Error('down')) });

        click(button('bn_save'));
        await flush();

        expect(status().textContent).toContain(NOT_CHECKED);
        expect(window.sessionStorage.length).toBe(0);
    });

    test('the next page load shows the stored not-checked state with its reason, as text', async () => {
        window.sessionStorage.setItem(MARKER_KEY, JSON.stringify({ state: 'skipped', reason: 'HTTP_5XX' }));

        await ready({ init: initWithKey() });

        const badge = status().querySelector('.omnisyn-badge');
        expect(badge).not.toBeNull();
        expect(status().querySelector('.badge-warning').textContent).toBe(NOT_CHECKED);
        expect(status().querySelector('.omnisyn-skip-reason').textContent).toBe(' HTTP_5XX');
        expect(actions()).toEqual(['init']);
    });

    test('a stored marker with an empty reason shows the badge without a reason', async () => {
        window.sessionStorage.setItem(MARKER_KEY, JSON.stringify({ state: 'skipped', reason: '' }));

        await ready({ init: initWithKey() });

        expect(status().querySelector('.badge-warning').textContent).toBe(NOT_CHECKED);
        expect(status().querySelector('.omnisyn-skip-reason')).toBeNull();
    });

    test('a tampered marker never becomes markup: an unusable reason is dropped', async () => {
        window.sessionStorage.setItem(MARKER_KEY, JSON.stringify({ state: 'skipped', reason: '<img src=x onerror="window.__omnisynXss=3">' }));

        await ready({ init: initWithKey() });

        expect(status().querySelector('img')).toBeNull();
        expect(status().querySelector('.omnisyn-skip-reason')).toBeNull();
        expect(status().querySelector('.badge-warning').textContent).toBe(NOT_CHECKED);
        expect(window.__omnisynXss).toBeUndefined();
    });

    test.each([
        ['another state', JSON.stringify({ state: 'checked', reason: 'TIMEOUT' })],
        ['not JSON', '{not json'],
        ['JSON null', 'null'],
        ['a bare string', '"skipped"']
    ])('a marker that is not a skipped state shows nothing and does not break init (%s)', async (name, raw) => {
        window.sessionStorage.setItem(MARKER_KEY, raw);

        await ready({ init: initWithKey() });

        expect(status().children.length).toBe(0);
        click(button('bn_save'));
        await flush();
        expect(actions()).toEqual(['init', 'check']);
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
    });

    test('the marker of another encounter is not shown', async () => {
        window.sessionStorage.setItem('omnisyn.notchecked.ENC-other', JSON.stringify({ state: 'skipped', reason: 'TIMEOUT' }));

        await ready({ init: initWithKey() });

        expect(status().children.length).toBe(0);
    });

    test('a checked result clears the stored marker of this encounter only', async () => {
        window.sessionStorage.setItem(MARKER_KEY, JSON.stringify({ state: 'skipped', reason: 'TIMEOUT' }));
        window.sessionStorage.setItem('omnisyn.notchecked.ENC-other', JSON.stringify({ state: 'skipped', reason: 'TIMEOUT' }));
        await ready({ init: initWithKey() });
        expect(status().querySelector('.badge-warning')).not.toBeNull();

        click(button('bn_save'));
        await flush();

        expect(window.sessionStorage.getItem(MARKER_KEY)).toBeNull();
        expect(window.sessionStorage.getItem('omnisyn.notchecked.ENC-other')).not.toBeNull();
        expect(status().querySelector('.badge-warning')).toBeNull();
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
    });

    test('a checked result from the toolbar button clears the marker as well', async () => {
        window.sessionStorage.setItem(MARKER_KEY, JSON.stringify({ state: 'skipped', reason: 'TIMEOUT' }));
        await ready({ init: initWithKey() });

        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(window.sessionStorage.getItem(MARKER_KEY)).toBeNull();
    });

    test('a skipped result after a checked one stores the marker again', async () => {
        let answer = checked();
        await ready({ init: initWithKey(), check: () => respond(answer) });

        click(document.querySelector('.omnisyn-check-button'));
        await flush();
        expect(storedMarker()).toBeNull();

        answer = skippedBody('<span class="omnisyn-skip-reason">NETWORK_ERROR</span>');
        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(storedMarker()).toEqual({ state: 'skipped', reason: 'NETWORK_ERROR' });
    });

    test('storage that throws on read does not stop init or the check', async () => {
        jest.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('blocked'); });

        await ready({ init: initWithKey() });

        expect(document.getElementById('omnisyn-toolbar')).not.toBeNull();
        click(button('bn_save'));
        await flush();
        expect(actions()).toEqual(['init', 'check']);
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
    });

    test('storage that throws on write does not stop a skipped check from showing its badge and saving', async () => {
        jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('quota'); });
        await ready({ init: initWithKey(), check: () => respond(skippedBody('<span class="omnisyn-skip-reason">TIMEOUT</span>')) });

        click(button('bn_save'));
        await flush();

        expect(status().textContent).toContain(NOT_CHECKED);
        expect(status().textContent).toContain('TIMEOUT');
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
    });

    test('storage that throws on write does not stop the fail-open badge and saving', async () => {
        jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('quota'); });
        await ready({ init: initWithKey(), check: () => Promise.reject(new Error('down')) });

        click(button('bn_save'));
        await flush();

        expect(status().textContent).toContain(NOT_CHECKED);
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
    });

    test('storage that throws on write does not stop the not-checked badge when the toolbar never came up', async () => {
        jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('quota'); });
        await ready({ init: initWithKey({ html: '<p>no toolbar here</p>' }) });

        const event = click(button('bn_save'));
        await flush();

        expect(event.defaultPrevented).toBe(false);
        expect(status().textContent).toContain(NOT_CHECKED);
        expect(submitEvents).toBe(1);
    });

    test('storage that throws on remove does not stop a checked result from saving', async () => {
        jest.spyOn(Storage.prototype, 'removeItem').mockImplementation(() => { throw new Error('blocked'); });
        await ready({ init: initWithKey() });

        click(button('bn_save'));
        await flush();

        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(status().textContent).toContain('OK');
    });

    test('the stored marker holds only a state word and a reason code', async () => {
        await ready({
            init: initWithKey(),
            check: () => respond(skippedBody('<span class="omnisyn-skip-reason">TIMEOUT</span>'))
        });
        document.querySelector('.omnisyn-gross').value = '1234.50';

        click(button('bn_save'));
        await flush();

        expect(Object.keys(storedMarker()).sort()).toEqual(['reason', 'state']);
        expect(window.sessionStorage.getItem(MARKER_KEY)).not.toMatch(/1234|TOSP|1B|csrf/);
    });
});

describe('omnisyn-fee-sheet.js Continue button', () => {
    const ADVISORY_HTML = '<div class="omnisyn-confirm-block">'
        + '<label><input type="checkbox" class="omnisyn-confirm"> reviewed</label>'
        + '<button type="button" class="omnisyn-continue" disabled>Continue</button></div>';
    const advisory = () => respond(checked({ needs_confirm: true, html: ADVISORY_HTML }));

    function tick(on) {
        const confirm = status().querySelector('.omnisyn-confirm');
        confirm.checked = on;
        confirm.dispatchEvent(new Event('change', { bubbles: true }));
    }

    test('a check from the toolbar leaves Continue hidden and disabled, and clicking it submits nothing', async () => {
        await ready({ check: advisory });

        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        const next = status().querySelector('.omnisyn-continue');
        expect(next).not.toBeNull();
        expect(next.hidden).toBe(true);
        expect(next.disabled).toBe(true);
        tick(true);
        expect(next.hidden).toBe(true);
        click(next);
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(form.submit).not.toHaveBeenCalled();
    });

    test('with a Save waiting Continue is shown, stays disabled until the box is ticked, then resubmits that Save', async () => {
        await ready({ check: advisory });
        const saveButton = button('bn_save_stay');

        click(saveButton);
        await flush();

        const next = status().querySelector('.omnisyn-continue');
        expect(next.hidden).toBe(false);
        expect(next.disabled).toBe(true);
        tick(true);
        expect(next.disabled).toBe(false);
        expect(next.hidden).toBe(false);
        click(next);
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(form.requestSubmit).toHaveBeenCalledWith(saveButton);
    });

    test('a ticked box without a pending Save does not make Continue usable', async () => {
        await ready({ check: advisory });

        click(document.querySelector('.omnisyn-check-button'));
        await flush();
        tick(true);
        click(status().querySelector('.omnisyn-continue'));

        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('a toolbar check after a Save that needed confirmation forgets that Save', async () => {
        await ready({ check: advisory });

        click(button('bn_save'));
        await flush();
        expect(status().querySelector('.omnisyn-continue').hidden).toBe(false);

        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        const next = status().querySelector('.omnisyn-continue');
        expect(next.hidden).toBe(true);
        tick(true);
        click(next);
        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('Go back hides the pending Save: a later toolbar check shows Continue hidden', async () => {
        await ready({
            check: () => respond(checked({
                needs_confirm: true,
                html: ADVISORY_HTML + '<button type="button" class="omnisyn-go-back">Back</button>'
            }))
        });

        click(button('bn_save'));
        await flush();
        click(status().querySelector('.omnisyn-go-back'));
        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(status().querySelector('.omnisyn-continue').hidden).toBe(true);
    });

    test('a result without a Continue button is handled without error', async () => {
        await ready();

        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(status().querySelector('.omnisyn-continue')).toBeNull();
        expect(status().textContent).toContain('OK');
    });
});

describe('omnisyn-fee-sheet.js check timeout', () => {
    function timeouts() {
        return window.setTimeout.mock.calls.map((call) => call[1]).filter((delay) => typeof delay === 'number' && delay >= 1000);
    }

    test('the check request is aborted after check_timeout_ms from init; plain requests keep 15 s', async () => {
        jest.spyOn(window, 'setTimeout');
        await ready({ init: initWithKey({ check_timeout_ms: 19000 }) });

        click(button('bn_save'));
        await flush();

        expect(timeouts()).toEqual([15000, 19000]);
    });

    test('the toolbar button uses the same check timeout', async () => {
        jest.spyOn(window, 'setTimeout');
        await ready({ init: initWithKey({ check_timeout_ms: 25000 }) });

        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(timeouts()).toEqual([15000, 25000]);
    });

    test.each([
        ['absent', {}],
        ['zero', { check_timeout_ms: 0 }],
        ['negative', { check_timeout_ms: -5 }],
        ['a string', { check_timeout_ms: '19000' }],
        ['null', { check_timeout_ms: null }]
    ])('without a usable check_timeout_ms the check falls back to 30 s (%s)', async (name, extra) => {
        jest.spyOn(window, 'setTimeout');
        const init = () => respond(Object.assign({ state: 'init', html: TOOLBAR_HTML, encounter_key: ENC_KEY }, extra));
        await ready({ init });

        click(button('bn_save'));
        await flush();

        expect(timeouts()).toEqual([15000, 30000]);
    });

    test('a refresh after a check still uses the plain 15 s timeout', async () => {
        jest.spyOn(window, 'setTimeout');
        const panel = '<button type="button" class="omnisyn-refresh-claim" data-claim-ref="CLM-DEMO-0001">Refresh</button>';
        await ready({ init: initWithKey({ check_timeout_ms: 19000 }), check: () => respond(checked({ html: panel })) });
        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        click(status().querySelector('.omnisyn-refresh-claim'));
        await flush();

        expect(timeouts()).toEqual([15000, 19000, 15000]);
    });

    test('when that timer fires the check request is aborted, and not before', async () => {
        jest.spyOn(window, 'setTimeout');
        await ready({ init: initWithKey({ check_timeout_ms: 19000 }), check: () => new Promise(() => {}) });

        click(button('bn_save'));
        await flush();

        const checkCall = global.fetch.mock.calls.find(([, opts]) => opts.body.get('action') === 'check');
        expect(checkCall[1].signal.aborted).toBe(false);
        const timer = window.setTimeout.mock.calls.find((call) => call[1] === 19000);
        timer[0]();
        expect(checkCall[1].signal.aborted).toBe(true);
    });
});

// An answer with an explicit HTTP status; `ok` follows the 2xx range as fetch does.
function respondStatus(body, statusCode) {
    return Promise.resolve({ ok: statusCode >= 200 && statusCode < 300, status: statusCode, json: () => Promise.resolve(body) });
}

function respondBadJson(statusCode) {
    return Promise.resolve({
        ok: statusCode >= 200 && statusCode < 300,
        status: statusCode,
        json: () => Promise.reject(new SyntaxError('Unexpected token'))
    });
}

describe('omnisyn-fee-sheet.js init: inactive states stay silent', () => {
    const INACTIVE_STATES = ['setup', 'disabled', 'forbidden', 'unavailable'];
    const SILENT_STATUSES = [200, 403, 404];

    const silentCases = [];
    INACTIVE_STATES.forEach((state) => {
        SILENT_STATUSES.forEach((statusCode) => silentCases.push([state, statusCode]));
    });

    test.each(silentCases)('state %s with HTTP %i: no badge, no toolbar, Save untouched', async (state, statusCode) => {
        await ready({ init: () => respondStatus({ state }, statusCode) });

        expect(document.getElementById('omnisyn-toolbar')).toBeNull();
        const event = click(button('bn_save'));

        expect(event.defaultPrevented).toBe(false);
        expect(status()).toBeNull();
        expect(document.querySelector('.omnisyn-badge')).toBeNull();
        expect(document.body.textContent).not.toContain(NOT_CHECKED);
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(actions()).toEqual(['init']);
        expect(window.sessionStorage.length).toBe(0);
        await flush();
        expect(submitEvents).toBe(1);
    });

    test.each(['bn_save', 'bn_save_close', 'bn_save_stay'])('an inactive answer leaves %s untouched and makes no check call', async (name) => {
        await ready({ init: () => respondStatus({ state: 'setup' }, 200) });

        const event = click(button(name));

        expect(event.defaultPrevented).toBe(false);
        expect(actions()).toEqual(['init']);
        expect(status()).toBeNull();
        await flush();
        expect(submitEvents).toBe(1);
    });

    test('inactive stays in force for a second Save', async () => {
        await ready({ init: () => respondStatus({ state: 'forbidden' }, 403) });

        click(button('bn_save'));
        const second = click(button('bn_save_close'));

        expect(second.defaultPrevented).toBe(false);
        expect(status()).toBeNull();
        expect(actions()).toEqual(['init']);
    });

    test('a Save pressed before init answers shows the badge; once init says inactive later Saves are silent', async () => {
        let answer;
        global.fetch = jest.fn(() => new Promise((resolve) => {
            answer = resolve;
        }));
        loadScript();

        const early = click(button('bn_save'));
        expect(early.defaultPrevented).toBe(false);
        expect(status().textContent).toContain(NOT_CHECKED);

        answer({ ok: true, status: 200, json: () => Promise.resolve({ state: 'forbidden' }) });
        await flush();

        const late = click(button('bn_save'));
        expect(late.defaultPrevented).toBe(false);
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(actions()).toEqual(['init']);
    });
});

describe('omnisyn-fee-sheet.js init: real failures leave Save showing not checked', () => {
    const failureCases = [];
    ['setup', 'disabled', 'forbidden', 'unavailable'].forEach((state) => {
        [500, 502, 503].forEach((statusCode) => failureCases.push([state, statusCode]));
    });
    // A 4xx other than 403 and 404 is not a recognised refusal either.
    failureCases.push(['forbidden', 400], ['setup', 401], ['disabled', 429]);
    // The toolbar answer is only trusted on success.
    failureCases.push(['init', 403], ['init', 404], ['init', 500]);

    test.each(failureCases)('state %s with HTTP %i is a real failure: Save proceeds with the not-checked badge', async (state, statusCode) => {
        await ready({ init: () => respondStatus({ state, html: TOOLBAR_HTML }, statusCode) });

        expect(document.getElementById('omnisyn-toolbar')).toBeNull();
        const event = click(button('bn_save'));

        expect(event.defaultPrevented).toBe(false);
        expect(status()).not.toBeNull();
        expect(status().textContent).toContain(NOT_CHECKED);
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(actions()).toEqual(['init']);
        await flush();
        expect(submitEvents).toBe(1);
    });

    const otherAnswers = [
        ['a network error', () => Promise.reject(new TypeError('Failed to fetch'))],
        ['an aborted request', () => Promise.reject(Object.assign(new Error('The operation was aborted'), { name: 'AbortError' }))],
        ['a malformed body on 200', () => respondBadJson(200)],
        ['a malformed body on 500', () => respondBadJson(500)],
        ['a malformed body on 403', () => respondBadJson(403)],
        ['an empty-object body', () => respondStatus({}, 200)],
        ['a null body', () => respondStatus(null, 200)],
        ['a string body', () => respondStatus('forbidden', 200)],
        ['a numeric state', () => respondStatus({ state: 403 }, 200)],
        ['an unknown state', () => respondStatus({ state: 'mystery' }, 200)],
        ['the residency state', () => respondStatus({ state: 'residency' }, 200)],
        ['a checked state on init', () => respondStatus({ state: 'checked', html: '<p>x</p>' }, 200)],
        ['an init state without html', () => respondStatus({ state: 'init' }, 200)],
        ['an init state with non-string html', () => respondStatus({ state: 'init', html: 5 }, 200)]
    ];

    test.each(otherAnswers)('%s leaves Save showing not checked', async (name, init) => {
        await ready({ init });

        expect(document.getElementById('omnisyn-toolbar')).toBeNull();
        const event = click(button('bn_save'));

        expect(event.defaultPrevented).toBe(false);
        expect(status()).not.toBeNull();
        expect(status().textContent).toContain(NOT_CHECKED);
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(actions()).toEqual(['init']);
        await flush();
        expect(submitEvents).toBe(1);
    });

    test('a successful init still intercepts Save and runs a check (contrast with the inactive states)', async () => {
        await ready({ init: () => respondStatus({ state: 'init', html: TOOLBAR_HTML }, 200) });

        expect(document.getElementById('omnisyn-toolbar')).not.toBeNull();
        const event = click(button('bn_save'));

        expect(event.defaultPrevented).toBe(true);
        await flush();
        expect(actions()).toEqual(['init', 'check']);
    });
});
