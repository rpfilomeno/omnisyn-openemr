/**
 * @jest-environment jsdom
 */

/**
 * Acceptance tests for docs/work/dropdown-diagnosis-description/plan.md, criteria 3 and 4: a diagnosis line added by the
 * demo scenario dropdown shows its code description, written as text into the empty description cell (the third cell
 * of the billing row) and nowhere else.
 *
 * The fill carries the description on each code: fill.codes[n] = { type, code, description }.
 * Rows are modelled as interface/forms/fee_sheet/new.php renders them: cell 1 holds the code type and the hidden
 * bill[n][...] inputs, cell 2 the Delete box, cell 3 the description (display only, no input).
 *
 * Both paths that apply a fill are covered: the one after the reload (applyPendingDemo) and the in-place one
 * (onDemoChange when every code is already on the sheet).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const path = require('path');

const SCRIPT_PATH = path.resolve(
    path.dirname(module.filename),
    '../../interface/modules/custom_modules/oe-module-omnisyn/public/js/omnisyn-fee-sheet.js'
);
const seam = require(SCRIPT_PATH);

const VISIT_DATE = '2026-12-01';
const K80 = 'Calculus of gallbladder with other cholecystitis without obstruction';

function fillWith(codes) {
    return {
        id: 'S33',
        codes: codes,
        claimType: 'PRE_POST',
        careSetting: 'OUTPATIENT',
        gross: '640',
        extra: {},
        lines: [],
        provider: ''
    };
}

// One billing row: row = { type, code, id?, desc? }.
function rowHtml(n, row) {
    return '<tr class="bill-row"><td class="billcell">' + row.type +
        (row.id ? '<input type="hidden" name="bill[' + n + '][id]" value="' + row.id + '">' : '') +
        '<input type="hidden" name="bill[' + n + '][code_type]" value="' + row.type + '">' +
        '<input type="hidden" name="bill[' + n + '][code]" value="' + row.code + '"></td>' +
        '<td class="billcell"><input type="checkbox" name="bill[' + n + '][del]" value="1"></td>' +
        '<td class="billcell">' + (row.desc || '') + '</td></tr>';
}

function page(rows, fill) {
    document.body.innerHTML =
        '<form id="fee_sheet_form">' +
        '<input name="newcodes" value="">' +
        '<input name="form_date" value="' + VISIT_DATE + '">' +
        '<select name="ProviderID"><option value="">-</option></select>' +
        '<table><tbody>' + rows.map((r, n) => rowHtml(n, r)).join('') + '</tbody></table>' +
        '</form>' +
        '<div id="omnisyn-toolbar">' +
        '<button type="button" class="omnisyn-check-button">Check</button>' +
        '<select class="omnisyn-claim-type"><option value=""></option><option value="PRE_POST">PRE_POST</option></select>' +
        '<select class="omnisyn-care-setting"><option value=""></option><option value="OUTPATIENT">OUTPATIENT</option></select>' +
        '<input class="omnisyn-gross">' +
        '<select id="omnisyn-demo-scenario" class="omnisyn-demo-scenario" data-msg-confirm="ADD" ' +
        'data-msg-confirm-fill="FILL" data-msg-confirm-nostore="NOSTORE"><option value="">none</option>' +
        "<option value='S33' data-fill='" + JSON.stringify(fill).replace(/'/g, '&#39;') + "'>S33</option></select>" +
        '</div>';
    const form = document.getElementById('fee_sheet_form');
    form.submit = jest.fn();
    const toolbarEl = document.getElementById('omnisyn-toolbar');
    seam.setState({ form: form, toolbarEl: toolbarEl, encounterKey: 'enc1' });
    return { form, toolbarEl, select: toolbarEl.querySelector('.omnisyn-demo-scenario') };
}

function cells(form) {
    return Array.from(form.querySelectorAll('tbody tr')).map((tr) => tr.querySelectorAll('td')[2].innerHTML);
}

function reloadFill(rows, fill) {
    const ctx = page(rows, fill);
    seam.writeDemoFlag('enc1', 'S33', Date.now());
    seam.applyPendingDemo();
    return ctx;
}

function inPlace(rows, fill) {
    const ctx = page(rows, fill);
    ctx.select.value = 'S33';
    seam.onDemoChange();
    return ctx;
}

beforeEach(() => {
    window.sessionStorage.clear();
    window.name = '';
    window.confirm = jest.fn(() => true);
    window.top.restoreSession = jest.fn();
});
afterEach(() => {
    seam.cancelDemoCleanup();
});

const PATHS = [['after the reload (applyPendingDemo)', reloadFill], ['in place (onDemoChange)', inPlace]];

describe.each(PATHS)('diagnosis description %s', (label, run) => {
    test('an empty description cell of the scenario ICD10 row gets the description', () => {
        const fill = fillWith([
            { type: 'ICD10', code: 'K80.20', description: K80 },
            { type: 'HCPCS', code: 'OS-POSTOP', description: '' }
        ]);
        const ctx = run([{ type: 'ICD10', code: 'K80.20' }, { type: 'HCPCS', code: 'OS-POSTOP', desc: 'Post-op visit' }], fill);
        expect(cells(ctx.form)).toEqual([K80, 'Post-op visit']);
        expect(ctx.form.querySelectorAll('tbody tr')[0].querySelectorAll('td')[2].textContent).toBe(K80);
    });

    test('a cell that already holds text is not overwritten', () => {
        const fill = fillWith([{ type: 'ICD10', code: 'K80.20', description: K80 }]);
        const ctx = run([{ type: 'ICD10', code: 'K80.20', desc: 'Existing core text' }], fill);
        expect(cells(ctx.form)).toEqual(['Existing core text']);
    });

    test('a row of another code is unchanged, even when its cell is empty', () => {
        const fill = fillWith([
            { type: 'ICD10', code: 'K80.20', description: K80 },
            { type: 'ICD10', code: 'Z00.00', description: '' }
        ]);
        const ctx = run([
            { type: 'ICD10', code: 'K80.20' },
            { type: 'ICD10', code: 'E11.9', id: '7' },
            { type: 'CPT4', code: 'K80.20', id: '8' },
            { type: 'ICD10', code: 'Z00.00' }
        ], fill);
        // Same code under another type, another diagnosis, and a fill entry with an empty description: all stay blank.
        expect(cells(ctx.form)).toEqual([K80, '', '', '']);
    });

    test('the description is inserted as text, not HTML', () => {
        const hostile = '<b>x</b> & <img src=x onerror=alert(1)>';
        const fill = fillWith([{ type: 'ICD10', code: 'K80.20', description: hostile }]);
        const ctx = run([{ type: 'ICD10', code: 'K80.20' }], fill);
        const cell = ctx.form.querySelectorAll('tbody tr')[0].querySelectorAll('td')[2];
        expect(cell.textContent).toBe(hostile);
        expect(cell.children).toHaveLength(0);
        expect(cell.querySelector('b')).toBeNull();
        expect(cell.querySelector('img')).toBeNull();
    });

    test('nothing else changes: no input created, newcodes, ticks and row count stay', () => {
        const fill = fillWith([{ type: 'ICD10', code: 'K80.20', description: K80 }]);
        const ctx = run([{ type: 'ICD10', code: 'K80.20' }], fill);
        expect(ctx.form.submit).not.toHaveBeenCalled();
        expect(ctx.form.elements.newcodes.value).toBe('');
        expect(ctx.form.elements['bill[0][del]'].checked).toBe(false);
        expect(Array.from(ctx.form.elements).map((el) => el.name).filter((n) => /code_text|description/.test(n))).toEqual([]);
        expect(ctx.form.querySelectorAll('tbody tr')).toHaveLength(1);
        expect(ctx.form.querySelectorAll('tbody tr td')).toHaveLength(3);
    });

    test('a fill without descriptions (older markup) and a missing row are skipped silently', () => {
        const noDesc = fillWith([{ type: 'ICD10', code: 'K80.20' }]);
        const ctx = run([{ type: 'ICD10', code: 'K80.20' }], noDesc);
        expect(cells(ctx.form)).toEqual(['']);
        const absent = fillWith([{ type: 'ICD10', code: 'K80.20', description: K80 }]);
        const ctx2 = run([{ type: 'ICD10', code: 'E11.9', id: '5' }], absent);
        expect(cells(ctx2.form)).toEqual(['']);
    });
});

describe('diagnosis description: only unticked scenario rows of the chosen fill', () => {
    test('a saved ICD10 row that is not in the new scenario is ticked and stays blank', () => {
        const fill = fillWith([{ type: 'ICD10', code: 'K80.20', description: K80 }]);
        const ctx = page([{ type: 'ICD10', code: 'K80.20' }, { type: 'ICD10', code: 'E11.9', id: '9' }], fill);
        ctx.select.value = 'S33';
        seam.onDemoChange();
        expect(ctx.form.elements['bill[1][del]'].checked).toBe(true);
        expect(cells(ctx.form)).toEqual([K80, '']);
    });
});
