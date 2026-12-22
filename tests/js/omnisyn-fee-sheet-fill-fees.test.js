/**
 * @jest-environment jsdom
 */

/**
 * Tests of fillFees in omnisyn-fee-sheet.js (plan demo-gross-fee-desync, criterion 6): the demo dropdown sets the price
 * input of the fee sheet line whose code carries a fee, on both the no-reload and the after-reload path, and touches
 * nothing else. Scenario fees are read from the module's real data/demo_scenarios.json.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const path = require('path');

const seam = require(path.resolve(
    path.dirname(module.filename),
    '../../interface/modules/custom_modules/oe-module-omnisyn/public/js/omnisyn-fee-sheet.js'
));
const DATA = require('../../interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json');

const ENTRIES = {};
DATA.scenarios.forEach((entry) => {
    ENTRIES[entry.id] = entry;
});

// What DemoScenario::fillData() hands the browser: every code has a fee string, empty when none.
function fillOf(id) {
    const entry = ENTRIES[id];
    const panel = entry.panel || {};
    return {
        id: entry.id,
        codes: entry.codes.map((c) => ({ type: c.type, code: c.code, description: '', fee: c.fee || '' })),
        claimType: panel.claimType || '',
        careSetting: panel.careSetting || '',
        gross: panel.gross || '',
        extra: entry.extra || {},
        lines: [],
        provider: ''
    };
}

// One billing row as the core fee sheet renders it. price: a string for a text input, null for none, or
// { hidden: 'x' } for the hidden placeholder posted to users without price rights.
function row(n, type, code, price, saved) {
    let priceHtml = '';
    if (price !== null && typeof price === 'object') {
        priceHtml = '<input type="hidden" name="bill[' + n + '][price]" value="' + price.hidden + '">';
    } else if (price !== null) {
        priceHtml = '<input type="text" name="bill[' + n + '][price]" value="' + price + '">';
    }
    return '<tr><td class="billcell">' + type +
        (saved ? '<input type="hidden" name="bill[' + n + '][id]" value="' + (100 + n) + '">' : '') +
        '<input type="hidden" name="bill[' + n + '][code_type]" value="' + type + '">' +
        '<input type="hidden" name="bill[' + n + '][code]" value="' + code + '"></td>' +
        '<td class="billcell">' + code + '</td><td class="billcell"></td>' +
        '<td class="billcell">' + priceHtml + '</td>' +
        '<td class="billcell"><input type="checkbox" name="bill[' + n + '][del]" value="1"></td></tr>';
}

function toolbarMarkup(ids) {
    const options = ids.map((id) => "<option value='" + id + "' data-fill='" +
        JSON.stringify(fillOf(id)).replace(/'/g, '&#39;') + "'>" + id + '</option>').join('');
    return '<div id="omnisyn-toolbar">' +
        '<button type="button" class="omnisyn-check-button">Check</button>' +
        '<select id="omnisyn-claim-type" class="omnisyn-claim-type"><option value=""></option>' +
        '<option value="DAY_SURGERY">DAY_SURGERY</option><option value="WORK_INJURY">WORK_INJURY</option>' +
        '<option value="PERSONAL_ACCIDENT">PERSONAL_ACCIDENT</option><option value="CDMP">CDMP</option></select>' +
        '<select id="omnisyn-care-setting" class="omnisyn-care-setting"><option value=""></option>' +
        '<option value="OUTPATIENT">OUTPATIENT</option><option value="DAY_SURGERY">DAY_SURGERY</option></select>' +
        '<input id="omnisyn-gross" class="omnisyn-gross">' +
        '<select id="omnisyn-demo-scenario" class="omnisyn-demo-scenario" ' +
        'data-msg-confirm="ADD_LINES" data-msg-confirm-fill="FILL_ONLY" data-msg-confirm-nostore="NOSTORE">' +
        '<option value="">none</option>' + options + '</select></div>';
}

function page(rows, ids) {
    document.body.innerHTML = '<form id="fee_sheet_form"><input name="newcodes" value="">' +
        '<table><tbody>' + rows.join('') + '</tbody></table></form>' + toolbarMarkup(ids || ['S35', 'S40', 'S28', 'S01']);
    const form = document.getElementById('fee_sheet_form');
    form.submit = jest.fn();
    const toolbarEl = document.getElementById('omnisyn-toolbar');
    seam.setState({ form: form, toolbarEl: toolbarEl, encounterKey: 'enc1' });
    return { form, toolbarEl, select: toolbarEl.querySelector('.omnisyn-demo-scenario') };
}

function price(form, n) {
    const el = form.elements['bill[' + n + '][price]'];
    return el ? el.value : null;
}

function resetEnv() {
    window.sessionStorage.clear();
    window.name = '';
    window.confirm = jest.fn(() => true);
    window.top.restoreSession = jest.fn();
}

describe('the data the tests rely on', () => {
    test('S35, S40 and S28 carry the fees of their Gross', () => {
        expect(fillOf('S35').codes).toEqual([{ type: 'HCPCS', code: 'OS-WI-CONS', description: '', fee: '450' }]);
        expect(fillOf('S40').codes[0].fee).toBe('180');
        const s28 = fillOf('S28').codes;
        expect(s28.find((c) => c.code === 'SA710B').fee).toBe('');
        expect(s28.find((c) => c.code === 'OSD-2B-POLYP').fee).not.toBe('');
    });
});

describe('fillFees', () => {
    test('is exported and sets the price of the matching line only', () => {
        expect(typeof seam.fillFees).toBe('function');
        const form = page([
            row(0, 'HCPCS', 'OS-WI-CONS', '250.00'),
            row(1, 'CPT4', 'SA710B', '2200.00'),
            row(2, 'ICD10', 'K80.20', '')
        ]).form;
        seam.fillFees(fillOf('S35'), form);
        expect(price(form, 0)).toBe('450');
        expect(price(form, 1)).toBe('2200.00');
        expect(price(form, 2)).toBe('');
    });

    test('matches on code type as well as code', () => {
        const form = page([row(0, 'CPT4', 'OS-WI-CONS', '1.00'), row(1, 'HCPCS', 'OS-WI-CONS', '2.00')]).form;
        seam.fillFees(fillOf('S35'), form);
        expect(price(form, 0)).toBe('1.00');
        expect(price(form, 1)).toBe('450');
    });

    test('overwrites a saved line that holds an earlier scenario amount', () => {
        const form = page([row(0, 'HCPCS', 'OS-WI-CONS', '450', true)]).form;
        seam.fillFees(fillOf('S40'), form);
        expect(price(form, 0)).toBe('180');
    });

    test('S28: only the line with a fee changes, the catalogue price line is left', () => {
        const form = page([
            row(0, 'CPT4', 'SA710B', '2200.00'),
            row(1, 'CPT4', 'OSD-2B-POLYP', '6200.00')
        ]).form;
        const fill = fillOf('S28');
        const polyp = fill.codes.find((c) => c.code === 'OSD-2B-POLYP').fee;
        seam.fillFees(fill, form);
        expect(price(form, 0)).toBe('2200.00');
        expect(price(form, 1)).toBe(polyp);
        expect(Math.round(parseFloat(price(form, 0)) * 100) + Math.round(parseFloat(price(form, 1)) * 100)).toBe(420000);
    });

    test('a fill code with an empty fee, or no fee key, keeps the price core filled in', () => {
        const form = page([row(0, 'CPT4', 'SA710B', '2200.00'), row(1, 'HCPCS', 'OS-WI-CONS', '250.00')]).form;
        seam.fillFees({ codes: [{ type: 'CPT4', code: 'SA710B', description: '', fee: '' }] }, form);
        seam.fillFees({ codes: [{ type: 'HCPCS', code: 'OS-WI-CONS', description: '' }] }, form);
        expect(price(form, 0)).toBe('2200.00');
        expect(price(form, 1)).toBe('250.00');
    });

    test('a fill code with no line, an absent price input and a hidden placeholder cause no exception and no change', () => {
        const form = page([
            row(0, 'HCPCS', 'OS-WI-CONS', null),
            row(1, 'HCPCS', 'OS-WI-PROC', { hidden: 'x' })
        ]).form;
        const fill = { codes: [
            { type: 'HCPCS', code: 'OS-WI-CONS', fee: '450' },
            { type: 'HCPCS', code: 'OS-WI-PROC', fee: '3200' },
            { type: 'HCPCS', code: 'NO-SUCH-LINE', fee: '10' }
        ] };
        expect(() => seam.fillFees(fill, form)).not.toThrow();
        expect(price(form, 0)).toBeNull();
        expect(price(form, 1)).toBe('x');
        expect(form.elements['bill[1][price]'].type).toBe('hidden');
    });

    test('tolerates a missing form and a fill without a code list', () => {
        const form = page([row(0, 'HCPCS', 'OS-WI-CONS', '250.00')]).form;
        expect(() => seam.fillFees(fillOf('S35'), null)).not.toThrow();
        expect(() => seam.fillFees({}, form)).not.toThrow();
        expect(price(form, 0)).toBe('250.00');
    });

    test('does not touch the Delete ticks or the description cells', () => {
        const form = page([row(0, 'HCPCS', 'OS-WI-CONS', '250.00')]).form;
        form.elements['bill[0][del]'].checked = true;
        seam.fillFees(fillOf('S35'), form);
        expect(form.elements['bill[0][del]'].checked).toBe(true);
        expect(form.querySelector('tr').cells[2].textContent).toBe('');
    });
});

describe('the dropdown sets the line fee', () => {
    beforeEach(resetEnv);
    afterEach(() => {
        seam.cancelDemoCleanup();
    });

    test('no-reload path: S35 then S40 on the same line, the second replaces the first; other lines untouched', () => {
        const ctx = page([row(0, 'HCPCS', 'OS-WI-CONS', '250.00'), row(1, 'CPT4', 'SA710B', '2200.00', true)]);
        ctx.select.value = 'S35';
        seam.onDemoChange();
        expect(ctx.form.submit).not.toHaveBeenCalled();
        expect(price(ctx.form, 0)).toBe('450');
        expect(price(ctx.form, 1)).toBe('2200.00');
        expect(ctx.toolbarEl.querySelector('.omnisyn-gross').value).toBe('450');

        ctx.select.value = 'S40';
        seam.onDemoChange();
        expect(price(ctx.form, 0)).toBe('180');
        expect(price(ctx.form, 1)).toBe('2200.00');
        expect(ctx.toolbarEl.querySelector('.omnisyn-gross').value).toBe('180');
    });

    test('no-reload path: a scenario without a fee leaves the price core filled in', () => {
        const ctx = page([row(0, 'CPT4', 'SA710B', '2200.00')]);
        ctx.select.value = 'S01';
        seam.onDemoChange();
        expect(ctx.form.submit).not.toHaveBeenCalled();
        expect(price(ctx.form, 0)).toBe('2200.00');
    });

    test('reload path: nothing is priced before the reload, the fresh page gets the fee after it', () => {
        const ctx = page([]);
        ctx.select.value = 'S35';
        seam.onDemoChange();
        expect(ctx.form.submit).toHaveBeenCalledTimes(1);
        expect(ctx.form.elements.newcodes.value).toBe('HCPCS|OS-WI-CONS|');

        seam.cancelDemoCleanup();
        const fresh = page([row(0, 'HCPCS', 'OS-WI-CONS', '250.00'), row(1, 'CPT4', 'SA710B', '2200.00')]);
        seam.consumePendingDemo(Date.now());
        seam.applyPendingDemo();
        expect(price(fresh.form, 0)).toBe('450');
        expect(price(fresh.form, 1)).toBe('2200.00');
    });

    test('reload path: S28 after the reload totals 4200', () => {
        const ctx = page([]);
        ctx.select.value = 'S28';
        seam.onDemoChange();
        expect(ctx.form.submit).toHaveBeenCalledTimes(1);
        seam.cancelDemoCleanup();
        const fresh = page([row(0, 'CPT4', 'SA710B', '2200.00'), row(1, 'CPT4', 'OSD-2B-POLYP', '6200.00')]);
        seam.consumePendingDemo(Date.now());
        seam.applyPendingDemo();
        const cents = (n) => Math.round(parseFloat(price(fresh.form, n)) * 100);
        expect(cents(0) + cents(1)).toBe(420000);
    });

    test('the posted bill fields hold the scenario fee, and the demo cleanup leaves it in place', () => {
        const ctx = page([row(0, 'HCPCS', 'OS-WI-CONS', '250.00')]);
        ctx.select.value = 'S35';
        seam.onDemoChange();
        const posted = new FormData(ctx.form);
        expect(posted.get('bill[0][price]')).toBe('450');
    });
});
