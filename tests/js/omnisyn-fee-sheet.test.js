/**
 * @jest-environment jsdom
 */

/**
 * Tests for the OmniSyn fee sheet hook (omnisyn-fee-sheet.js): save interception, fail-open,
 * blocking, advisory confirmation, resubmit through requestSubmit(submitter), verbatim amounts and
 * text-only insertion of escaped API content.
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
        <input type="text" class="omnisyn-gross" inputmode="decimal" placeholder="Gross SGD">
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
});

afterEach(() => {
    registered.splice(0).forEach(([type, fn, opts]) => document.removeEventListener(type, fn, opts));
    jest.restoreAllMocks();
    delete global.fetch;
    document.body.innerHTML = '';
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
        ['HTTP error', () => respond({ state: 'disabled' }, false)],
        ['wrong state', () => respond({ state: 'setup', html: '<p>x</p>' })],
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
