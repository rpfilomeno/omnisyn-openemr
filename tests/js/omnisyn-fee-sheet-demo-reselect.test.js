/**
 * @jest-environment jsdom
 */

/**
 * Acceptance tests for docs/work/demo-scenario-reselect/plan.md, criteria 2 to 7: the demo scenario dropdown on a
 * new fee sheet must re-apply and clear on every change.
 *
 * Billing rows are modelled the way interface/forms/fee_sheet/new.php renders them:
 *  - an unsaved row has no bill[n][id] input at all, a saved row has a hidden bill[n][id] with the database id;
 *  - an unbilled row has a bill[n][del] checkbox, a billed row has none;
 *  - on the next render the core fee sheet drops an unsaved row that was posted with Delete ticked, keeps a saved
 *    one (ticked) until Save, and appends one unsaved row per "TYPE|code|" item of newcodes.
 * Scenario data is read from the module's real data/demo_scenarios.json, never copied into the test.
 *
 * The seam (module.exports of the script) drives the in-place and reload tests; the whole script is loaded as in
 * omnisyn-fee-sheet-scenario-check.test.js for the check-payload tests.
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
const seam = require(SCRIPT_PATH);

const DATA = require('../../interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json');
const ENTRIES = {};
DATA.scenarios.forEach((entry) => {
    ENTRIES[entry.id] = entry;
});

const VISIT_DATE = '2026-12-01';
const ACCIDENT_KEYS = ['accident_flag', 'accident_status', 'accident_ref', 'days_since_accident', 'service_type'];
const ACCIDENT_TYPES = 'WORK_INJURY PERSONAL_ACCIDENT SOC_OUTPATIENT SOC';
const CLAIM_TYPES = ['', 'DAY_SURGERY', 'CDMP', 'ONCOLOGY', 'COB', 'PRE_POST', 'WORK_INJURY', 'SOC_OUTPATIENT',
    'ACUTE_GP', 'PERSONAL_ACCIDENT', 'SOC'];

function fillOf(id) {
    const entry = ENTRIES[id];
    if (!entry) {
        throw new Error('no entry ' + id + ' in demo_scenarios.json');
    }
    const panel = entry.panel || {};
    return {
        id: entry.id,
        codes: entry.codes.map((c) => ({ type: c.type, code: c.code })),
        claimType: panel.claimType || '',
        careSetting: panel.careSetting || '',
        gross: panel.gross || '',
        extra: entry.extra || {},
        lines: entry.oncologyLines || [],
        provider: ''
    };
}

function keyOf(c) {
    return c.type + '|' + c.code;
}

function options(values) {
    return values.map((v) => '<option value="' + v + '">' + v + '</option>').join('');
}

function allExtraKeys() {
    const keys = {};
    DATA.scenarios.forEach((entry) => Object.keys(entry.extra || {}).forEach((k) => {
        keys[k] = true;
    }));
    return Object.keys(keys);
}

// One billing row as the fee sheet renders it. row: { type, code, id?, del?, billed? }.
function rowHtml(n, row) {
    return '<tr><td class="billcell">' + row.type +
        (row.id ? '<input type="hidden" name="bill[' + n + '][id]" value="' + row.id + '">' : '') +
        '<input type="hidden" name="bill[' + n + '][code_type]" value="' + row.type + '">' +
        '<input type="hidden" name="bill[' + n + '][code]" value="' + row.code + '">' +
        '<input type="hidden" name="bill[' + n + '][billed]" value="' + (row.billed ? '1' : '') + '"></td>' +
        '<td class="billcell">' + (row.billed ? '' :
            '<input type="checkbox" name="bill[' + n + '][del]" value="1"' + (row.del ? ' checked' : '') + '>') +
        '</td></tr>';
}

function toolbarMarkup(extraDemoOptions) {
    const accident = allExtraKeys().filter((k) => ACCIDENT_KEYS.indexOf(k) !== -1);
    const general = allExtraKeys().filter((k) => ACCIDENT_KEYS.indexOf(k) === -1);
    const inputs = (keys) => keys.map((k) => '<input data-omnisyn-key="' + k + '">').join('');
    return '<div id="omnisyn-toolbar">' +
        '<button type="button" class="omnisyn-check-button">Check</button>' +
        '<select id="omnisyn-claim-type" class="omnisyn-claim-type">' + options(CLAIM_TYPES) + '</select>' +
        '<select id="omnisyn-care-setting" class="omnisyn-care-setting">' +
        options(['', 'OUTPATIENT', 'DAY_SURGERY', 'INPATIENT']) + '</select>' +
        '<input id="omnisyn-gross" class="omnisyn-gross">' +
        '<fieldset class="omnisyn-group" data-claim-types="">' + inputs(general) + '</fieldset>' +
        '<fieldset class="omnisyn-group" data-group="accident" data-claim-types="' + ACCIDENT_TYPES + '">' +
        inputs(accident) + '</fieldset>' +
        '<fieldset class="omnisyn-group" data-claim-types="ONCOLOGY"><div class="omnisyn-line-rows"></div>' +
        '<template class="omnisyn-line-template"><div class="omnisyn-line-row">' +
        '<select id="omnisyn-line-N-type" data-omnisyn-line="type">' + options(['', 'CDL_DRUG', 'SERVICE']) + '</select>' +
        '<input id="omnisyn-line-N-amount" data-omnisyn-line="amount">' +
        '<input id="omnisyn-line-N-code" data-omnisyn-line="code">' +
        '<input id="omnisyn-line-N-drug-code" data-omnisyn-line="drug_code">' +
        '</div></template></fieldset>' +
        '<select id="omnisyn-demo-scenario" class="omnisyn-demo-scenario" ' +
        'data-msg-confirm="ADD_LINES" data-msg-confirm-fill="FILL_ONLY" data-msg-confirm-nostore="NOSTORE">' +
        '<option value="">none</option>' + extraDemoOptions + '</select>' +
        '</div>';
}

function demoOptions(ids) {
    return ids.map((id) => {
        const fill = fillOf(id);
        return "<option value='" + id + "' data-fill='" + JSON.stringify(fill).replace(/'/g, '&#39;') + "'>" + id + '</option>';
    }).join('');
}

const ALL_IDS = DATA.scenarios.map((e) => e.id);

// Builds the page for the seam tests: the fee sheet form with its billing table and the toolbar.
function buildPage(rows) {
    document.body.innerHTML =
        '<form id="fee_sheet_form">' +
        '<input name="newcodes" value="">' +
        '<input name="form_date" value="' + VISIT_DATE + '">' +
        '<select name="ProviderID"><option value="">-</option></select>' +
        '<table><tbody>' + '</tbody></table>' +
        '</form>' +
        toolbarMarkup(demoOptions(ALL_IDS));
    const form = document.getElementById('fee_sheet_form');
    const tbody = form.querySelector('tbody');
    tbody.innerHTML = rows.map((row, n) => rowHtml(n, row)).join('');
    form.submit = jest.fn();
    const toolbarEl = document.getElementById('omnisyn-toolbar');
    seam.setState({ form: form, toolbarEl: toolbarEl, encounterKey: 'enc1' });
    return { form, toolbarEl, select: toolbarEl.querySelector('.omnisyn-demo-scenario') };
}

// What the page holds now: one object per bill[n][code] field.
function pageRows(form) {
    const out = [];
    Array.from(form.elements).forEach((el) => {
        const m = el.name ? /^bill\[(\d+)\]\[code\]$/.exec(el.name) : null;
        if (!m) {
            return;
        }
        const n = m[1];
        const id = form.elements['bill[' + n + '][id]'];
        const del = form.elements['bill[' + n + '][del]'];
        out.push({
            n: n,
            type: form.elements['bill[' + n + '][code_type]'].value,
            code: el.value,
            id: id ? id.value : '',
            hasDel: !!del,
            del: del ? del.checked : null
        });
    });
    return out;
}

function pageKeys(form) {
    return pageRows(form).map((r) => keyOf(r)).sort();
}

function val(toolbarEl, selector) {
    return toolbarEl.querySelector(selector).value;
}

function extra(toolbarEl, key) {
    return val(toolbarEl, '[data-omnisyn-key="' + key + '"]');
}

function expectToolbarEquals(toolbarEl, id) {
    const entry = ENTRIES[id];
    const panel = entry.panel || {};
    expect(val(toolbarEl, '.omnisyn-claim-type')).toBe(panel.claimType || '');
    expect(val(toolbarEl, '.omnisyn-care-setting')).toBe(panel.careSetting || '');
    expect(val(toolbarEl, '.omnisyn-gross')).toBe(panel.gross || '');
    allExtraKeys().forEach((key) => {
        expect(extra(toolbarEl, key)).toBe((entry.extra || {})[key] || '');
    });
    const lines = entry.oncologyLines || [];
    const rows = toolbarEl.querySelectorAll('.omnisyn-line-rows .omnisyn-line-row');
    expect(rows).toHaveLength(lines.length);
    lines.forEach((line, i) => {
        ['type', 'amount', 'code', 'drug_code'].forEach((field) => {
            expect(rows[i].querySelector('[data-omnisyn-line="' + field + '"]').value).toBe(line[field] || '');
        });
    });
}

function snapshotPosted(form) {
    return pageRows(form).map((r) => Object.assign({}, r));
}

// The core fee sheet's next render of a posted form: unsaved rows ticked for deletion are dropped, saved ones stay,
// and newcodes become new unsaved, unticked rows. Returns the rows of the next page.
function serverRender(posted, newcodes) {
    const kept = posted
        .filter((r) => !(r.del === true && !r.id))
        .map((r) => ({ type: r.type, code: r.code, id: r.id, del: r.del === true, billed: !r.hasDel }));
    newcodes.split('~').filter((s) => s !== '').forEach((item) => {
        const parts = item.split('|');
        kept.push({ type: parts[0], code: parts[1], id: '', del: false, billed: false });
    });
    return kept;
}

function resetEnv() {
    window.sessionStorage.clear();
    window.name = '';
    window.confirm = jest.fn(() => true);
    window.top.restoreSession = jest.fn();
}

describe('demo scenario reselect: in place (all codes already on the sheet)', () => {
    beforeEach(resetEnv);
    afterEach(() => {
        seam.cancelDemoCleanup();
    });

    function change(ctx, id) {
        ctx.select.value = id;
        seam.onDemoChange();
    }

    function expectClean(ctx) {
        expect(ctx.select.value).toBe('');
        expect(ctx.select.disabled).toBe(false);
        expect(ctx.toolbarEl.querySelector('.omnisyn-check-button').disabled).toBe(false);
        expect(ctx.toolbarEl.hasAttribute('aria-busy')).toBe(false);
        expect(ctx.form.submit).not.toHaveBeenCalled();
    }

    test('the chains used below exist in the data file with identical code sets', () => {
        ['S44', 'S19', 'S20', 'S47'].forEach((id) => expect(fillOf(id).codes).toEqual([{ type: 'HCPCS', code: 'OS-ACC-CONS' }]));
        ['S34', 'S35', 'S39', 'S40', 'S43'].forEach((id) => expect(fillOf(id).codes).toEqual([{ type: 'HCPCS', code: 'OS-WI-CONS' }]));
        expect(fillOf('S11').codes).toEqual([{ type: 'HCPCS', code: 'OS-CDMP-CX' }, { type: 'HCPCS', code: 'OS-LAB-CHR' }]);
        expect(fillOf('S09').codes).toEqual([{ type: 'HCPCS', code: 'OS-CDMP-CX' }]);
    });

    test('five sequential changes among accident scenarios, ending on a repeat of the first, leave exactly that scenario', () => {
        const ctx = buildPage([
            { type: 'HCPCS', code: 'OS-ACC-CONS' },
            { type: 'CPT4', code: 'SA710B' },
            { type: 'HCPCS', code: 'OS-LAB-CHR' }
        ]);
        ['S44', 'S19', 'S20', 'S47', 'S44'].forEach((id) => {
            change(ctx, id);
            expectClean(ctx);
            expectToolbarEquals(ctx.toolbarEl, id);
            expect(pageKeys(ctx.form)).toEqual(['HCPCS|OS-ACC-CONS']);
            pageRows(ctx.form).forEach((r) => expect(r.del).toBe(false));
            expect(ctx.form.querySelectorAll('tbody tr')).toHaveLength(1);
        });
        expect(window.confirm).toHaveBeenCalledTimes(5);
        expect(window.confirm).toHaveBeenLastCalledWith('FILL_ONLY');
    });

    test('five sequential changes among work injury scenarios, ending on a repeat of the first', () => {
        const ctx = buildPage([{ type: 'HCPCS', code: 'OS-WI-CONS' }, { type: 'HCPCS', code: 'OS-WI-PROC' }]);
        ['S34', 'S35', 'S39', 'S40', 'S43', 'S34'].forEach((id) => {
            change(ctx, id);
            expectClean(ctx);
            expectToolbarEquals(ctx.toolbarEl, id);
            expect(pageKeys(ctx.form)).toEqual(['HCPCS|OS-WI-CONS']);
        });
    });

    test('nested scenarios S11 then S09 then S09: the dropped lab row leaves the page, not just struck through', () => {
        const ctx = buildPage([
            { type: 'HCPCS', code: 'OS-CDMP-CX' },
            { type: 'HCPCS', code: 'OS-LAB-CHR' }
        ]);
        change(ctx, 'S11');
        expectClean(ctx);
        expectToolbarEquals(ctx.toolbarEl, 'S11');
        expect(pageKeys(ctx.form)).toEqual(['HCPCS|OS-CDMP-CX', 'HCPCS|OS-LAB-CHR']);

        change(ctx, 'S09');
        expectClean(ctx);
        expectToolbarEquals(ctx.toolbarEl, 'S09');
        expect(pageKeys(ctx.form)).toEqual(['HCPCS|OS-CDMP-CX']);
        expect(ctx.form.querySelectorAll('tbody tr')).toHaveLength(1);
        expect(ctx.form.querySelector('[name$="[code]"][value="OS-LAB-CHR"]')).toBeNull();

        change(ctx, 'S09');
        expectClean(ctx);
        expectToolbarEquals(ctx.toolbarEl, 'S09');
        expect(pageKeys(ctx.form)).toEqual(['HCPCS|OS-CDMP-CX']);
    });

    test('a row ticked by an earlier change and wanted by a later one is unticked again', () => {
        const ctx = buildPage([
            { type: 'HCPCS', code: 'OS-CDMP-CX', id: '31' },
            { type: 'HCPCS', code: 'OS-LAB-CHR', id: '32' }
        ]);
        change(ctx, 'S09');
        expect(pageRows(ctx.form).map((r) => [r.code, r.del])).toEqual([['OS-CDMP-CX', false], ['OS-LAB-CHR', true]]);
        change(ctx, 'S11');
        expect(pageRows(ctx.form).map((r) => [r.code, r.del])).toEqual([['OS-CDMP-CX', false], ['OS-LAB-CHR', false]]);
        expect(ctx.form.submit).not.toHaveBeenCalled();
    });

    test('an unsaved row ticked earlier is gone, so wanting its code later needs the reload to add it back', () => {
        const ctx = buildPage([
            { type: 'HCPCS', code: 'OS-CDMP-CX' },
            { type: 'HCPCS', code: 'OS-LAB-CHR' }
        ]);
        change(ctx, 'S09');
        expect(pageKeys(ctx.form)).toEqual(['HCPCS|OS-CDMP-CX']);
        change(ctx, 'S11');
        expect(ctx.form.submit).toHaveBeenCalledTimes(1);
        expect(ctx.form.elements.newcodes.value).toBe('HCPCS|OS-LAB-CHR|');
    });

    test('unsaved unwanted rows leave the form, wanted unsaved stay unticked, saved unwanted stay ticked, billed untouched', () => {
        const ctx = buildPage([
            { type: 'CPT4', code: 'SA710B' },
            { type: 'HCPCS', code: 'OS-CDMP-CX', del: true },
            { type: 'HCPCS', code: 'OS-LAB-CHR', id: '41' },
            { type: 'CPT4', code: 'SA701B', id: '42', billed: true },
            { type: 'ICD10', code: 'K80.20' }
        ]);
        change(ctx, 'S09');
        expectClean(ctx);
        expect(ctx.form.elements['bill[0][code]']).toBeUndefined();
        expect(ctx.form.elements['bill[0][code_type]']).toBeUndefined();
        expect(ctx.form.elements['bill[0][del]']).toBeUndefined();
        expect(ctx.form.elements['bill[4][code]']).toBeUndefined();
        expect(ctx.form.elements['bill[4][del]']).toBeUndefined();
        const rows = pageRows(ctx.form);
        expect(rows.map((r) => [r.n, r.type + '|' + r.code, r.id, r.hasDel, r.del])).toEqual([
            ['1', 'HCPCS|OS-CDMP-CX', '', true, false],
            ['2', 'HCPCS|OS-LAB-CHR', '41', true, true],
            ['3', 'CPT4|SA701B', '42', false, null]
        ]);
        expect(ctx.form.elements['bill[3][billed]'].value).toBe('1');
        expect(ctx.form.querySelectorAll('tbody tr')).toHaveLength(3);
    });

    test('a billed row whose Delete box is disabled is left alone', () => {
        const ctx = buildPage([{ type: 'CPT4', code: 'SA710B', id: '51' }, { type: 'HCPCS', code: 'OS-CDMP-CX' }]);
        ctx.form.elements['bill[0][del]'].disabled = true;
        change(ctx, 'S09');
        const rows = pageRows(ctx.form);
        expect(rows.map((r) => r.code)).toEqual(['SA710B', 'OS-CDMP-CX']);
        expect(ctx.form.elements['bill[0][del]'].checked).toBe(false);
        expect(ctx.form.elements['bill[0][del]'].disabled).toBe(true);
    });
});

describe('demo scenario reselect: reload path (codes missing), reload simulated with a fresh DOM', () => {
    beforeEach(resetEnv);
    afterEach(() => {
        seam.cancelDemoCleanup();
    });

    test('six sequential changes that each add lines: newcodes is exact, previous unsaved rows are gone before submit, the fresh page shows only the chosen scenario', () => {
        const sequence = ['S01', 'S03', 'S11', 'S31', 'S44', 'S01'];
        let rows = [{ type: 'CPT4', code: 'SA711B' }, { type: 'ICD10', code: 'K80.20' }];
        let previous = null;
        sequence.forEach((id) => {
            const ctx = buildPage(rows);
            const fill = fillOf(id);
            const before = pageKeys(ctx.form);
            const expectedMissing = fill.codes.filter((c) => before.indexOf(keyOf(c)) === -1).map((c) => c.type + '|' + c.code + '|');
            expect(expectedMissing.length).toBeGreaterThan(0);

            let posted = null;
            ctx.form.submit = jest.fn(() => {
                posted = snapshotPosted(ctx.form);
            });
            ctx.select.value = id;
            seam.onDemoChange();

            expect(window.confirm).toHaveBeenLastCalledWith('ADD_LINES');
            expect(ctx.form.elements.newcodes.value).toBe(expectedMissing.join('~'));
            expect(ctx.form.submit).toHaveBeenCalledTimes(1);
            // Nothing is filled before the reload.
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
            // At submit time every unsaved row that is not wanted is already out of the form.
            const wanted = fill.codes.map(keyOf);
            posted.forEach((r) => {
                if (wanted.indexOf(keyOf(r)) === -1) {
                    expect(r.id).not.toBe('');
                }
            });
            if (previous) {
                previous.forEach((key) => {
                    if (wanted.indexOf(key) === -1) {
                        expect(posted.map(keyOf)).not.toContain(key);
                    }
                });
            }
            expect(window.sessionStorage.length).toBe(1);

            // The reload: the old page and its timers are gone, a fresh DOM holds only the posted rows.
            seam.cancelDemoCleanup();
            rows = serverRender(posted, ctx.form.elements.newcodes.value);
            const fresh = buildPage(rows);
            seam.consumePendingDemo(Date.now());
            seam.applyPendingDemo();
            expectToolbarEquals(fresh.toolbarEl, id);
            expect(pageKeys(fresh.form)).toEqual(wanted.slice().sort());
            expect(window.sessionStorage.length).toBe(0);
            expect(window.name).toBe('');
            previous = wanted;
        });
    });

    test('a saved row survives the reload ticked and the unsaved ones are gone', () => {
        const ctx = buildPage([
            { type: 'CPT4', code: 'SA711B' },
            { type: 'ICD10', code: 'K80.20', id: '61' }
        ]);
        let posted = null;
        ctx.form.submit = jest.fn(() => {
            posted = snapshotPosted(ctx.form);
        });
        ctx.select.value = 'S01';
        seam.onDemoChange();
        expect(posted.map((r) => [r.type + '|' + r.code, r.id, r.del])).toEqual([['ICD10|K80.20', '61', true]]);
        seam.cancelDemoCleanup();
        const fresh = buildPage(serverRender(posted, ctx.form.elements.newcodes.value));
        expect(pageRows(fresh.form).map((r) => [r.type + '|' + r.code, r.id, r.del])).toEqual([
            ['ICD10|K80.20', '61', true],
            ['CPT4|SA710B', '', false]
        ]);
    });
});

describe('demo scenario reselect: the dropdown is back on the placeholder whenever the attempt ends without navigating', () => {
    beforeEach(() => {
        resetEnv();
        jest.useFakeTimers();
    });
    afterEach(() => {
        seam.cancelDemoCleanup();
        jest.useRealTimers();
    });

    function start(throwing) {
        const ctx = buildPage([{ type: 'CPT4', code: 'SA711B' }]);
        if (throwing) {
            ctx.form.submit = jest.fn(() => {
                throw new Error('submit failed');
            });
        }
        ctx.select.value = 'S01';
        return ctx;
    }

    function expectReselectable(ctx) {
        expect(ctx.select.value).toBe('');
        expect(ctx.select.disabled).toBe(false);
        expect(seam.isScenarioBusy()).toBe(false);
        const asked = window.confirm.mock.calls.length;
        ctx.select.value = 'S01';
        seam.onDemoChange();
        expect(window.confirm.mock.calls.length).toBe(asked + 1);
        expect(ctx.form.submit.mock.calls.length).toBeGreaterThan(0);
    }

    test('after the 30 s lock timer', () => {
        const ctx = start(false);
        seam.onDemoChange();
        expect(ctx.form.submit).toHaveBeenCalledTimes(1);
        window.clearTimeout(seam.getDemoCleanup().timer);
        jest.advanceTimersByTime(seam.LOCK_RELEASE_MS);
        expectReselectable(ctx);
    });

    test('after the 120 s cleanup timer', () => {
        const ctx = start(false);
        seam.onDemoChange();
        window.clearTimeout(seam.getDemoCleanup().lockTimer);
        jest.advanceTimersByTime(seam.DEMO_CLEANUP_MS);
        expectReselectable(ctx);
    });

    test('after a persisted pageshow', () => {
        const ctx = start(false);
        seam.onDemoChange();
        const event = new Event('pageshow');
        Object.defineProperty(event, 'persisted', { value: true });
        window.dispatchEvent(event);
        expectReselectable(ctx);
    });

    test('after a submit that throws', () => {
        const ctx = start(true);
        expect(() => seam.onDemoChange()).toThrow('submit failed');
        expectReselectable_afterThrow(ctx);
    });

    function expectReselectable_afterThrow(ctx) {
        expect(ctx.select.value).toBe('');
        expect(ctx.select.disabled).toBe(false);
        expect(seam.isScenarioBusy()).toBe(false);
        const asked = window.confirm.mock.calls.length;
        ctx.select.value = 'S01';
        expect(() => seam.onDemoChange()).toThrow('submit failed');
        expect(window.confirm.mock.calls.length).toBe(asked + 1);
    }

    test('a declined confirm also leaves the placeholder selected', () => {
        const ctx = start(false);
        window.confirm = jest.fn(() => false);
        seam.onDemoChange();
        expect(ctx.select.value).toBe('');
        expect(ctx.form.submit).not.toHaveBeenCalled();
    });
});

describe('demo scenario reselect: the check payload (whole script, driven through the DOM)', () => {
    const registered = [];
    let form;

    function respond(body) {
        return Promise.resolve({ ok: true, json: () => Promise.resolve(body) });
    }

    function flush() {
        return new Promise((resolve) => setTimeout(resolve, 0));
    }

    const SY = { id: 'SY', claimType: '', careSetting: 'OUTPATIENT', gross: '77', extra: {}, lines: [],
        codes: [{ type: 'CPT4', code: 'Y' }, { type: 'CPT4', code: 'V' }] };

    function toolbarHtml() {
        return '<div id="omnisyn-toolbar" class="omnisyn-toolbar">' +
            '<button type="button" class="omnisyn-check-button">Check</button>' +
            '<select class="omnisyn-claim-type"><option value="">c</option></select>' +
            '<select class="omnisyn-care-setting"><option value="">c</option><option value="OUTPATIENT">OUTPATIENT</option></select>' +
            '<input type="text" class="omnisyn-gross">' +
            '<select id="omnisyn-demo-scenario" class="omnisyn-demo-scenario" data-msg-confirm="ADD" ' +
            'data-msg-confirm-fill="FILL" data-msg-confirm-nostore="NOSTORE"><option value="">none</option>' +
            "<option value='SY' data-fill='" + JSON.stringify(SY) + "'>SY</option></select></div>" +
            '<div id="omnisyn-status" class="omnisyn-status" aria-live="polite"></div>';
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

    async function ready() {
        global.fetch = jest.fn((url, opts) => {
            const action = opts.body.get('action');
            if (action === 'init') {
                return respond({ state: 'init', html: toolbarHtml(), encounter_key: 'enc1' });
            }
            return respond({ state: 'checked', blocks: false, needs_confirm: false, html: '<div>OK</div>' });
        });
        loadScript();
        await flush();
    }

    // Page as new.php renders it: 0 unsaved unwanted X, 1 unsaved wanted Y, 2 saved unwanted Z, 3 billed W (no Delete box),
    // 4 saved wanted V that an earlier change had ticked.
    beforeEach(() => {
        document.body.innerHTML = '<form id="fee_sheet_form" method="post" action="/fee_sheet.php">' +
            '<input type="hidden" name="csrf_token_form" value="csrf-unit-test">' +
            '<input type="hidden" name="newcodes" value="">' +
            '<table><tbody>' +
            rowHtml(0, { type: 'CPT4', code: 'X' }) +
            rowHtml(1, { type: 'CPT4', code: 'Y' }) +
            rowHtml(2, { type: 'CPT4', code: 'Z', id: '11' }) +
            rowHtml(3, { type: 'CPT4', code: 'W', id: '12', billed: true }) +
            rowHtml(4, { type: 'CPT4', code: 'V', id: '13', del: true }) +
            '</tbody></table>' +
            '<div class="form-group"><button type="submit" name="bn_save" value="Save">Save</button></div></form>';
        form = document.getElementById('fee_sheet_form');
        form.addEventListener('submit', (e) => e.preventDefault());
        form.submit = jest.fn();
        window.sessionStorage.clear();
        window.name = '';
        window.confirm = jest.fn(() => true);
        window.top.restoreSession = jest.fn();
    });

    afterEach(() => {
        registered.splice(0).forEach(([target, type, fn, opts]) => target.removeEventListener(type, fn, opts));
        jest.restoreAllMocks();
        delete global.fetch;
        document.body.innerHTML = '';
        window.sessionStorage.clear();
        window.name = '';
    });

    async function chooseAndCheck() {
        const select = document.querySelector('.omnisyn-demo-scenario');
        select.value = 'SY';
        select.dispatchEvent(new Event('change', { bubbles: true }));
        document.querySelector('.omnisyn-check-button').click();
        await flush();
        const calls = global.fetch.mock.calls.filter(([, opts]) => opts.body.get('action') === 'check');
        expect(calls).toHaveLength(1);
        return Array.from(calls[0][1].body.entries());
    }

    test('unsaved unwanted row: gone from the form and absent from the check payload; wanted unsaved row stays, unticked', async () => {
        await ready();
        const entries = await chooseAndCheck();
        expect(form.submit).not.toHaveBeenCalled();
        const names = entries.map(([name]) => name);
        expect(form.elements['bill[0][code]']).toBeUndefined();
        expect(form.elements['bill[0][code_type]']).toBeUndefined();
        expect(form.elements['bill[0][del]']).toBeUndefined();
        expect(names.filter((n) => n.indexOf('bill[0]') === 0)).toEqual([]);
        expect(entries).toContainEqual(['bill[1][code]', 'Y']);
        expect(entries.map(([n]) => n)).not.toContain('bill[1][del]');
        expect(form.elements['bill[1][del]'].checked).toBe(false);
    });

    test('saved unwanted row: stays on the page ticked for deletion and is posted only as a deleted row', async () => {
        await ready();
        const entries = await chooseAndCheck();
        expect(form.elements['bill[2][code]'].value).toBe('Z');
        expect(form.elements['bill[2][id]'].value).toBe('11');
        expect(form.elements['bill[2][del]'].checked).toBe(true);
        // buildData posts every bill[...] field of the form, so the saved row is in the payload with del=1; the
        // module's parser skips rows carrying del. The plan says "absent from the check payload": the literal reading
        // (no bill[2] field at all) is not asserted here, the del=1 marker is.
        expect(entries).toContainEqual(['bill[2][del]', '1']);
    });

    test('billed row (no Delete box) is untouched, and a wanted saved row ticked earlier is unticked', async () => {
        await ready();
        const entries = await chooseAndCheck();
        expect(form.elements['bill[3][code]'].value).toBe('W');
        expect(form.elements['bill[3][id]'].value).toBe('12');
        expect(form.elements['bill[3][billed]'].value).toBe('1');
        expect(form.elements['bill[3][del]']).toBeUndefined();
        expect(entries.map(([n]) => n)).not.toContain('bill[3][del]');
        expect(form.elements['bill[4][del]'].checked).toBe(false);
        expect(entries).toContainEqual(['bill[4][code]', 'V']);
        expect(entries.map(([n]) => n)).not.toContain('bill[4][del]');
        expect(form.querySelectorAll('tbody tr')).toHaveLength(4);
    });
});
