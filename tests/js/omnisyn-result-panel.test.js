/**
 * @jest-environment jsdom
 */

/**
 * Plan omnisyn-result-panel-design, criteria 10 and 15: the counter checklist of the result panel and the patient
 * printout button of the OmniSyn fee sheet hook (omnisyn-fee-sheet.js).
 *
 * The checklist only helps the clerk at the counter: it never touches the confirm box, Continue or what is sent.
 * The printout is a standalone document fetched from the print endpoint and printed through a hidden frame, so the
 * patient name is never part of the page itself.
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
const PATIENT_NAME = 'Zxqvbn Wrtlpk';

const TOOLBAR_HTML = `
<div id="omnisyn-toolbar" class="omnisyn-toolbar" data-msg-not-checked="OmniSyn: not checked" data-msg-checking="OmniSyn: checking">
    <button type="button" class="btn btn-secondary omnisyn-check-button">Check with OmniSyn</button>
    <select class="omnisyn-claim-type"><option value="">Claim type</option><option value="ONCOLOGY">ONCOLOGY</option></select>
    <select class="omnisyn-care-setting"><option value="">Care setting</option></select>
    <input type="text" class="omnisyn-gross" value="100">
</div>
<div id="omnisyn-status" class="omnisyn-status" aria-live="polite"></div>`;

const FORM_HTML = `
<form id="fee_sheet_form" method="post" action="/fee_sheet.php">
    <input type="hidden" name="csrf_token_form" value="${CSRF}">
    <input type="hidden" name="bill[0][code]" value="1B">
    <div class="form-group">
        <button type="submit" name="bn_save" value="Save">Save</button>
    </div>
</form>`;

// The structure of templates/omnisyn/result_panel.html.twig for an ADVISORY result. The print area is its own block,
// outside the checklist card, so it exists with or without checklist entries.
function panelHtml(entries = ['Check passport', 'Collect deposit']) {
    const boxes = entries
        .map((entry) => `<li class="omnisyn-checklist-item"><label><input type="checkbox" class="omnisyn-checklist-box"> <span>${entry}</span></label></li>`)
        .join('');
    const card = entries.length === 0 ? '' : `
    <aside class="omnisyn-checklist-card">
        <ul class="omnisyn-checklist">${boxes}</ul>
        <button type="button" class="omnisyn-checklist-complete" disabled>Mark checklist complete</button>
    </aside>`;
    return `
<div class="omnisyn-panel omnisyn-result" data-omnisyn-state="checked" data-omnisyn-status="ADVISORY">
    <div class="omnisyn-confirm-block">
        <input type="checkbox" class="form-check-input omnisyn-confirm" id="omnisyn-confirm-box">
        <button type="button" class="omnisyn-continue" disabled>Continue</button>
    </div>${card}
    <div class="omnisyn-print-actions">
        <button type="button" class="omnisyn-print-estimate" data-claim-ref="CLM-DEMO-0001" data-omnisyn-print-error="The estimate could not be printed.">Print patient cost estimate</button>
        <div class="omnisyn-print-status" role="status"></div>
    </div>
</div>`;
}

const registered = [];
let form;

function respond(body, ok = true) {
    return Promise.resolve({ ok, json: () => Promise.resolve(body) });
}

function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

function router(overrides = {}) {
    const handlers = Object.assign({
        init: () => respond({ state: 'init', html: TOOLBAR_HTML }),
        check: () => respond({ state: 'checked', blocks: false, needs_confirm: true, html: panelHtml() }),
        print: () => respond({ html: `<!DOCTYPE html><html><body>For ${PATIENT_NAME}</body></html>`, items_listed: true, note: '' })
    }, overrides);
    return jest.fn((url, opts) => handlers[opts.body.get('action')](url, opts));
}

function posts() {
    return global.fetch.mock.calls.map(([url, opts]) => ({
        url,
        method: opts.method,
        data: Object.fromEntries(opts.body.entries())
    }));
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
    element.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
}

function tick(box, checked) {
    box.checked = checked;
    box.dispatchEvent(new Event('change', { bubbles: true }));
}

const status = () => document.getElementById('omnisyn-status');
const qs = (selector) => status().querySelector(selector);

// Loads the hook, runs a check from the toolbar and returns once the panel is in the status area.
async function checkedPanel(handlers = {}) {
    global.fetch = router(handlers);
    loadScript();
    await flush();
    click(document.querySelector('.omnisyn-check-button'));
    await flush();
}

beforeEach(() => {
    document.body.innerHTML = FORM_HTML;
    form = document.getElementById('fee_sheet_form');
    form.addEventListener('submit', (e) => e.preventDefault());
    form.requestSubmit = jest.fn();
    form.submit = jest.fn();
    window.sessionStorage.clear();
});

afterEach(() => {
    registered.splice(0).forEach(([type, fn, opts]) => document.removeEventListener(type, fn, opts));
    jest.useRealTimers();
    jest.restoreAllMocks();
    delete global.fetch;
    document.body.innerHTML = '';
    window.sessionStorage.clear();
});

describe('the counter checklist', () => {
    test('starts with every box unticked and Mark checklist complete disabled', async () => {
        await checkedPanel();

        const boxes = status().querySelectorAll('.omnisyn-checklist-box');
        expect(boxes).toHaveLength(2);
        boxes.forEach((box) => expect(box.checked).toBe(false));
        expect(qs('.omnisyn-checklist-complete').disabled).toBe(true);
        expect(qs('.omnisyn-panel').hasAttribute('data-omnisyn-checklist-complete')).toBe(false);
    });

    test('stays disabled until every box is ticked, then enables, and clicking it sets data-omnisyn-checklist-complete="1"', async () => {
        await checkedPanel();
        const [first, second] = status().querySelectorAll('.omnisyn-checklist-box');
        const complete = qs('.omnisyn-checklist-complete');

        tick(first, true);
        expect(complete.disabled).toBe(true);
        click(complete);
        expect(document.querySelector('[data-omnisyn-checklist-complete]')).toBeNull();

        tick(second, true);
        expect(complete.disabled).toBe(false);
        click(complete);
        expect(qs('.omnisyn-panel').getAttribute('data-omnisyn-checklist-complete')).toBe('1');
    });

    test('unticking a box disables the button again and withdraws the completed mark', async () => {
        await checkedPanel();
        const boxes = status().querySelectorAll('.omnisyn-checklist-box');
        boxes.forEach((box) => tick(box, true));
        click(qs('.omnisyn-checklist-complete'));
        expect(qs('.omnisyn-panel').getAttribute('data-omnisyn-checklist-complete')).toBe('1');

        tick(boxes[0], false);

        expect(qs('.omnisyn-checklist-complete').disabled).toBe(true);
        expect(qs('.omnisyn-panel').getAttribute('data-omnisyn-checklist-complete')).not.toBe('1');
    });

    test('completing the checklist leaves the confirm box and Continue untouched and sends nothing', async () => {
        await checkedPanel();
        const postsBefore = posts().length;
        status().querySelectorAll('.omnisyn-checklist-box').forEach((box) => tick(box, true));
        click(qs('.omnisyn-checklist-complete'));

        expect(qs('.omnisyn-confirm').checked).toBe(false);
        expect(qs('.omnisyn-continue').disabled).toBe(true);
        expect(posts()).toHaveLength(postsBefore);
        expect(posts().map((p) => p.data.action)).toEqual(['init', 'check']);
        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('ticking the confirm box still enables Continue, whatever the checklist says', async () => {
        await checkedPanel();

        tick(qs('.omnisyn-confirm'), true);

        expect(qs('.omnisyn-continue').disabled).toBe(false);
        expect(qs('.omnisyn-checklist-complete').disabled).toBe(true);
    });
});

describe('the print estimate button', () => {
    function frames() {
        return document.querySelectorAll('iframe');
    }

    // jsdom loads a frame by itself and would call its own (not implemented) print, so every frame is given a
    // print mock the moment it is attached to the page.
    let prints;

    function armOnAppend() {
        prints = [];
        const realAppend = document.body.appendChild.bind(document.body);
        jest.spyOn(document.body, 'appendChild').mockImplementation((node) => {
            const added = realAppend(node);
            if (node instanceof HTMLIFrameElement && node.contentWindow) {
                const print = jest.fn();
                node.contentWindow.print = print;
                node.contentWindow.focus = jest.fn();
                prints.push(print);
            }
            return added;
        });
    }

    async function clickPrint(handlers = {}) {
        await checkedPanel(handlers);
        armOnAppend();
        const button = qs('.omnisyn-print-estimate');
        click(button);
        for (let i = 0; i < 10; i += 1) {
            await Promise.resolve();
        }
        return button;
    }

    test('posts action=print, the CSRF token and the claim ref to print.php', async () => {
        await clickPrint();

        const printPosts = posts().filter((p) => p.data.action === 'print');
        expect(printPosts).toHaveLength(1);
        expect(printPosts[0].url).toMatch(/print\.php$/);
        expect(printPosts[0].method).toBe('POST');
        expect(printPosts[0].data.csrf_token_form).toBe(CSRF);
        expect(printPosts[0].data.claim_ref).toBe('CLM-DEMO-0001');
    });

    test('loads the returned document into a hidden frame and prints it once it has loaded', async () => {
        await clickPrint();

        expect(frames()).toHaveLength(1);
        const frame = frames()[0];
        expect(frame.srcdoc).toContain(`For ${PATIENT_NAME}`);
        expect(frame.getAttribute('aria-hidden')).toBe('true');
        expect(prints).toHaveLength(1);

        frame.dispatchEvent(new Event('load'));
        await flush();
        expect(prints[0]).toHaveBeenCalledTimes(1);

        // Another load event of the same frame must not print again.
        frame.dispatchEvent(new Event('load'));
        await flush();
        expect(prints[0]).toHaveBeenCalledTimes(1);
    });

    test('removes the frame after printing, and the patient name is in the page only while the frame exists', async () => {
        await clickPrint();
        const frame = frames()[0];
        expect(status().innerHTML).not.toContain(PATIENT_NAME);

        frame.dispatchEvent(new Event('load'));
        await flush();
        expect(prints[0]).toHaveBeenCalledTimes(1);
        frame.contentWindow.dispatchEvent(new Event('afterprint'));

        expect(frames()).toHaveLength(0);
        expect(document.documentElement.innerHTML).not.toContain(PATIENT_NAME);
        expect(status().innerHTML).not.toContain(PATIENT_NAME);
    });

    test('removes the frame by timer when no afterprint event ever comes', async () => {
        jest.useFakeTimers();
        global.fetch = router();
        loadScript();
        await Promise.resolve();
        await jest.advanceTimersByTimeAsync(0);
        click(document.querySelector('.omnisyn-check-button'));
        await jest.advanceTimersByTimeAsync(0);
        armOnAppend();
        click(qs('.omnisyn-print-estimate'));
        await jest.advanceTimersByTimeAsync(0);

        expect(frames()).toHaveLength(1);
        const frame = frames()[0];
        frame.dispatchEvent(new Event('load'));
        await jest.advanceTimersByTimeAsync(1000);
        expect(prints[0]).toHaveBeenCalledTimes(1);
        expect(frames()).toHaveLength(1);

        await jest.advanceTimersByTimeAsync(10 * 60 * 1000);

        expect(frames()).toHaveLength(0);
    });

    test('shows a non-empty note in the status area and prints anyway', async () => {
        const note = 'Items not listed: the saved fee sheet total differs from the OmniSyn bill.';
        await clickPrint({ print: () => respond({ html: '<html><body>x</body></html>', items_listed: false, note }) });

        expect(qs('.omnisyn-print-status').textContent).toBe(note);
        frames()[0].dispatchEvent(new Event('load'));
        await flush();
        expect(prints[0]).toHaveBeenCalledTimes(1);
    });

    test('shows no note when the note is empty', async () => {
        await clickPrint();

        expect(qs('.omnisyn-print-status').textContent).toBe('');
    });

    test('a note with markup is inserted as text only', async () => {
        await clickPrint({ print: () => respond({ html: '<html><body>x</body></html>', items_listed: false, note: '<img src=x onerror="window.__omnisynNote=1">' }) });

        expect(qs('.omnisyn-print-status img')).toBeNull();
        expect(qs('.omnisyn-print-status').textContent).toContain('<img');
        expect(window.__omnisynNote).toBeUndefined();
    });

    test.each([
        ['an HTTP error', () => respond({ state: 'invalid' }, false)],
        ['a network failure', () => Promise.reject(new Error('offline'))],
        ['a body without html', () => respond({ note: 'x' })]
    ])('%s prints nothing, creates no frame and says the estimate could not be printed', async (name, print) => {
        await clickPrint({ print });

        expect(frames()).toHaveLength(0);
        expect(qs('.omnisyn-print-status').textContent).toBe('The estimate could not be printed.');
        expect(qs('.omnisyn-print-estimate').disabled).toBe(false);
    });

    test('the on-screen panel never contains the patient name, before or after the click', async () => {
        await checkedPanel();
        expect(status().innerHTML).not.toContain(PATIENT_NAME);
        expect(posts().map((p) => p.data.action)).toEqual(['init', 'check']);

        click(qs('.omnisyn-print-estimate'));
        await flush();

        expect(status().innerHTML).not.toContain(PATIENT_NAME);
        expect(document.getElementById('omnisyn-toolbar').innerHTML).not.toContain(PATIENT_NAME);
    });

    test('printing does not submit or block the fee sheet form', async () => {
        await clickPrint();

        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(form.submit).not.toHaveBeenCalled();
        expect(posts().map((p) => p.data.action)).toEqual(['init', 'check', 'print']);
    });

    test('a result without checklist entries has no checklist card but still prints', async () => {
        await clickPrint({ check: () => respond({ state: 'checked', blocks: false, needs_confirm: false, html: panelHtml([]) }) });

        expect(qs('.omnisyn-checklist-card')).toBeNull();
        expect(qs('.omnisyn-checklist-complete')).toBeNull();
        const printPosts = posts().filter((p) => p.data.action === 'print');
        expect(printPosts).toHaveLength(1);
        expect(printPosts[0].data.claim_ref).toBe('CLM-DEMO-0001');
        expect(frames()).toHaveLength(1);
        frames()[0].dispatchEvent(new Event('load'));
        await flush();
        expect(prints[0]).toHaveBeenCalledTimes(1);
    });

    test('the note and the error text show in the print area when there is no checklist card', async () => {
        await clickPrint({
            check: () => respond({ state: 'checked', blocks: false, needs_confirm: false, html: panelHtml([]) }),
            print: () => respond({ state: 'invalid' }, false)
        });

        expect(qs('.omnisyn-print-status').textContent).toBe('The estimate could not be printed.');
        expect(frames()).toHaveLength(0);
    });
});
