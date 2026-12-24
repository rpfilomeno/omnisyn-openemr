/**
 * @jest-environment jsdom
 */

/**
 * Plan omnisyn-print-unsaved-confirm, criteria 10 to 16: the print button asks the print endpoint to withhold the
 * document when the saved fee sheet lines would not be listed, asks the clerk with window.confirm, and prints only
 * after OK, with a second request that does not carry require_items.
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
const NOTE = 'Items not listed: the saved fee sheet total differs from the OmniSyn bill. Save the fee sheet and check again.';
const CONFIRM_TEXT = 'The fee sheet is not saved, or its total differs from the OmniSyn bill, so the printout will show the total only and not the fee sheet items. Print anyway?';
const ERROR_TEXT = 'The estimate could not be printed.';
const DOC = '<!DOCTYPE html><html><body>Printout</body></html>';

const TOOLBAR_HTML = `
<div id="omnisyn-toolbar" class="omnisyn-toolbar" data-msg-not-checked="OmniSyn: not checked" data-msg-checking="OmniSyn: checking">
    <button type="button" class="btn btn-secondary omnisyn-check-button">Check with OmniSyn</button>
    <select class="omnisyn-claim-type"><option value="">Claim type</option><option value="ONCOLOGY" selected>ONCOLOGY</option></select>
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

// The print area of templates/omnisyn/result_panel.html.twig; confirmAttribute is the data-omnisyn-print-confirm
// markup (empty string: no attribute at all).
function panelHtml(confirmAttribute) {
    return `
<div class="omnisyn-panel omnisyn-result" data-omnisyn-state="checked" data-omnisyn-status="CLEARED">
    <div class="omnisyn-print-actions">
        <button type="button" class="omnisyn-print-estimate" data-claim-ref="CLM-DEMO-0001" data-omnisyn-print-error="${ERROR_TEXT}"${confirmAttribute}>Print patient cost estimate</button>
        <div class="omnisyn-print-status" role="status"></div>
    </div>
</div>`;
}

const WITH_CONFIRM = ` data-omnisyn-print-confirm="${CONFIRM_TEXT}"`;
const registered = [];

function respond(body, ok = true) {
    return Promise.resolve({ ok, json: () => Promise.resolve(body) });
}

function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

// printAnswers is the list of print.php answers, one per print request in order.
function router(confirmAttribute, printAnswers) {
    let printCount = 0;
    const handlers = {
        init: () => respond({ state: 'init', html: TOOLBAR_HTML }),
        check: () => respond({ state: 'checked', blocks: false, needs_confirm: false, html: panelHtml(confirmAttribute) }),
        print: () => {
            const answer = printAnswers[Math.min(printCount, printAnswers.length - 1)];
            printCount += 1;
            return answer();
        }
    };
    return jest.fn((url, opts) => handlers[opts.body.get('action')](url, opts));
}

function printPosts() {
    return global.fetch.mock.calls
        .map(([url, opts]) => ({ url, method: opts.method, fields: Array.from(opts.body.keys()), data: Object.fromEntries(opts.body.entries()) }))
        .filter((p) => p.data.action === 'print');
}

function click(element) {
    element.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
}

const status = () => document.getElementById('omnisyn-status');
const qs = (selector) => status().querySelector(selector);
const frames = () => document.querySelectorAll('iframe');

const withheld = () => respond({ withheld: true, items_listed: false, note: NOTE });
const document200 = (itemsListed, note) => () => respond({ html: DOC, items_listed: itemsListed, note });

let prints;
let confirmMock;

// Loads the hook, runs a check, then clicks the print button and settles.
async function clickPrint(confirmAttribute, printAnswers, confirmAnswers) {
    global.fetch = router(confirmAttribute, printAnswers);
    const realAdd = document.addEventListener.bind(document);
    jest.spyOn(document, 'addEventListener').mockImplementation((type, fn, opts) => {
        registered.push([type, fn, opts]);
        realAdd(type, fn, opts);
    });
    new Function(SOURCE)();
    await flush();
    click(document.querySelector('.omnisyn-check-button'));
    await flush();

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
    confirmMock = jest.fn();
    confirmAnswers.forEach((answer) => confirmMock.mockImplementationOnce(typeof answer === 'function' ? answer : () => answer));
    window.confirm = confirmMock;

    const button = qs('.omnisyn-print-estimate');
    click(button);
    await flush();
    await flush();
    return button;
}

async function printFrames() {
    frames().forEach((frame) => frame.dispatchEvent(new Event('load')));
    await flush();
}

beforeEach(() => {
    document.body.innerHTML = FORM_HTML;
    const form = document.getElementById('fee_sheet_form');
    form.addEventListener('submit', (e) => e.preventDefault());
    form.requestSubmit = jest.fn();
    form.submit = jest.fn();
    window.sessionStorage.clear();
});

afterEach(() => {
    registered.splice(0).forEach(([type, fn, opts]) => document.removeEventListener(type, fn, opts));
    jest.restoreAllMocks();
    delete global.fetch;
    delete window.confirm;
    document.body.innerHTML = '';
    window.sessionStorage.clear();
});

describe('the first print request (criterion 10)', () => {
    test('carries require_items=1, action, the CSRF token, the claim ref and the claim type', async () => {
        await clickPrint(WITH_CONFIRM, [document200(true, '')], []);

        const posted = printPosts();
        expect(posted).toHaveLength(1);
        expect(posted[0].url).toMatch(/print\.php$/);
        expect(posted[0].method).toBe('POST');
        expect(posted[0].data).toEqual({
            csrf_token_form: CSRF,
            action: 'print',
            claim_ref: 'CLM-DEMO-0001',
            claim_type: 'ONCOLOGY',
            require_items: '1'
        });
    });
});

describe('a withheld answer (criteria 11 and 12)', () => {
    test('asks once with the attribute text, shows the note and creates no frame before the answer', async () => {
        let frameCountAtConfirm = -1;
        let noteAtConfirm = null;
        await clickPrint(WITH_CONFIRM, [withheld], [() => {
            frameCountAtConfirm = frames().length;
            noteAtConfirm = qs('.omnisyn-print-status').textContent;
            return false;
        }]);

        expect(confirmMock).toHaveBeenCalledTimes(1);
        expect(confirmMock).toHaveBeenCalledWith(CONFIRM_TEXT);
        expect(frameCountAtConfirm).toBe(0);
        expect(noteAtConfirm).toBe(NOTE);
    });

    test('Cancel makes exactly one POST, creates no frame, never prints, keeps the note and re-enables the button', async () => {
        const button = await clickPrint(WITH_CONFIRM, [withheld], [false]);
        await printFrames();

        expect(confirmMock).toHaveBeenCalledTimes(1);
        expect(confirmMock).toHaveBeenCalledWith(CONFIRM_TEXT);
        expect(printPosts()).toHaveLength(1);
        expect(frames()).toHaveLength(0);
        expect(prints).toHaveLength(0);
        expect(qs('.omnisyn-print-status').textContent).toBe(NOTE);
        expect(button.disabled).toBe(false);
    });
});

describe('OK after a withheld answer (criterion 13)', () => {
    test('re-posts without require_items and prints the total-only document with the note', async () => {
        await clickPrint(WITH_CONFIRM, [withheld, document200(false, NOTE)], [true]);
        await printFrames();

        const posted = printPosts();
        expect(posted).toHaveLength(2);
        expect(posted[1].url).toMatch(/print\.php$/);
        expect(posted[1].fields).not.toContain('require_items');
        expect(posted[1].data).toEqual({
            csrf_token_form: CSRF,
            action: 'print',
            claim_ref: 'CLM-DEMO-0001',
            claim_type: 'ONCOLOGY'
        });
        expect(confirmMock).toHaveBeenCalledTimes(1);
        expect(frames()).toHaveLength(1);
        expect(frames()[0].srcdoc).toBe(DOC);
        expect(prints).toHaveLength(1);
        expect(prints[0]).toHaveBeenCalledTimes(1);
        expect(qs('.omnisyn-print-status').textContent).toBe(NOTE);
        expect(qs('.omnisyn-print-estimate').disabled).toBe(false);
    });

    test('prints with the items and clears the note when the sheet was saved in between', async () => {
        await clickPrint(WITH_CONFIRM, [withheld, document200(true, '')], [true]);
        await printFrames();

        expect(printPosts()).toHaveLength(2);
        expect(printPosts()[1].fields).not.toContain('require_items');
        expect(frames()).toHaveLength(1);
        expect(prints).toHaveLength(1);
        expect(prints[0]).toHaveBeenCalledTimes(1);
        expect(qs('.omnisyn-print-status').textContent).toBe('');
    });
});

describe('items listed on the first answer (criterion 14)', () => {
    test('never confirms, posts once and prints once', async () => {
        await clickPrint(WITH_CONFIRM, [document200(true, '')], [false]);
        await printFrames();

        expect(confirmMock).not.toHaveBeenCalled();
        expect(printPosts()).toHaveLength(1);
        expect(frames()).toHaveLength(1);
        expect(prints).toHaveLength(1);
        expect(prints[0]).toHaveBeenCalledTimes(1);
        expect(qs('.omnisyn-print-status').textContent).toBe('');
    });
});

describe.each([
    ['no confirm attribute', ''],
    ['an empty confirm attribute', ' data-omnisyn-print-confirm=""']
])('a button with %s (criterion 15)', (name, attribute) => {
    test('sends no require_items, never confirms and prints as before', async () => {
        await clickPrint(attribute, [document200(false, NOTE)], [false]);
        await printFrames();

        const posted = printPosts();
        expect(posted).toHaveLength(1);
        expect(posted[0].fields).not.toContain('require_items');
        expect(posted[0].data).toEqual({
            csrf_token_form: CSRF,
            action: 'print',
            claim_ref: 'CLM-DEMO-0001',
            claim_type: 'ONCOLOGY'
        });
        expect(confirmMock).not.toHaveBeenCalled();
        expect(frames()).toHaveLength(1);
        expect(prints).toHaveLength(1);
        expect(prints[0]).toHaveBeenCalledTimes(1);
        expect(qs('.omnisyn-print-status').textContent).toBe(NOTE);
    });
});

describe('failures (criterion 16)', () => {
    test.each([
        ['an HTTP error', () => respond({ state: 'invalid' }, false)],
        ['a network failure', () => Promise.reject(new Error('offline'))],
        ['a 200 with neither html nor withheld', () => respond({ items_listed: false, note: NOTE })]
    ])('%s on the first request prints nothing, shows the error text and re-enables the button', async (name, failing) => {
        const button = await clickPrint(WITH_CONFIRM, [failing], [true]);
        await printFrames();

        expect(printPosts()).toHaveLength(1);
        expect(confirmMock).not.toHaveBeenCalled();
        expect(frames()).toHaveLength(0);
        expect(prints).toHaveLength(0);
        expect(qs('.omnisyn-print-status').textContent).toBe(ERROR_TEXT);
        expect(button.disabled).toBe(false);
    });

    test.each([
        ['an HTTP error', () => respond({ state: 'invalid' }, false)],
        ['a network failure', () => Promise.reject(new Error('offline'))],
        ['a 200 with neither html nor withheld', () => respond({ items_listed: false, note: NOTE })]
    ])('%s on the second request prints nothing, shows the error text and re-enables the button', async (name, failing) => {
        const button = await clickPrint(WITH_CONFIRM, [withheld, failing], [true]);
        await printFrames();

        expect(printPosts()).toHaveLength(2);
        expect(confirmMock).toHaveBeenCalledTimes(1);
        expect(frames()).toHaveLength(0);
        expect(prints).toHaveLength(0);
        expect(qs('.omnisyn-print-status').textContent).toBe(ERROR_TEXT);
        expect(button.disabled).toBe(false);
    });

    test('a withheld note is inserted as text, never as markup', async () => {
        const hostile = '<img src=x onerror="window.__omnisynConfirmNote=1">';
        await clickPrint(WITH_CONFIRM, [() => respond({ withheld: true, items_listed: false, note: hostile })], [false]);

        expect(qs('.omnisyn-print-status img')).toBeNull();
        expect(qs('.omnisyn-print-status').textContent).toBe(hostile);
        expect(window.__omnisynConfirmNote).toBeUndefined();
    });
});
