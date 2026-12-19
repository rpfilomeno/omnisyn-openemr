/**
 * @jest-environment jsdom
 */

/**
 * Plan all-48-scenarios, criterion 6: the dropdown fill works for the new entries of the module's real
 * data/demo_scenarios.json, across the kinds of scenario, both in place and after the reload.
 *
 * The fill object is built from the data file the way DemoScenario::fillData() builds it in PHP (id, codes, claimType,
 * careSetting, gross, extra, lines = oncologyLines, provider; no encounterDate).
 *
 * Run with: npm run test:js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const seam = require('../../interface/modules/custom_modules/oe-module-omnisyn/public/js/omnisyn-fee-sheet.js');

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

function build() {
    const accident = allExtraKeys().filter((k) => ACCIDENT_KEYS.indexOf(k) !== -1);
    const general = allExtraKeys().filter((k) => ACCIDENT_KEYS.indexOf(k) === -1);
    const inputs = (keys) => keys.map((k) => '<input data-omnisyn-key="' + k + '">').join('');
    document.body.innerHTML =
        '<form id="fee_sheet_form">' +
        '<input name="newcodes" value="">' +
        '<input name="form_date" value="' + VISIT_DATE + '">' +
        '<select name="ProviderID"><option value="">-</option></select>' +
        '</form>' +
        '<div id="omnisyn-toolbar">' +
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
        '<option value="">none</option></select>' +
        '</div>';
    const form = document.getElementById('fee_sheet_form');
    form.submit = jest.fn();
    const toolbarEl = document.getElementById('omnisyn-toolbar');
    seam.setState({ form: form, toolbarEl: toolbarEl, encounterKey: 'enc1' });
    return { form, toolbarEl };
}

function addScenario(toolbarEl, id) {
    const fill = fillOf(id);
    const opt = document.createElement('option');
    opt.value = id;
    opt.setAttribute('data-fill', JSON.stringify(fill));
    toolbarEl.querySelector('.omnisyn-demo-scenario').appendChild(opt);
    return fill;
}

function addBill(form, n, type, code) {
    form.insertAdjacentHTML('beforeend',
        '<input name="bill[' + n + '][code_type]" value="' + type + '">' +
        '<input name="bill[' + n + '][code]" value="' + code + '">');
}

function val(toolbarEl, selector) {
    return toolbarEl.querySelector(selector).value;
}

function extra(toolbarEl, key) {
    return val(toolbarEl, '[data-omnisyn-key="' + key + '"]');
}

describe('omnisyn fee sheet demo: entries of the real data file', () => {
    let ctx;
    beforeEach(() => {
        window.sessionStorage.clear();
        window.name = '';
        window.confirm = jest.fn(() => true);
        window.top.restoreSession = jest.fn();
        ctx = build();
    });

    function choose(id) {
        const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
        select.value = id;
        seam.onDemoChange();
        return select;
    }

    test('the data file offers the new entries used here', () => {
        ['S04', 'S05', 'S09', 'S11', 'S13', 'S21', 'S23', 'S29', 'S32', 'S45', 'S46'].forEach((id) => {
            expect(ENTRIES[id]).toBeDefined();
        });
        expect(ENTRIES.S41).toBeUndefined();
    });

    test('S05 (INPATIENT) fills the care setting in place when its code line is already on the sheet', () => {
        const fill = addScenario(ctx.toolbarEl, 'S05');
        addBill(ctx.form, 0, fill.codes[0].type, fill.codes[0].code);
        choose('S05');
        expect(window.confirm).toHaveBeenCalledWith('FILL_ONLY');
        expect(ctx.form.submit).not.toHaveBeenCalled();
        expect(val(ctx.toolbarEl, '.omnisyn-care-setting')).toBe('INPATIENT');
        expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe(ENTRIES.S05.panel.claimType);
        expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('6800');
    });

    test('S05 (INPATIENT) fills the care setting after the reload', () => {
        const fill = addScenario(ctx.toolbarEl, 'S05');
        choose('S05');
        expect(window.confirm).toHaveBeenCalledWith('ADD_LINES');
        expect(ctx.form.elements.newcodes.value).toBe(fill.codes[0].type + '|' + fill.codes[0].code + '|');
        expect(ctx.form.submit).toHaveBeenCalledTimes(1);
        expect(val(ctx.toolbarEl, '.omnisyn-care-setting')).toBe('');
        seam.applyPendingDemo();
        expect(val(ctx.toolbarEl, '.omnisyn-care-setting')).toBe('INPATIENT');
        expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('6800');
    });

    test('S46 fills the decimal days_since_accident as typed, in place and after the reload', () => {
        expect(ENTRIES.S46.extra.days_since_accident).toBe('0.5');
        seam.applyFill(fillOf('S46'));
        expect(extra(ctx.toolbarEl, 'days_since_accident')).toBe('0.5');
        expect(extra(ctx.toolbarEl, 'accident_ref')).toBe('PA-ACC-P05-S46');
        expect(extra(ctx.toolbarEl, 'service_type')).toBe('PHYSIO');
        expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('1200');

        ctx = build();
        addScenario(ctx.toolbarEl, 'S46');
        choose('S46');
        seam.applyPendingDemo();
        expect(extra(ctx.toolbarEl, 'days_since_accident')).toBe('0.5');
        expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('PERSONAL_ACCIDENT');
    });

    test('S23 (WORK_INJURY) shows and fills the accident group', () => {
        const group = ctx.toolbarEl.querySelector('[data-group="accident"]');
        seam.applyFill(fillOf('S04'));
        expect(group.hidden).toBe(true);
        seam.applyFill(fillOf('S23'));
        expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('WORK_INJURY');
        expect(val(ctx.toolbarEl, '.omnisyn-care-setting')).toBe('INPATIENT');
        expect(group.hidden).toBe(false);
        expect(extra(ctx.toolbarEl, 'accident_flag')).toBe('WORKPLACE');
        expect(extra(ctx.toolbarEl, 'accident_status')).toBe('CONFIRMED');
        Array.from(group.querySelectorAll('[data-omnisyn-key]')).forEach((el) => {
            expect(el.disabled).toBe(false);
        });
        expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('22000');
    });

    test('S09 and S13 fill their scheme and referral extras and nothing from the previous scenario', () => {
        seam.applyFill(fillOf('S09'));
        expect(extra(ctx.toolbarEl, 'scheme')).toBe('CDMP');
        expect(extra(ctx.toolbarEl, 'cdmp_chronicity')).toBe('COMPLEX');
        expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('CDMP');
        seam.applyFill(fillOf('S13'));
        expect(extra(ctx.toolbarEl, 'scheme')).toBe('');
        expect(extra(ctx.toolbarEl, 'cdmp_chronicity')).toBe('');
        expect(extra(ctx.toolbarEl, 'referral')).toBe('POLYCLINIC');
        expect(extra(ctx.toolbarEl, 'scan_type')).toBe('PLAIN_XRAY');
        expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('SOC_OUTPATIENT');
        expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('85');
    });

    test('S11 adds both of its lines in one submit, joined by a tilde', () => {
        addScenario(ctx.toolbarEl, 'S11');
        choose('S11');
        expect(ctx.form.elements.newcodes.value).toBe('HCPCS|OS-CDMP-CX|~HCPCS|OS-LAB-CHR|');
        seam.applyPendingDemo();
        expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('420');
    });

    test('S21 adds its two CPT4 lines in the data order, and only the missing one when one is already there', () => {
        addScenario(ctx.toolbarEl, 'S21');
        const codes = ENTRIES.S21.codes;
        expect(codes.map((c) => c.code)).toEqual(['SA711B', 'OSD-2B-UMBH']);
        addBill(ctx.form, 0, 'CPT4', 'SA711B');
        choose('S21');
        expect(ctx.form.elements.newcodes.value).toBe('CPT4|OSD-2B-UMBH|');
    });

    test('S32 fills the COB claim type and the service class', () => {
        seam.applyFill(fillOf('S32'));
        expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('COB');
        expect(extra(ctx.toolbarEl, 'service_class')).toBe('SPECIALIST');
        expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('5200');
    });

    test('every entry of the file fills its claim type, care setting, gross and extras exactly', () => {
        DATA.scenarios.forEach((entry) => {
            ctx = build();
            const fill = fillOf(entry.id);
            seam.applyFill(fill);
            expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe((entry.panel && entry.panel.claimType) || '');
            expect(val(ctx.toolbarEl, '.omnisyn-care-setting')).toBe(entry.panel.careSetting);
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe(entry.panel.gross);
            Object.keys(entry.extra || {}).forEach((key) => {
                expect(extra(ctx.toolbarEl, key)).toBe(entry.extra[key]);
            });
        });
    });

    test('scenarios dated or undated (S29, S36, S44, S46 dated; S45, S48 undated) never change the visit date, in place or after the reload', () => {
        expect(ENTRIES.S29.encounterDate).toBe('2026-11-27');
        expect(ENTRIES.S46.encounterDate).toBe('2026-11-27');
        expect(ENTRIES.S45.encounterDate).toBeUndefined();
        expect(ENTRIES.S48.encounterDate).toBeUndefined();
        ['S29', 'S36', 'S44', 'S46', 'S45', 'S48'].forEach((id) => {
            ctx = build();
            const fill = addScenario(ctx.toolbarEl, id);
            expect(fill.encounterDate).toBeUndefined();
            expect(ctx.toolbarEl.querySelector('option[value="' + id + '"]').getAttribute('data-fill')).not.toContain('2026-11-27');
            choose(id);
            seam.applyPendingDemo();
            expect(ctx.form.elements.form_date.value).toBe(VISIT_DATE);

            ctx = build();
            const again = addScenario(ctx.toolbarEl, id);
            addBill(ctx.form, 0, again.codes[0].type, again.codes[0].code);
            again.codes.slice(1).forEach((c, i) => addBill(ctx.form, i + 1, c.type, c.code));
            choose(id);
            expect(ctx.form.elements.form_date.value).toBe(VISIT_DATE);
        });
    });
});
