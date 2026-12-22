/**
 * @jest-environment jsdom
 */

/**
 * Plan omnisyn-saved-sheet-toolbar, criteria 18 and 19: the toolbar of a saved fee sheet is locked (the two selects
 * disabled with a value, Gross SGD readonly) and has no demo scenario dropdown. The Save click, the toolbar Check
 * button and the print request still post the locked values, and a pending demo flag at load fills nothing,
 * does not throw and is consumed.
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

const CSRF = 'csrf-unit-test';
const DEMO_KEY = 'omnisyn.demoscenario.enc1';

// The saved-sheet markup of templates/omnisyn/toolbar.html.twig: selects disabled with the stored option selected,
// gross readonly, data-saved on the root, no omnisyn-demo block.
const LOCKED_TOOLBAR_HTML = `
<div id="omnisyn-toolbar" class="omnisyn-toolbar" data-saved="1"
     data-msg-not-checked="OmniSyn: not checked"
     data-msg-checking="OmniSyn: checking"
     data-msg-scenario-busy="Adding scenario lines...">
    <button type="button" class="btn btn-primary btn-sm omnisyn-check-button">Check with OmniSyn</button>
    <span class="omnisyn-optional small">
        <select id="omnisyn-claim-type" class="form-control form-control-sm omnisyn-claim-type" disabled>
            <option value="">Claim type</option>
            <option value="DAY_SURGERY">DAY_SURGERY</option>
            <option value="ONCOLOGY" selected>ONCOLOGY</option>
        </select>
        <select id="omnisyn-care-setting" class="form-control form-control-sm omnisyn-care-setting" disabled>
            <option value="">Care setting</option>
            <option value="OUTPATIENT" selected>OUTPATIENT</option>
            <option value="INPATIENT">INPATIENT</option>
        </select>
        <input type="text" id="omnisyn-gross" class="form-control form-control-sm omnisyn-gross" inputmode="decimal" placeholder="Gross SGD" value="300.30" readonly>
    </span>
</div>
<div id="omnisyn-status" class="omnisyn-status" aria-live="polite"></div>`;

const PANEL_HTML = `
<div class="omnisyn-panel omnisyn-result" data-omnisyn-state="checked" data-omnisyn-status="CLEARED">
    <div class="omnisyn-print-actions">
        <button type="button" class="omnisyn-print-estimate" data-claim-ref="CLM-DEMO-0001" data-omnisyn-print-error="The estimate could not be printed.">Print patient cost estimate</button>
        <div class="omnisyn-print-status" role="status"></div>
    </div>
</div>`;

const FORM_HTML = `
<form id="fee_sheet_form" method="post" action="/fee_sheet.php">
    <input type="hidden" name="csrf_token_form" value="${CSRF}">
    <input type="hidden" name="bill[0][code_type]" value="TOSP">
    <input type="hidden" name="bill[0][code]" value="1B">
    <div class="form-group">
        <button type="submit" name="bn_save" value="Save">Save</button>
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

function router() {
    const handlers = {
        init: () => respond({ state: 'init', html: LOCKED_TOOLBAR_HTML, encounter_key: 'enc1' }),
        check: () => respond({ state: 'checked', blocks: false, needs_confirm: false, html: PANEL_HTML }),
        print: () => respond({ html: '<!DOCTYPE html><html><body>Printout</body></html>', items_listed: true, note: '' })
    };
    return jest.fn((url, opts) => handlers[opts.body.get('action')](url, opts));
}

function posts() {
    return global.fetch.mock.calls.map(([url, opts]) => ({
        url,
        data: Object.fromEntries(opts.body.entries())
    }));
}

function postsOf(action) {
    return posts().filter((p) => p.data.action === action);
}

function click(element) {
    const event = new MouseEvent('click', { bubbles: true, cancelable: true });
    element.dispatchEvent(event);
    return event;
}

async function load() {
    global.fetch = router();
    const realAdd = document.addEventListener.bind(document);
    jest.spyOn(document, 'addEventListener').mockImplementation((type, fn, opts) => {
        registered.push([type, fn, opts]);
        realAdd(type, fn, opts);
    });
    new Function(SOURCE)();
    await flush();
}

const qs = (selector) => document.querySelector(selector);

beforeEach(() => {
    document.body.innerHTML = FORM_HTML;
    form = document.getElementById('fee_sheet_form');
    form.addEventListener('submit', (e) => e.preventDefault());
    form.requestSubmit = jest.fn();
    form.submit = jest.fn();
    window.sessionStorage.clear();
    window.name = '';
});

afterEach(() => {
    registered.splice(0).forEach(([type, fn, opts]) => document.removeEventListener(type, fn, opts));
    jest.restoreAllMocks();
    delete global.fetch;
    delete window.confirm;
    document.body.innerHTML = '';
    window.sessionStorage.clear();
    window.name = '';
});

describe('a locked toolbar still posts its values (criterion 18)', () => {
    test('the inserted toolbar is the locked one: disabled selects with their value, readonly gross, no demo select', async () => {
        await load();

        expect(qs('.omnisyn-claim-type').disabled).toBe(true);
        expect(qs('.omnisyn-claim-type').value).toBe('ONCOLOGY');
        expect(qs('.omnisyn-care-setting').disabled).toBe(true);
        expect(qs('.omnisyn-care-setting').value).toBe('OUTPATIENT');
        expect(qs('.omnisyn-gross').readOnly).toBe(true);
        expect(qs('.omnisyn-gross').value).toBe('300.30');
        expect(qs('#omnisyn-demo-scenario')).toBeNull();
    });

    test('the Save click posts a check with the locked claim type, care setting and gross', async () => {
        await load();

        const event = click(qs('button[name="bn_save"]'));
        expect(event.defaultPrevented).toBe(true);
        await flush();

        const checks = postsOf('check');
        expect(checks).toHaveLength(1);
        expect(checks[0].data.omnisyn_claim_type).toBe('ONCOLOGY');
        expect(checks[0].data.omnisyn_care_setting).toBe('OUTPATIENT');
        expect(checks[0].data.omnisyn_gross_sgd).toBe('300.30');
        expect(form.requestSubmit).toHaveBeenCalledTimes(1);
    });

    test('the toolbar Check button posts the same locked values', async () => {
        await load();

        click(qs('.omnisyn-check-button'));
        await flush();

        const checks = postsOf('check');
        expect(checks).toHaveLength(1);
        expect(checks[0].data.omnisyn_claim_type).toBe('ONCOLOGY');
        expect(checks[0].data.omnisyn_care_setting).toBe('OUTPATIENT');
        expect(checks[0].data.omnisyn_gross_sgd).toBe('300.30');
        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('the print request posts claim_type equal to the locked select value', async () => {
        await load();
        click(qs('.omnisyn-check-button'));
        await flush();
        window.confirm = jest.fn(() => true);
        const realAppend = document.body.appendChild.bind(document.body);
        jest.spyOn(document.body, 'appendChild').mockImplementation((node) => {
            const added = realAppend(node);
            if (node instanceof HTMLIFrameElement && node.contentWindow) {
                node.contentWindow.print = jest.fn();
                node.contentWindow.focus = jest.fn();
            }
            return added;
        });

        click(qs('.omnisyn-print-estimate'));
        await flush();
        await flush();

        const prints = postsOf('print');
        expect(prints).toHaveLength(1);
        expect(prints[0].data.claim_type).toBe('ONCOLOGY');
        expect(prints[0].data.claim_ref).toBe('CLM-DEMO-0001');
    });
});

describe('a pending demo flag on a saved sheet (criterion 19)', () => {
    test('is consumed, fills nothing, leaves the locked values and does not break the script', async () => {
        window.sessionStorage.setItem(DEMO_KEY, JSON.stringify({ id: 'S01', ts: Date.now() }));

        await load();

        expect(window.sessionStorage.getItem(DEMO_KEY)).toBeNull();
        expect(qs('.omnisyn-claim-type').value).toBe('ONCOLOGY');
        expect(qs('.omnisyn-care-setting').value).toBe('OUTPATIENT');
        expect(qs('.omnisyn-gross').value).toBe('300.30');
        expect(form.querySelectorAll('input[name^="bill["]')).toHaveLength(2);
        expect(form.querySelector('input[name="newcodes"]')).toBeNull();
        expect(qs('.omnisyn-line-row')).toBeNull();

        // The script is still alive afterwards: a Check works and posts the unchanged values.
        click(qs('.omnisyn-check-button'));
        await flush();
        const checks = postsOf('check');
        expect(checks).toHaveLength(1);
        expect(checks[0].data.omnisyn_claim_type).toBe('ONCOLOGY');
        expect(checks[0].data.omnisyn_gross_sgd).toBe('300.30');
    });

    test('a pending flag carried in window.name is consumed too', async () => {
        window.name = 'omnisyn.demoscenario:enc1|' + JSON.stringify({ p: { id: 'S01', ts: Date.now() }, prev: 'orig' });

        await load();

        expect(window.name.indexOf('omnisyn.demoscenario:')).toBe(-1);
        expect(qs('.omnisyn-claim-type').value).toBe('ONCOLOGY');
        expect(qs('.omnisyn-gross').value).toBe('300.30');
    });
});
