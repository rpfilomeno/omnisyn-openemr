/**
 * @jest-environment jsdom
 */

/**
 * Plan omnisyn-require-gross, panel side: a Check or Save with a blank gross on a claim type that prices from one
 * makes no request, shows "Enter the gross amount" inline, marks the gross input invalid and holds the Save without
 * any blocking treatment. A gross of 0 is an amount. ONCOLOGY and scheme CDL are exempt. A server `needs_gross` reply
 * is treated the same way and leaves no "not checked" marker.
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

const SCRIPT_PATH = path.resolve(
    path.dirname(module.filename),
    '../../interface/modules/custom_modules/oe-module-omnisyn/public/js/omnisyn-fee-sheet.js'
);
const SOURCE = fs.readFileSync(SCRIPT_PATH, 'utf8');

const MESSAGE = 'Enter the gross amount';
const NOT_CHECKED = 'OmniSyn: not checked';
const ENC_KEY = 'ENC-0123456789abcdef01234567';
const MARKER_KEY = 'omnisyn.notchecked.' + ENC_KEY;

// The same attributes and fields as templates/omnisyn/toolbar.html.twig renders.
const TOOLBAR_HTML = `
<div id="omnisyn-toolbar" class="omnisyn-toolbar"
     data-msg-not-checked="${NOT_CHECKED}"
     data-gross-exempt-claim-types="ONCOLOGY"
     data-gross-exempt-scheme="CDL"
     data-msg-need-gross="${MESSAGE}"
     data-msg-checking="OmniSyn: checking">
    <button type="button" class="btn btn-secondary omnisyn-check-button">Check with OmniSyn</button>
    <span class="omnisyn-optional small">
        <select class="omnisyn-claim-type">
            <option value="">Claim type</option>
            <option value="ACUTE_GP">ACUTE_GP</option>
            <option value="DAY_SURGERY">DAY_SURGERY</option>
            <option value="ONCOLOGY">ONCOLOGY</option>
            <option value="WORK_INJURY">WORK_INJURY</option>
        </select>
        <select class="omnisyn-care-setting">
            <option value="">Care setting</option>
            <option value="OUTPATIENT">OUTPATIENT</option>
        </select>
        <input type="text" class="omnisyn-gross" id="omnisyn-gross" inputmode="decimal" placeholder="Gross SGD">
        <select class="omnisyn-extra" data-omnisyn-key="scheme">
            <option value="">Scheme</option>
            <option value="CDMP">CDMP</option>
            <option value="CDL">CDL</option>
        </select>
        <select class="omnisyn-extra" data-omnisyn-key="accident_flag">
            <option value="">Accident flag</option>
            <option value="NO">NO</option>
            <option value="WORKPLACE">WORKPLACE</option>
            <option value="NON_WORKPLACE">NON_WORKPLACE</option>
        </select>
    </span>
</div>
<div id="omnisyn-status" class="omnisyn-status" aria-live="polite"></div>`;

const FORM_HTML = `
<form id="fee_sheet_form" method="post" action="/fee_sheet.php">
    <input type="hidden" name="csrf_token_form" value="csrf-unit-test">
    <input type="hidden" name="bill[0][code_type]" value="TOSP">
    <input type="hidden" name="bill[0][code]" value="1B">
    <div class="form-group">
        <button type="submit" name="bn_save" value="Save">Save</button>
        <button type="submit" name="bn_save_close" value="Save and Close">Save and close</button>
        <button type="submit" name="bn_save_stay" value="Save and Stay">Save and stay</button>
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

function needsGrossBody() {
    return {
        state: 'needs_gross',
        blocks: false,
        needs_confirm: false,
        needs_input: true,
        html: '<div class="omnisyn-panel omnisyn-badge" data-omnisyn-state="needs_gross"><span class="badge badge-warning" role="alert">' + MESSAGE + '</span></div>'
    };
}

function router(overrides = {}) {
    const handlers = Object.assign({
        init: () => respond({ state: 'init', html: TOOLBAR_HTML, encounter_key: ENC_KEY }),
        check: () => respond(checked())
    }, overrides);
    return jest.fn((url, opts) => handlers[opts.body.get('action')](url, opts));
}

function posts() {
    return global.fetch.mock.calls.map(([url, opts]) => ({
        url,
        data: Object.fromEntries(opts.body.entries())
    }));
}

function checkPosts() {
    return posts().filter((p) => p.data.action === 'check');
}

function loadScript() {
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
const gross = () => document.querySelector('.omnisyn-gross');
const claimType = () => document.querySelector('.omnisyn-claim-type');
const scheme = () => document.querySelector('[data-omnisyn-key="scheme"]');
const accidentFlag = () => document.querySelector('[data-omnisyn-key="accident_flag"]');

function type(input, value) {
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
}

function pick(select, value) {
    select.value = value;
    select.dispatchEvent(new Event('change', { bubbles: true }));
}

beforeEach(() => {
    document.body.innerHTML = FORM_HTML;
    form = document.getElementById('fee_sheet_form');
    submitEvents = 0;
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

describe('Check with OmniSyn and a blank gross', () => {
    test.each([
        ['empty', ''],
        ['spaces', '   ']
    ])('makes no request, shows the message, marks the gross invalid and focuses it (%s)', async (name, value) => {
        await ready();
        pick(claimType(), 'ACUTE_GP');
        type(gross(), value);

        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(checkPosts()).toHaveLength(0);
        expect(global.fetch).toHaveBeenCalledTimes(1); // the init post only
        expect(status().textContent).toContain(MESSAGE);
        expect(status().textContent).not.toContain(NOT_CHECKED);
        expect(gross().getAttribute('aria-invalid')).toBe('true');
        expect(document.activeElement).toBe(gross());
    });

    test('a blank claim type is not exempt', async () => {
        await ready();
        pick(claimType(), '');

        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(checkPosts()).toHaveLength(0);
        expect(status().textContent).toContain(MESSAGE);
    });

    test('typing in the gross clears aria-invalid', async () => {
        await ready();
        pick(claimType(), 'ACUTE_GP');
        click(document.querySelector('.omnisyn-check-button'));
        await flush();
        expect(gross().getAttribute('aria-invalid')).toBe('true');

        type(gross(), '1');

        expect(gross().hasAttribute('aria-invalid')).toBe(false);
    });

    test('the message is built as text, never as markup', async () => {
        await ready();
        pick(claimType(), 'ACUTE_GP');
        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(status().querySelector('script, img')).toBeNull();
        expect(status().textContent.trim()).toBe(MESSAGE);
    });

    test('with an amount the check is posted with the amount exactly as typed', async () => {
        await ready();
        pick(claimType(), 'ACUTE_GP');
        type(gross(), '123.45');

        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(checkPosts()).toHaveLength(1);
        expect(checkPosts()[0].data.omnisyn_gross_sgd).toBe('123.45');
        expect(checkPosts()[0].data.omnisyn_claim_type).toBe('ACUTE_GP');
    });
});

describe('Save with a blank gross', () => {
    test.each(['bn_save', 'bn_save_close', 'bn_save_stay'])('%s is held: no request, no submit, no Continue button', async (name) => {
        await ready();
        pick(claimType(), 'ACUTE_GP');

        const event = click(button(name));
        await flush();

        expect(event.defaultPrevented).toBe(true);
        expect(checkPosts()).toHaveLength(0);
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(form.submit).not.toHaveBeenCalled();
        expect(submitEvents).toBe(0);
        expect(status().querySelector('.omnisyn-continue')).toBeNull();
        expect(status().textContent).toContain(MESSAGE);
        expect(gross().getAttribute('aria-invalid')).toBe('true');
        expect(document.activeElement).toBe(gross());
    });

    test('the hold is not a block: no blocking dialog and no BLOCKED state in the status', async () => {
        await ready();
        pick(claimType(), 'ACUTE_GP');

        click(button('bn_save'));
        await flush();

        expect(document.querySelector('dialog')).toBeNull();
        expect(status().querySelector('[data-omnisyn-state="blocked"], [data-omnisyn-status="BLOCKED"]')).toBeNull();
        expect(status().textContent).not.toContain(NOT_CHECKED);
    });

    test('a second Save, still blank, is held again with still no request', async () => {
        await ready();
        pick(claimType(), 'ACUTE_GP');

        click(button('bn_save'));
        await flush();
        click(button('bn_save_close'));
        await flush();

        expect(checkPosts()).toHaveLength(0);
        expect(form.requestSubmit).not.toHaveBeenCalled();
    });
});

describe('a gross of 0 and the exemptions', () => {
    test.each(['0', '0.00'])('a gross of %s is an amount: Save posts it and goes ahead', async (value) => {
        await ready();
        pick(claimType(), 'ACUTE_GP');
        type(gross(), value);

        const saveButton = button('bn_save');
        click(saveButton);
        await flush();

        expect(checkPosts()).toHaveLength(1);
        expect(checkPosts()[0].data.omnisyn_gross_sgd).toBe(value);
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(form.requestSubmit).toHaveBeenCalledWith(saveButton);
        expect(status().textContent).not.toContain(MESSAGE);
    });

    test('ONCOLOGY with a blank gross posts and proceeds on a reply that does not block', async () => {
        await ready();
        pick(claimType(), 'ONCOLOGY');

        const saveButton = button('bn_save');
        click(saveButton);
        await flush();

        expect(checkPosts()).toHaveLength(1);
        expect(checkPosts()[0].data.omnisyn_claim_type).toBe('ONCOLOGY');
        expect(checkPosts()[0].data.omnisyn_gross_sgd).toBe('');
        expect(form.requestSubmit).toHaveBeenCalledWith(saveButton);
        expect(status().textContent).not.toContain(MESSAGE);
    });

    test('scheme CDL with a blank claim type and a blank gross posts and proceeds', async () => {
        await ready();
        pick(claimType(), '');
        pick(scheme(), 'CDL');

        click(button('bn_save'));
        await flush();

        expect(checkPosts()).toHaveLength(1);
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
    });

    test('scheme CDMP is not exempt', async () => {
        await ready();
        pick(claimType(), '');
        pick(scheme(), 'CDMP');

        click(button('bn_save'));
        await flush();

        expect(checkPosts()).toHaveLength(0);
        expect(status().textContent).toContain(MESSAGE);
    });

    test('ONCOLOGY with a blank gross also posts for the Check button', async () => {
        await ready();
        pick(claimType(), 'ONCOLOGY');

        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(checkPosts()).toHaveLength(1);
    });
});

describe('a server needs_gross reply', () => {
    test('holds the Save, shows the message, and a later Save with an amount submits with its own submitter', async () => {
        let answer = needsGrossBody();
        await ready({ check: () => respond(answer) });
        pick(claimType(), 'ACUTE_GP');
        type(gross(), '55'); // the module accepted the amount, the server still asks (older rules)

        const first = button('bn_save_close');
        click(first);
        await flush();

        expect(checkPosts()).toHaveLength(1);
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(submitEvents).toBe(0);
        expect(status().textContent).toContain(MESSAGE);
        expect(status().querySelector('.omnisyn-continue')).toBeNull();
        expect(gross().getAttribute('aria-invalid')).toBe('true');

        answer = checked();
        type(gross(), '2200');
        const second = button('bn_save_stay');
        click(second);
        await flush();

        expect(checkPosts()).toHaveLength(2);
        expect(checkPosts()[1].data.omnisyn_gross_sgd).toBe('2200');
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(form.requestSubmit).toHaveBeenCalledWith(second);
        expect(gross().hasAttribute('aria-invalid')).toBe(false);
    });

    test('a Check button answer of needs_gross shows the message and does not touch the Save', async () => {
        await ready({ check: () => respond(needsGrossBody()) });
        pick(claimType(), 'ACUTE_GP');
        type(gross(), '55');

        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(status().textContent).toContain(MESSAGE);
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(status().querySelector('.omnisyn-continue')).toBeNull();
    });
});

describe('the not-checked marker in sessionStorage', () => {
    test('needs_gross from the server stores nothing', async () => {
        await ready({ check: () => respond(needsGrossBody()) });
        pick(claimType(), 'ACUTE_GP');
        type(gross(), '55');

        click(button('bn_save'));
        await flush();

        expect(window.sessionStorage.getItem(MARKER_KEY)).toBeNull();
        expect(window.sessionStorage.length).toBe(0);
    });

    test('the local hold stores nothing either', async () => {
        await ready();
        pick(claimType(), 'ACUTE_GP');

        click(button('bn_save'));
        await flush();

        expect(window.sessionStorage.length).toBe(0);
    });

    test('a skipped check still stores its marker and the Save goes ahead (unchanged)', async () => {
        const html = '<div class="omnisyn-panel omnisyn-badge"><span class="badge badge-warning">' + NOT_CHECKED
            + '</span><span class="omnisyn-skip-reason">TIMEOUT</span></div>';
        await ready({ check: () => respond({ state: 'skipped', blocks: false, needs_confirm: false, html }) });
        pick(claimType(), 'ACUTE_GP');
        type(gross(), '55');

        click(button('bn_save'));
        await flush();

        expect(JSON.parse(window.sessionStorage.getItem(MARKER_KEY))).toEqual({ state: 'skipped', reason: 'TIMEOUT' });
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
    });
});

describe('a work injury claim with scheme CDL and a workplace accident', () => {
    test('needs no gross: Save posts, proceeds and shows no message', async () => {
        await ready();
        pick(claimType(), 'WORK_INJURY');
        pick(scheme(), 'CDL');
        pick(accidentFlag(), 'WORKPLACE');

        const saveButton = button('bn_save');
        click(saveButton);
        await flush();

        expect(checkPosts()).toHaveLength(1);
        expect(checkPosts()[0].data.omnisyn_claim_type).toBe('WORK_INJURY');
        expect(checkPosts()[0].data.omnisyn_gross_sgd).toBe('');
        expect(form.requestSubmit).toHaveBeenCalledWith(saveButton);
        expect(status().textContent).not.toContain(MESSAGE);
    });

    test('the Check button posts it too', async () => {
        await ready();
        pick(claimType(), 'WORK_INJURY');
        pick(scheme(), 'CDL');
        pick(accidentFlag(), 'WORKPLACE');

        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(checkPosts()).toHaveLength(1);
        expect(status().textContent).not.toContain(MESSAGE);
    });

    test('a work injury with a workplace accident and no scheme still needs a gross', async () => {
        await ready();
        pick(claimType(), 'WORK_INJURY');
        pick(accidentFlag(), 'WORKPLACE');

        click(button('bn_save'));
        await flush();

        expect(checkPosts()).toHaveLength(0);
        expect(status().textContent).toContain(MESSAGE);
        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('a server needs_gross for a claim type that is not WORK_INJURY (CDL, workplace accident) holds the Save', async () => {
        await ready({ check: () => respond(needsGrossBody()) });
        pick(claimType(), 'ACUTE_GP');
        pick(scheme(), 'CDL');
        pick(accidentFlag(), 'WORKPLACE');

        click(button('bn_save'));
        await flush();

        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(status().textContent).toContain(MESSAGE);
    });
});

function deferred() {
    let resolve;
    const promise = new Promise((r) => {
        resolve = r;
    });
    return { promise, resolve };
}

describe('a local hold invalidates a check that is still in flight', () => {
    test('a late answer does not overwrite the message of a later Check hold', async () => {
        const slow = deferred();
        await ready({ check: () => slow.promise });
        pick(claimType(), 'ACUTE_GP');
        type(gross(), '55');
        click(document.querySelector('.omnisyn-check-button'));
        await flush();
        expect(checkPosts()).toHaveLength(1);

        type(gross(), '');
        click(document.querySelector('.omnisyn-check-button'));
        await flush();
        expect(status().textContent).toContain(MESSAGE);

        slow.resolve({ ok: true, json: () => Promise.resolve(checked({ html: '<div class="omnisyn-panel">LATE-RESULT</div>' })) });
        await flush();

        expect(status().textContent).toContain(MESSAGE);
        expect(status().textContent).not.toContain('LATE-RESULT');
        expect(checkPosts()).toHaveLength(1);
    });

    test('a late answer does not overwrite the message of a later Save hold, and nothing is submitted', async () => {
        const slow = deferred();
        await ready({ check: () => slow.promise });
        pick(claimType(), 'ACUTE_GP');
        type(gross(), '55');
        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        type(gross(), '');
        click(button('bn_save'));
        await flush();
        expect(status().textContent).toContain(MESSAGE);

        slow.resolve({ ok: true, json: () => Promise.resolve(checked({ html: '<div class="omnisyn-panel">LATE-RESULT</div>' })) });
        await flush();

        expect(status().textContent).toContain(MESSAGE);
        expect(status().textContent).not.toContain('LATE-RESULT');
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(submitEvents).toBe(0);
    });
});

describe('Continue after a needs_confirm result', () => {
    const ADVISORY_HTML = '<div class="omnisyn-confirm-block">'
        + '<label><input type="checkbox" class="omnisyn-confirm"> reviewed</label>'
        + '<button type="button" class="omnisyn-continue" disabled>Continue</button></div>';

    async function toContinue() {
        await ready({ check: () => respond(checked({ needs_confirm: true, html: ADVISORY_HTML })) });
        pick(claimType(), 'ACUTE_GP');
        type(gross(), '55');
        click(button('bn_save'));
        await flush();
        const confirm = status().querySelector('.omnisyn-confirm');
        confirm.checked = true;
        confirm.dispatchEvent(new Event('change', { bubbles: true }));
        expect(status().querySelector('.omnisyn-continue').disabled).toBe(false);
    }

    test('with the gross blanked, Continue shows the message and sends and submits nothing', async () => {
        await toContinue();
        expect(checkPosts()).toHaveLength(1);

        type(gross(), '');
        click(status().querySelector('.omnisyn-continue'));
        await flush();

        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(form.submit).not.toHaveBeenCalled();
        expect(submitEvents).toBe(0);
        expect(checkPosts()).toHaveLength(1);
        expect(status().textContent).toContain(MESSAGE);
        expect(gross().getAttribute('aria-invalid')).toBe('true');
    });

    test('and the pending Save is cleared: a later Check does not submit the form', async () => {
        await toContinue();
        type(gross(), '');
        click(status().querySelector('.omnisyn-continue'));
        await flush();

        type(gross(), '55');
        click(document.querySelector('.omnisyn-check-button'));
        await flush();

        expect(checkPosts()).toHaveLength(2);
        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(submitEvents).toBe(0);
    });

    test('control: with the gross still there, Continue submits with the original button', async () => {
        await toContinue();

        click(status().querySelector('.omnisyn-continue'));
        await flush();

        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
        expect(form.requestSubmit).toHaveBeenCalledWith(button('bn_save'));
    });
});
