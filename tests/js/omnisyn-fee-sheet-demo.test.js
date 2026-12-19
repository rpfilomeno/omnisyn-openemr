/**
 * @jest-environment jsdom
 */

/**
 * Tests for the demo scenario dropdown logic in the OmniSyn fee sheet script, through its
 * guarded module.exports test seam.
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

const S01 = {
    id: 'S01',
    claimType: 'DAY_SURGERY',
    careSetting: 'DAY_SURGERY',
    gross: '2200',
    extra: {},
    lines: [],
    provider: 'Dr Tan',
    codes: [{ type: 'SA', code: '710B' }]
};
const S10 = {
    id: 'S10',
    claimType: 'MEDISAVE',
    careSetting: 'INPATIENT',
    gross: '900',
    extra: { scheme: 'CHAS', referral: 'X' },
    lines: [],
    codes: []
};
const S12 = {
    id: 'S12',
    claimType: 'SOC_OUTPATIENT',
    careSetting: '',
    gross: '580',
    extra: { referral: 'POLYCLINIC', service: 'SCAN' },
    lines: [],
    codes: []
};
const S31 = {
    id: 'S31',
    claimType: 'ONCOLOGY',
    careSetting: 'OUTPATIENT',
    gross: '60',
    extra: {},
    lines: [
        { type: 'CDL_DRUG', code: 'D1', amount: '10', drug_code: 'DC1' },
        { type: 'CDL_DRUG', code: 'D2', amount: '20', drug_code: 'DC2' },
        { type: 'SERVICE', code: 'SV', amount: '30' }
    ],
    codes: []
};

function options(values) {
    return values.map((v) => '<option value="' + v + '">' + v + '</option>').join('');
}

function build() {
    document.body.innerHTML =
        '<form id="fee_sheet_form">' +
        '<input name="newcodes" value="">' +
        '<select name="ProviderID"><option value="">-</option>' +
        '<option value="7"> Dr Tan </option><option value="8">Dr Tan</option></select>' +
        '</form>' +
        '<div id="omnisyn-toolbar">' +
        '<select id="omnisyn-claim-type" class="omnisyn-claim-type">' + options(['', 'MEDISAVE', 'SOC_OUTPATIENT', 'DAY_SURGERY', 'ONCOLOGY']) + '</select>' +
        '<select id="omnisyn-care-setting" class="omnisyn-care-setting">' + options(['', 'DAY_SURGERY', 'INPATIENT', 'OUTPATIENT']) + '</select>' +
        '<input id="omnisyn-gross" class="omnisyn-gross">' +
        '<fieldset class="omnisyn-group" data-claim-types="MEDISAVE SOC_OUTPATIENT">' +
        '<input data-omnisyn-key="scheme"><input data-omnisyn-key="referral"><input data-omnisyn-key="service">' +
        '</fieldset>' +
        '<fieldset class="omnisyn-group" data-claim-types="">' +
        '<div class="omnisyn-line-rows"></div>' +
        '<template class="omnisyn-line-template"><div class="omnisyn-line-row">' +
        '<select id="omnisyn-line-N-type" data-omnisyn-line="type">' + options(['', 'CDL_DRUG', 'SERVICE']) + '</select>' +
        '<input id="omnisyn-line-N-amount" data-omnisyn-line="amount">' +
        '<input id="omnisyn-line-N-code" data-omnisyn-line="code">' +
        '<input id="omnisyn-line-N-drug-code" data-omnisyn-line="drug_code">' +
        '</div></template></fieldset>' +
        '<select id="omnisyn-demo-scenario" class="omnisyn-demo-scenario" ' +
        'data-msg-confirm="ADD_LINES" data-msg-confirm-fill="FILL_ONLY" data-msg-confirm-nostore="NOSTORE"><option value="">none</option></select>' +
        '</div>';
    const form = document.getElementById('fee_sheet_form');
    form.submit = jest.fn();
    const toolbarEl = document.getElementById('omnisyn-toolbar');
    seam.setState({ form: form, toolbarEl: toolbarEl, encounterKey: 'enc1' });
    return { form, toolbarEl };
}

function addBill(form, n, type, code) {
    form.insertAdjacentHTML('beforeend',
        '<input name="bill[' + n + '][code_type]" value="' + type + '">' +
        '<input name="bill[' + n + '][code]" value="' + code + '">');
}

function addScenario(toolbarEl, fill) {
    const opt = document.createElement('option');
    opt.value = fill.id;
    opt.setAttribute('data-fill', JSON.stringify(fill));
    toolbarEl.querySelector('.omnisyn-demo-scenario').appendChild(opt);
}

function lineRows(toolbarEl) {
    return Array.from(toolbarEl.querySelectorAll('.omnisyn-line-rows .omnisyn-line-row'));
}

function val(toolbarEl, selector) {
    return toolbarEl.querySelector(selector).value;
}

describe('omnisyn fee sheet demo scenario', () => {
    let ctx;
    beforeEach(() => {
        window.sessionStorage.clear();
        window.name = '';
        window.confirm = jest.fn(() => true);
        window.top.restoreSession = jest.fn();
        ctx = build();
    });
    afterEach(() => {
        jest.useRealTimers();
    });

    test('plain load does not fill and nothing was submitted', () => {
        expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('');
        expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
        expect(lineRows(ctx.toolbarEl)).toHaveLength(0);
        expect(ctx.form.elements.newcodes.value).toBe('');
        expect(window.confirm).not.toHaveBeenCalled();
        seam.applyPendingDemo();
        expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
        expect(window.sessionStorage.length).toBe(0);
    });

    describe('missingCodes', () => {
        test('all missing when the form has no bill lines', () => {
            const fill = { codes: [{ type: 'SA', code: '710B' }, { type: 'CPT4', code: '99213' }] };
            expect(seam.missingCodes(fill, ctx.form)).toEqual(fill.codes);
        });

        test('already present codes are dropped, others kept', () => {
            addBill(ctx.form, 0, 'SA', '710B');
            addBill(ctx.form, 3, 'CPT4', '99213');
            const fill = { codes: [{ type: 'SA', code: '710B' }, { type: 'CPT4', code: '99999' }] };
            expect(seam.missingCodes(fill, ctx.form)).toEqual([{ type: 'CPT4', code: '99999' }]);
        });

        test('same code under a different code type is still missing', () => {
            addBill(ctx.form, 0, 'CPT4', '710B');
            const fill = { codes: [{ type: 'SA', code: '710B' }] };
            expect(seam.missingCodes(fill, ctx.form)).toEqual([{ type: 'SA', code: '710B' }]);
        });

        test('matching is case sensitive', () => {
            addBill(ctx.form, 0, 'SA', '710b');
            const fill = { codes: [{ type: 'SA', code: '710B' }] };
            expect(seam.missingCodes(fill, ctx.form)).toEqual([{ type: 'SA', code: '710B' }]);
        });

        test('a bill code without a code_type input does not count as present', () => {
            ctx.form.insertAdjacentHTML('beforeend', '<input name="bill[1][code]" value="710B">');
            const fill = { codes: [{ type: 'SA', code: '710B' }] };
            expect(seam.missingCodes(fill, ctx.form)).toHaveLength(1);
        });

        test('items with non-string fields are ignored', () => {
            const fill = { codes: [{ type: 'SA', code: 710 }, { type: null, code: 'X' }, { type: 'SA', code: 'Y' }] };
            expect(seam.missingCodes(fill, ctx.form)).toEqual([{ type: 'SA', code: 'Y' }]);
        });
    });

    describe('applyFill', () => {
        test('S01 sets claim type, care setting and gross, no rows', () => {
            seam.applyFill(S01);
            expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('DAY_SURGERY');
            expect(val(ctx.toolbarEl, '.omnisyn-care-setting')).toBe('DAY_SURGERY');
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('2200');
            expect(lineRows(ctx.toolbarEl)).toHaveLength(0);
        });

        test('S12 sets claim type and extra fields', () => {
            seam.applyFill(S12);
            expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('SOC_OUTPATIENT');
            expect(val(ctx.toolbarEl, '[data-omnisyn-key="referral"]')).toBe('POLYCLINIC');
            expect(val(ctx.toolbarEl, '[data-omnisyn-key="service"]')).toBe('SCAN');
            expect(val(ctx.toolbarEl, '[data-omnisyn-key="scheme"]')).toBe('');
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('580');
        });

        test('S31 builds three oncology rows with their values', () => {
            seam.applyFill(S31);
            expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('ONCOLOGY');
            expect(val(ctx.toolbarEl, '.omnisyn-care-setting')).toBe('OUTPATIENT');
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('60');
            const rows = lineRows(ctx.toolbarEl);
            expect(rows.map((r) => r.querySelector('[data-omnisyn-line="type"]').value))
                .toEqual(['CDL_DRUG', 'CDL_DRUG', 'SERVICE']);
            expect(rows.map((r) => r.querySelector('[data-omnisyn-line="code"]').value))
                .toEqual(['D1', 'D2', 'SV']);
            expect(rows.map((r) => r.querySelector('[data-omnisyn-line="amount"]').value))
                .toEqual(['10', '20', '30']);
            expect(rows.map((r) => r.querySelector('[data-omnisyn-line="drug_code"]').value))
                .toEqual(['DC1', 'DC2', '']);
            expect(rows.map((r) => r.querySelector('[data-omnisyn-line="type"]').id))
                .toEqual(['omnisyn-line-0-type', 'omnisyn-line-1-type', 'omnisyn-line-2-type']);
        });

        test('S10 then S01 replaces the claim type and leaves the scheme and referral empty', () => {
            seam.applyFill(S10);
            expect(val(ctx.toolbarEl, '[data-omnisyn-key="scheme"]')).toBe('CHAS');
            expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('MEDISAVE');
            seam.applyFill(S01);
            expect(val(ctx.toolbarEl, '[data-omnisyn-key="scheme"]')).toBe('');
            expect(val(ctx.toolbarEl, '[data-omnisyn-key="referral"]')).toBe('');
            expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('DAY_SURGERY');
            expect(val(ctx.toolbarEl, '.omnisyn-care-setting')).toBe('DAY_SURGERY');
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('2200');
        });

        test('S31 then S12 clears the previous rows', () => {
            seam.applyFill(S31);
            seam.applyFill(S12);
            expect(lineRows(ctx.toolbarEl)).toHaveLength(0);
        });

        test('selects the first provider option whose trimmed text matches', () => {
            seam.applyFill(S01);
            expect(ctx.form.elements.ProviderID.value).toBe('7');
        });
    });

    describe('selectDemoProvider', () => {
        test('does not override a chosen provider', () => {
            ctx.form.elements.ProviderID.value = '8';
            seam.selectDemoProvider('Dr Tan');
            expect(ctx.form.elements.ProviderID.value).toBe('8');
        });

        test('no match, empty or non-string name leaves it unset', () => {
            seam.selectDemoProvider('Nobody');
            expect(ctx.form.elements.ProviderID.value).toBe('');
            seam.selectDemoProvider('');
            expect(ctx.form.elements.ProviderID.value).toBe('');
            seam.selectDemoProvider(undefined);
            expect(ctx.form.elements.ProviderID.value).toBe('');
        });
    });

    describe('parseFill', () => {
        test('returns the object when valid and null otherwise', () => {
            const mk = (s) => {
                const o = document.createElement('option');
                if (s !== null) {
                    o.setAttribute('data-fill', s);
                }
                return o;
            };
            expect(seam.parseFill(mk('{"id":"A","codes":[]}'))).toEqual({ id: 'A', codes: [] });
            expect(seam.parseFill(mk('{"id":"A"}'))).toBeNull();
            expect(seam.parseFill(mk('not json'))).toBeNull();
            expect(seam.parseFill(mk(null))).toBeNull();
            expect(seam.parseFill(mk('null'))).toBeNull();
        });
    });

    describe('demo flag lifecycle', () => {
        const KEY = 'omnisyn.demoscenario.enc1';

        test('write stores id and timestamp under the prefixed key', () => {
            expect(seam.writeDemoFlag('enc1', 'S12', 1000)).toBe(true);
            expect(JSON.parse(window.sessionStorage.getItem(KEY))).toEqual({ id: 'S12', ts: 1000 });
        });

        test('read returns the id once and removes it', () => {
            seam.writeDemoFlag('enc1', 'S12', 1000);
            expect(seam.readDemoFlag('enc1', 1500)).toBe('S12');
            expect(window.sessionStorage.getItem(KEY)).toBeNull();
            expect(seam.readDemoFlag('enc1', 1500)).toBe('');
        });

        test('TTL is 30000 ms: exactly at the limit is accepted, past it discarded and removed', () => {
            expect(seam.DEMO_FLAG_TTL_MS).toBe(30000);
            seam.writeDemoFlag('enc1', 'S01', 1000);
            expect(seam.readDemoFlag('enc1', 31000)).toBe('S01');
            seam.writeDemoFlag('enc1', 'S01', 1000);
            expect(seam.readDemoFlag('enc1', 31001)).toBe('');
            expect(window.sessionStorage.getItem(KEY)).toBeNull();
        });

        test('a timestamp in the future is rejected', () => {
            seam.writeDemoFlag('enc1', 'S01', 5000);
            expect(seam.readDemoFlag('enc1', 4999)).toBe('');
        });

        test('malformed flags are discarded', () => {
            window.sessionStorage.setItem(KEY, '{"id":"S01"}');
            expect(seam.readDemoFlag('enc1', 10)).toBe('');
            window.sessionStorage.setItem(KEY, '{"id":5,"ts":1}');
            expect(seam.readDemoFlag('enc1', 10)).toBe('');
            window.sessionStorage.setItem(KEY, 'garbage');
            expect(seam.readDemoFlag('enc1', 10)).toBe('');
        });

        test('an empty key writes nothing and reads empty', () => {
            expect(seam.writeDemoFlag('', 'S01', 1)).toBe(false);
            expect(window.sessionStorage.length).toBe(0);
            expect(seam.readDemoFlag('', 1)).toBe('');
        });

        test('removeDemoFlag deletes the entry', () => {
            seam.writeDemoFlag('enc1', 'S01', 1);
            seam.removeDemoFlag('enc1');
            expect(window.sessionStorage.getItem(KEY)).toBeNull();
        });

        test('write reports false when storage throws', () => {
            const spy = jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
                throw new Error('full');
            });
            expect(seam.writeDemoFlag('enc1', 'S01', 1)).toBe(false);
            spy.mockRestore();
        });

        test('applyPendingDemo fills from a fresh flag and only once', () => {
            addScenario(ctx.toolbarEl, S12);
            seam.writeDemoFlag('enc1', 'S12', Date.now());
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('SOC_OUTPATIENT');
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('580');
            ctx.toolbarEl.querySelector('.omnisyn-gross').value = 'edited';
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('edited');
        });

        test('applyPendingDemo ignores a stale flag', () => {
            addScenario(ctx.toolbarEl, S12);
            seam.writeDemoFlag('enc1', 'S12', Date.now() - 31000);
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
        });
    });

    describe('onDemoChange', () => {
        function choose(id) {
            const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
            select.value = id;
            seam.onDemoChange();
            return select;
        }

        test('missing lines: asks the add-lines text, sets newcodes, flags and submits', () => {
            addScenario(ctx.toolbarEl, S01);
            const select = choose('S01');
            expect(window.confirm).toHaveBeenCalledTimes(1);
            expect(window.confirm).toHaveBeenCalledWith('ADD_LINES');
            expect(ctx.form.elements.newcodes.value).toBe('SA|710B|');
            expect(ctx.form.submit).toHaveBeenCalledTimes(1);
            expect(window.top.restoreSession).toHaveBeenCalledTimes(1);
            expect(JSON.parse(window.sessionStorage.getItem('omnisyn.demoscenario.enc1')).id).toBe('S01');
            expect(select.value).toBe('S01');
            // The fill waits for the reload.
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
        });

        test('several missing codes are joined by tilde', () => {
            addScenario(ctx.toolbarEl, { id: 'M', codes: [{ type: 'SA', code: 'A' }, { type: 'CPT4', code: 'B' }] });
            choose('M');
            expect(ctx.form.elements.newcodes.value).toBe('SA|A|~CPT4|B|');
        });

        test('all lines present: asks the fill-only text, fills now, no submit, select reset', () => {
            addBill(ctx.form, 0, 'SA', '710B');
            addScenario(ctx.toolbarEl, S01);
            const select = choose('S01');
            expect(window.confirm).toHaveBeenCalledWith('FILL_ONLY');
            expect(val(ctx.toolbarEl, '#omnisyn-claim-type')).toBe('DAY_SURGERY');
            expect(val(ctx.toolbarEl, '#omnisyn-care-setting')).toBe('DAY_SURGERY');
            expect(val(ctx.toolbarEl, '#omnisyn-gross')).toBe('2200');
            expect(ctx.form.submit).not.toHaveBeenCalled();
            expect(ctx.form.elements.newcodes.value).toBe('');
            expect(window.sessionStorage.length).toBe(0);
            expect(select.value).toBe('');
        });

        test('cancel resets the select and adds nothing', () => {
            window.confirm = jest.fn(() => false);
            addScenario(ctx.toolbarEl, S01);
            const select = choose('S01');
            expect(select.value).toBe('');
            expect(ctx.form.elements.newcodes.value).toBe('');
            expect(ctx.form.submit).not.toHaveBeenCalled();
            expect(window.sessionStorage.length).toBe(0);
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
        });

        test('placeholder clears the toolbar but keeps bill lines and does not confirm', () => {
            addBill(ctx.form, 0, 'SA', '710B');
            seam.applyFill(S12);
            choose('');
            expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('');
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
            expect(val(ctx.toolbarEl, '[data-omnisyn-key="referral"]')).toBe('');
            expect(ctx.form.elements['bill[0][code]'].value).toBe('710B');
            expect(window.confirm).not.toHaveBeenCalled();
        });

        test('an option with an unparseable fill resets the select without confirming', () => {
            const opt = document.createElement('option');
            opt.value = 'BAD';
            opt.setAttribute('data-fill', 'nope');
            ctx.toolbarEl.querySelector('.omnisyn-demo-scenario').appendChild(opt);
            const select = choose('BAD');
            expect(select.value).toBe('');
            expect(window.confirm).not.toHaveBeenCalled();
            expect(ctx.form.submit).not.toHaveBeenCalled();
        });

        test('the flag is dropped when the submit did not navigate within DEMO_CLEANUP_MS', () => {
            jest.useFakeTimers();
            addScenario(ctx.toolbarEl, S01);
            choose('S01');
            expect(window.sessionStorage.getItem('omnisyn.demoscenario.enc1')).not.toBeNull();
            jest.advanceTimersByTime(seam.DEMO_CLEANUP_MS - 1);
            expect(window.sessionStorage.getItem('omnisyn.demoscenario.enc1')).not.toBeNull();
            jest.advanceTimersByTime(1);
            expect(window.sessionStorage.getItem('omnisyn.demoscenario.enc1')).toBeNull();
        });

        test('storage throws: nothing is filled before the submit, window.name carries the flag and the reload fills', () => {
            const spy = jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
                throw new Error('blocked');
            });
            addScenario(ctx.toolbarEl, S01);
            window.name = 'my-tab';
            choose('S01');
            spy.mockRestore();
            expect(window.confirm).toHaveBeenCalledWith('ADD_LINES');
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
            expect(val(ctx.toolbarEl, '.omnisyn-care-setting')).toBe('');
            expect(ctx.form.submit).toHaveBeenCalledTimes(1);
            expect(ctx.form.elements.newcodes.value).toBe('SA|710B|');
            expect(window.name.indexOf('omnisyn.demoscenario:enc1|')).toBe(0);
            expect(window.sessionStorage.length).toBe(0);
            // The reload: the carrier is read, the fill applied, and the tab's own name is back.
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-care-setting')).toBe('DAY_SURGERY');
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('2200');
            expect(window.name).toBe('my-tab');
            // Read once.
            ctx.toolbarEl.querySelector('.omnisyn-gross').value = 'edited';
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('edited');
        });

        test('no carrier (empty encounter key): nostore text, nothing filled, lines still added by submit', () => {
            seam.setState({ form: ctx.form, toolbarEl: ctx.toolbarEl, encounterKey: '' });
            addScenario(ctx.toolbarEl, S01);
            window.name = 'my-tab';
            choose('S01');
            expect(window.confirm).toHaveBeenCalledTimes(1);
            expect(window.confirm).toHaveBeenCalledWith('NOSTORE');
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
            expect(ctx.form.submit).toHaveBeenCalledTimes(1);
            expect(ctx.form.elements.newcodes.value).toBe('SA|710B|');
            expect(window.name).toBe('my-tab');
            expect(window.sessionStorage.length).toBe(0);
        });

        test('all lines present never uses the nostore text even without a key', () => {
            seam.setState({ form: ctx.form, toolbarEl: ctx.toolbarEl, encounterKey: '' });
            addBill(ctx.form, 0, 'SA', '710B');
            addScenario(ctx.toolbarEl, S01);
            choose('S01');
            expect(window.confirm).toHaveBeenCalledWith('FILL_ONLY');
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('2200');
            expect(ctx.form.submit).not.toHaveBeenCalled();
        });
    });

    describe('window.name fallback carrier', () => {
        const PREFIX = 'omnisyn.demoscenario:enc1|';

        test('write returns true and stores a namespaced per-encounter carrier', () => {
            expect(seam.writeDemoFlagFallback('enc1', 'S12', 1000)).toBe(true);
            expect(window.name.indexOf(PREFIX)).toBe(0);
            expect(seam.writeDemoFlagFallback('', 'S12', 1000)).toBe(false);
        });

        test('read returns the id once and restores an unrelated window.name', () => {
            window.name = 'unrelated';
            seam.writeDemoFlagFallback('enc1', 'S12', 1000);
            expect(seam.readDemoFlagFallback('enc1', 1500)).toBe('S12');
            expect(window.name).toBe('unrelated');
            expect(seam.readDemoFlagFallback('enc1', 1500)).toBe('');
            expect(window.name).toBe('unrelated');
        });

        test('read with an empty key or a plain window.name returns empty and leaves the name', () => {
            window.name = 'plain';
            expect(seam.readDemoFlagFallback('enc1', 1)).toBe('');
            expect(seam.readDemoFlagFallback('', 1)).toBe('');
            expect(window.name).toBe('plain');
        });

        test('TTL is 30000 ms: at the limit accepted, one past discarded, name restored both times', () => {
            window.name = 'orig';
            seam.writeDemoFlagFallback('enc1', 'S01', 1000);
            expect(seam.readDemoFlagFallback('enc1', 31000)).toBe('S01');
            expect(window.name).toBe('orig');
            seam.writeDemoFlagFallback('enc1', 'S01', 1000);
            expect(seam.readDemoFlagFallback('enc1', 31001)).toBe('');
            expect(window.name).toBe('orig');
        });

        test('a timestamp in the future is rejected and the name restored', () => {
            window.name = 'orig';
            seam.writeDemoFlagFallback('enc1', 'S01', 5000);
            expect(seam.readDemoFlagFallback('enc1', 4999)).toBe('');
            expect(window.name).toBe('orig');
        });

        test('malformed payloads are rejected and the name restored', () => {
            const bad = [
                '{"p":{"id":"S01"},"prev":"orig"}',
                '{"p":{"id":5,"ts":1},"prev":"orig"}',
                '{"prev":"orig"}',
                'garbage',
                'null'
            ];
            bad.forEach((body) => {
                window.name = PREFIX + body;
                expect(seam.readDemoFlagFallback('enc1', 10)).toBe('');
                expect(window.name).toBe(body.indexOf('"prev"') >= 0 ? 'orig' : '');
            });
        });

        test('a stray carrier of another encounter is overwritten, not preserved as the previous name', () => {
            seam.writeDemoFlagFallback('enc9', 'S10', 1000);
            seam.writeDemoFlagFallback('enc1', 'S12', 2000);
            expect(window.name.indexOf(PREFIX)).toBe(0);
            expect(seam.readDemoFlagFallback('enc9', 2500)).toBe('');
            expect(seam.readDemoFlagFallback('enc1', 2500)).toBe('S12');
            expect(window.name).toBe('');
        });

        test('writing twice for the same encounter keeps the original previous name', () => {
            window.name = 'orig';
            seam.writeDemoFlagFallback('enc1', 'S10', 1000);
            seam.writeDemoFlagFallback('enc1', 'S12', 2000);
            expect(seam.readDemoFlagFallback('enc1', 2500)).toBe('S12');
            expect(window.name).toBe('orig');
        });

        test('removeDemoFlag restores window.name and ignores a name that is not ours', () => {
            window.name = 'orig';
            seam.writeDemoFlagFallback('enc1', 'S01', 1);
            seam.removeDemoFlag('enc1');
            expect(window.name).toBe('orig');
            seam.removeDemoFlag('enc1');
            expect(window.name).toBe('orig');
        });

        test('applyPendingDemo ignores a stale carrier but still restores the name', () => {
            addScenario(ctx.toolbarEl, S12);
            window.name = 'orig';
            seam.writeDemoFlagFallback('enc1', 'S12', Date.now() - 31000);
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
            expect(window.name).toBe('orig');
        });

        test('canStoreDemoFlag is true with working storage and leaves no trace', () => {
            expect(seam.canStoreDemoFlag('enc1')).toBe(true);
            expect(window.sessionStorage.length).toBe(0);
        });

        test('canStoreDemoFlag falls back to window.name when storage throws', () => {
            const spy = jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
                throw new Error('blocked');
            });
            window.name = 'keep';
            expect(seam.canStoreDemoFlag('enc1')).toBe(true);
            expect(window.name).toBe('keep');
            spy.mockRestore();
        });

        test('canStoreDemoFlag is false for an empty key', () => {
            expect(seam.canStoreDemoFlag('')).toBe(false);
        });

        test('canStoreDemoFlag is false when storage and window.name both fail', () => {
            const spy = jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
                throw new Error('blocked');
            });
            Object.defineProperty(window, 'name', {
                configurable: true,
                get: () => 'fixed',
                set: () => { throw new Error('blocked'); }
            });
            try {
                expect(seam.canStoreDemoFlag('enc1')).toBe(false);
            } finally {
                delete window.name;
                spy.mockRestore();
            }
        });
    });

    describe('early consumption at load (consumePendingDemo)', () => {
        const KEY = 'omnisyn.demoscenario.enc1';

        test('sessionStorage entry is returned keyed by encounter, kept at load, removed by its own read', () => {
            window.sessionStorage.setItem(KEY, JSON.stringify({ id: 'S12', ts: 1000 }));
            expect(seam.consumePendingDemo(1500)).toEqual({ enc1: 'S12' });
            expect(JSON.parse(window.sessionStorage.getItem(KEY))).toEqual({ id: 'S12', ts: 1000 });
            expect(seam.consumePendingDemo(1600)).toEqual({ enc1: 'S12' });
            expect(seam.readDemoFlag('enc1', 1700)).toBe('S12');
            expect(window.sessionStorage.getItem(KEY)).toBeNull();
            expect(seam.consumePendingDemo(1800)).toEqual({});
            expect(seam.readDemoFlag('enc1', 1800)).toBe('');
        });

        test('tagged window.name is returned and window.name restored immediately', () => {
            window.name = 'orig';
            seam.writeDemoFlagFallback('enc1', 'S10', 1000);
            expect(seam.consumePendingDemo(1500)).toEqual({ enc1: 'S10' });
            expect(window.name).toBe('orig');
            expect(seam.consumePendingDemo(1600)).toEqual({});
        });

        test('sessionStorage wins when both carriers hold an id; window.name is still restored', () => {
            window.name = 'orig';
            seam.writeDemoFlagFallback('enc1', 'S10', 1000);
            window.sessionStorage.setItem(KEY, JSON.stringify({ id: 'S12', ts: 1000 }));
            expect(seam.consumePendingDemo(1500)).toEqual({ enc1: 'S12' });
            expect(window.name).toBe('orig');
        });

        test('TTL boundary: 30000 ms accepted, 30001 yields nothing, name restored both times', () => {
            window.name = 'orig';
            seam.writeDemoFlagFallback('enc1', 'S01', 1000);
            expect(seam.consumePendingDemo(31000)).toEqual({ enc1: 'S01' });
            expect(window.name).toBe('orig');
            seam.writeDemoFlagFallback('enc1', 'S01', 1000);
            expect(seam.consumePendingDemo(31001)).toEqual({});
            expect(window.name).toBe('orig');
        });

        test('stale window.name yields nothing and restores window.name', () => {
            window.name = 'orig';
            seam.writeDemoFlagFallback('enc1', 'S01', 1000);
            expect(seam.consumePendingDemo(100000)).toEqual({});
            expect(window.name).toBe('orig');
        });

        test('future window.name yields nothing and restores window.name', () => {
            window.name = 'orig';
            seam.writeDemoFlagFallback('enc1', 'S01', 5000);
            expect(seam.consumePendingDemo(4999)).toEqual({});
            expect(window.name).toBe('orig');
        });

        test('malformed window.name payload yields nothing and restores the previous name', () => {
            window.name = 'omnisyn.demoscenario:enc1|{"p":{"id":5,"ts":1},"prev":"orig"}';
            expect(seam.consumePendingDemo(10)).toEqual({});
            expect(window.name).toBe('orig');
            window.name = 'omnisyn.demoscenario:enc1|garbage';
            expect(seam.consumePendingDemo(10)).toEqual({});
            expect(window.name).toBe('');
        });

        test('stale and malformed sessionStorage entries yield nothing and are pruned; a future one stays', () => {
            window.sessionStorage.setItem('omnisyn.demoscenario.a', JSON.stringify({ id: 'S01', ts: 1000 }));
            window.sessionStorage.setItem('omnisyn.demoscenario.b', JSON.stringify({ id: 'S01', ts: 90000 }));
            window.sessionStorage.setItem('omnisyn.demoscenario.c', 'not json');
            window.sessionStorage.setItem('omnisyn.demoscenario.d', JSON.stringify({ id: 7, ts: 50000 }));
            expect(seam.consumePendingDemo(50000)).toEqual({});
            ['a', 'c', 'd'].forEach((k) => {
                expect(window.sessionStorage.getItem('omnisyn.demoscenario.' + k)).toBeNull();
            });
            expect(JSON.parse(window.sessionStorage.getItem('omnisyn.demoscenario.b'))).toEqual({ id: 'S01', ts: 90000 });
        });

        test('two encounters: a frame for enc1 consumes only enc1; enc2 survives for its own frame', () => {
            addScenario(ctx.toolbarEl, S12);
            const now = Date.now();
            window.sessionStorage.setItem('omnisyn.demoscenario.enc1', JSON.stringify({ id: 'S12', ts: now }));
            window.sessionStorage.setItem('omnisyn.demoscenario.enc2', JSON.stringify({ id: 'S10', ts: now }));
            expect(seam.consumePendingDemo(now)).toEqual({ enc1: 'S12', enc2: 'S10' });
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('580');
            expect(window.sessionStorage.getItem('omnisyn.demoscenario.enc1')).toBeNull();
            expect(JSON.parse(window.sessionStorage.getItem('omnisyn.demoscenario.enc2')).id).toBe('S10');

            // A later frame for enc2, still within the TTL.
            ctx = build();
            seam.setState({ form: ctx.form, toolbarEl: ctx.toolbarEl, encounterKey: 'enc2' });
            addScenario(ctx.toolbarEl, S10);
            expect(seam.consumePendingDemo(Date.now())).toEqual({ enc2: 'S10' });
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('MEDISAVE');
            expect(window.sessionStorage.getItem('omnisyn.demoscenario.enc2')).toBeNull();
        });

        describe('peekDemoFlag', () => {
            test('returns the id without removing the entry', () => {
                seam.writeDemoFlag('enc1', 'S12', 1000);
                expect(seam.peekDemoFlag('enc1', 1500)).toBe('S12');
                expect(seam.peekDemoFlag('enc1', 1500)).toBe('S12');
                expect(JSON.parse(window.sessionStorage.getItem(KEY))).toEqual({ id: 'S12', ts: 1000 });
            });

            test('TTL boundary: 30000 ms accepted, past it returns empty and prunes', () => {
                seam.writeDemoFlag('enc1', 'S01', 1000);
                expect(seam.peekDemoFlag('enc1', 31000)).toBe('S01');
                expect(window.sessionStorage.getItem(KEY)).not.toBeNull();
                expect(seam.peekDemoFlag('enc1', 31001)).toBe('');
                expect(window.sessionStorage.getItem(KEY)).toBeNull();
            });

            test('malformed entries return empty and are pruned', () => {
                ['{"id":"S01"}', '{"id":5,"ts":1}', 'garbage'].forEach((raw) => {
                    window.sessionStorage.setItem(KEY, raw);
                    expect(seam.peekDemoFlag('enc1', 10)).toBe('');
                    expect(window.sessionStorage.getItem(KEY)).toBeNull();
                });
            });

            test('a future entry is rejected but kept', () => {
                seam.writeDemoFlag('enc1', 'S01', 5000);
                expect(seam.peekDemoFlag('enc1', 4999)).toBe('');
                expect(JSON.parse(window.sessionStorage.getItem(KEY))).toEqual({ id: 'S01', ts: 5000 });
            });

            test('a missing entry returns empty', () => {
                expect(seam.peekDemoFlag('enc1', 10)).toBe('');
            });
        });

        test('a window.name with an invalid key is ignored and left alone', () => {
            window.name = 'omnisyn.demoscenario:bad key!|{"p":{"id":"S01","ts":1},"prev":"x"}';
            const before = window.name;
            expect(seam.consumePendingDemo(10)).toEqual({});
            expect(window.name).toBe(before);
        });

        test('a plain window.name is untouched', () => {
            window.name = 'plain';
            expect(seam.consumePendingDemo(10)).toEqual({});
            expect(window.name).toBe('plain');
        });

        test('applyPendingDemo uses the id consumed earlier when the encounter key matches', () => {
            addScenario(ctx.toolbarEl, S12);
            window.name = 'orig';
            seam.writeDemoFlagFallback('enc1', 'S12', Date.now());
            seam.consumePendingDemo(Date.now());
            expect(window.name).toBe('orig');
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('SOC_OUTPATIENT');
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('580');
        });

        test('applyPendingDemo applies nothing when the consumed key differs from the encounter key', () => {
            addScenario(ctx.toolbarEl, S12);
            window.sessionStorage.setItem('omnisyn.demoscenario.other', JSON.stringify({ id: 'S12', ts: Date.now() }));
            expect(seam.consumePendingDemo(Date.now())).toEqual({ other: 'S12' });
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-claim-type')).toBe('');
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
        });

        test('the in-memory id is used once: a second applyPendingDemo fills nothing', () => {
            addScenario(ctx.toolbarEl, S12);
            window.sessionStorage.setItem(KEY, JSON.stringify({ id: 'S12', ts: Date.now() }));
            seam.consumePendingDemo(Date.now());
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('580');
            ctx = build();
            addScenario(ctx.toolbarEl, S12);
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
        });

        test('a stale consumed id is not applied', () => {
            addScenario(ctx.toolbarEl, S12);
            window.sessionStorage.setItem(KEY, JSON.stringify({ id: 'S12', ts: Date.now() - 31000 }));
            expect(seam.consumePendingDemo(Date.now())).toEqual({});
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
        });
    });

    describe('scenario data from the module data file fills all three toolbar fields', () => {
        const fs = require('fs');
        const path = require('path');
        const dataFile = path.join(
            __dirname, '../../interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json'
        );
        const scenarios = JSON.parse(fs.readFileSync(dataFile, 'utf8')).scenarios;

        function fillOf(id) {
            const s = scenarios.find((row) => row.id === id);
            expect(s).toBeDefined();
            return {
                id: s.id,
                codes: s.codes,
                claimType: s.panel.claimType || '',
                careSetting: s.panel.careSetting || '',
                gross: s.panel.gross || '',
                extra: s.extra || {},
                lines: s.oncologyLines || [],
                provider: ''
            };
        }

        function sheetWith(fill) {
            fill.codes.forEach((c, i) => addBill(ctx.form, i, c.type, c.code));
        }

        test.each(['S01', 'S31'])('%s in place: all codes on the sheet, confirming fills the three fields', (id) => {
            const fill = fillOf(id);
            expect(fill.claimType).not.toBe('');
            expect(fill.careSetting).not.toBe('');
            expect(fill.gross).not.toBe('');
            sheetWith(fill);
            addScenario(ctx.toolbarEl, fill);
            const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
            select.value = id;
            seam.onDemoChange();
            expect(ctx.form.submit).not.toHaveBeenCalled();
            expect(val(ctx.toolbarEl, '#omnisyn-claim-type')).toBe(fill.claimType);
            expect(val(ctx.toolbarEl, '#omnisyn-care-setting')).toBe(fill.careSetting);
            expect(val(ctx.toolbarEl, '#omnisyn-gross')).toBe(fill.gross);
        });

        test.each(['S01', 'S31'])('%s reload path: a fresh flag fills the three fields', (id) => {
            const fill = fillOf(id);
            addScenario(ctx.toolbarEl, fill);
            seam.writeDemoFlag('enc1', id, Date.now());
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '#omnisyn-claim-type')).toBe(fill.claimType);
            expect(val(ctx.toolbarEl, '#omnisyn-care-setting')).toBe(fill.careSetting);
            expect(val(ctx.toolbarEl, '#omnisyn-gross')).toBe(fill.gross);
        });

        test('S31 builds its three oncology rows and gross 3500 on both paths', () => {
            const fill = fillOf('S31');
            expect(fill.gross).toBe('3500');
            expect(fill.lines).toHaveLength(3);
            seam.applyFill(fill);
            expect(lineRows(ctx.toolbarEl).map((r) => r.querySelector('[data-omnisyn-line="amount"]').value))
                .toEqual(fill.lines.map((l) => l.amount));
            expect(val(ctx.toolbarEl, '#omnisyn-gross')).toBe('3500');
            ctx = build();
            addScenario(ctx.toolbarEl, fill);
            seam.writeDemoFlag('enc1', 'S31', Date.now());
            seam.applyPendingDemo();
            expect(lineRows(ctx.toolbarEl)).toHaveLength(3);
            expect(val(ctx.toolbarEl, '#omnisyn-gross')).toBe('3500');
        });

        // S18 is the only scenario that keeps its claim type empty: on the real OmniSyn engine a claim type
        // changes its answer from STATUTORY_OVERRIDE to ADVISORY.
        const BLANK_CLAIM_TYPE = ['S18'];

        test('S18 is the only scenario with an empty claim type', () => {
            const blank = scenarios.filter((s) => !s.panel.claimType).map((s) => s.id);
            expect(blank).toEqual(BLANK_CLAIM_TYPE);
        });

        test('every scenario in the data file fills a non-empty claim type (except S18), care setting and gross', () => {
            scenarios.forEach((s) => {
                ctx = build();
                const fill = fillOf(s.id);
                const claim = ctx.toolbarEl.querySelector('#omnisyn-claim-type');
                const care = ctx.toolbarEl.querySelector('#omnisyn-care-setting');
                [claim, care].forEach((sel, i) => {
                    const v = i === 0 ? fill.claimType : fill.careSetting;
                    if (!Array.from(sel.options).some((o) => o.value === v)) {
                        sel.insertAdjacentHTML('beforeend', '<option value="' + v + '">' + v + '</option>');
                    }
                });
                seam.applyFill(fill);
                if (BLANK_CLAIM_TYPE.includes(s.id)) {
                    expect(claim.value).toBe('');
                } else {
                    expect(claim.value).toBe(s.panel.claimType);
                    expect(s.panel.claimType).not.toBe('');
                }
                expect(care.value).toBe(s.panel.careSetting);
                expect(val(ctx.toolbarEl, '#omnisyn-gross')).toBe(s.panel.gross);
                expect(s.panel.gross).not.toBe('');
            });
        });
    });

    describe('cleanup timer after form.submit()', () => {
        const KEY = 'omnisyn.demoscenario.enc1';

        function submitMissing() {
            jest.useFakeTimers();
            addScenario(ctx.toolbarEl, S01);
            const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
            select.value = 'S01';
            seam.onDemoChange();
            expect(ctx.form.submit).toHaveBeenCalledTimes(1);
            expect(JSON.parse(window.sessionStorage.getItem(KEY)).id).toBe('S01');
        }

        test('without navigation the flag is removed after DEMO_CLEANUP_MS, not before', () => {
            submitMissing();
            jest.advanceTimersByTime(seam.DEMO_CLEANUP_MS - 1);
            expect(window.sessionStorage.getItem(KEY)).not.toBeNull();
            jest.advanceTimersByTime(1);
            expect(window.sessionStorage.getItem(KEY)).toBeNull();
        });

        test('without navigation the window.name carrier is removed after DEMO_CLEANUP_MS and the name restored', () => {
            jest.useFakeTimers();
            addScenario(ctx.toolbarEl, S01);
            const spy = jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
                throw new Error('blocked');
            });
            window.name = 'orig';
            try {
                const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
                select.value = 'S01';
                seam.onDemoChange();
                expect(window.name.indexOf('omnisyn.demoscenario:enc1|')).toBe(0);
                jest.advanceTimersByTime(seam.DEMO_CLEANUP_MS - 1);
                expect(window.name.indexOf('omnisyn.demoscenario:enc1|')).toBe(0);
                jest.advanceTimersByTime(1);
                expect(window.name).toBe('orig');
            } finally {
                spy.mockRestore();
            }
        });

        test('pagehide cancels the timer: the flag survives past the cleanup delay', () => {
            submitMissing();
            window.dispatchEvent(new Event('pagehide'));
            jest.advanceTimersByTime(60000);
            expect(JSON.parse(window.sessionStorage.getItem(KEY)).id).toBe('S01');
        });

        test('beforeunload does not cancel the timer: a declined prompt leaves no flag at DEMO_CLEANUP_MS', () => {
            submitMissing();
            window.dispatchEvent(new Event('beforeunload'));
            jest.advanceTimersByTime(seam.DEMO_CLEANUP_MS - 1);
            expect(window.sessionStorage.getItem(KEY)).not.toBeNull();
            jest.advanceTimersByTime(1);
            expect(window.sessionStorage.getItem(KEY)).toBeNull();
        });

        test('a window.name carrier also survives after pagehide', () => {
            jest.useFakeTimers();
            addScenario(ctx.toolbarEl, S01);
            const spy = jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
                throw new Error('blocked');
            });
            try {
                const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
                select.value = 'S01';
                seam.onDemoChange();
                window.dispatchEvent(new Event('pagehide'));
                jest.advanceTimersByTime(60000);
                expect(window.name.indexOf('omnisyn.demoscenario:enc1|')).toBe(0);
            } finally {
                spy.mockRestore();
            }
        });

        test('a throwing submit removes the flag, cancels the timer and rethrows', () => {
            jest.useFakeTimers();
            addScenario(ctx.toolbarEl, S01);
            ctx.form.submit = jest.fn(() => {
                throw new Error('submit failed');
            });
            const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
            select.value = 'S01';
            expect(() => seam.onDemoChange()).toThrow('submit failed');
            expect(window.sessionStorage.getItem(KEY)).toBeNull();
            expect(jest.getTimerCount()).toBe(0);
        });
    });

    describe('pagehide refresh and TTL', () => {
        const KEY = 'omnisyn.demoscenario.enc1';

        test('the cleanup delay is 120 s and longer than the TTL', () => {
            expect(seam.DEMO_CLEANUP_MS).toBe(120000);
            expect(seam.DEMO_CLEANUP_MS).toBeGreaterThan(seam.DEMO_FLAG_TTL_MS);
        });

        test('sessionStorage: pagehide rewrites ts, a 45 s slow submit still fills after reload', () => {
            jest.useFakeTimers();
            addScenario(ctx.toolbarEl, S01);
            const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
            select.value = 'S01';
            seam.onDemoChange();
            const written = JSON.parse(window.sessionStorage.getItem(KEY)).ts;
            jest.advanceTimersByTime(45000);
            window.dispatchEvent(new Event('pagehide'));
            const refreshed = JSON.parse(window.sessionStorage.getItem(KEY));
            expect(refreshed.id).toBe('S01');
            expect(refreshed.ts).toBe(written + 45000);
            jest.advanceTimersByTime(5000);
            expect(jest.getTimerCount()).toBe(0);
            expect(seam.consumePendingDemo(Date.now())).toEqual({ enc1: 'S01' });
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('2200');
            expect(val(ctx.toolbarEl, '.omnisyn-care-setting')).toBe('DAY_SURGERY');
            expect(window.sessionStorage.getItem(KEY)).toBeNull();
        });

        test('window.name carrier: pagehide rewrites ts, a 45 s slow submit still fills after reload', () => {
            jest.useFakeTimers();
            addScenario(ctx.toolbarEl, S01);
            const spy = jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
                throw new Error('blocked');
            });
            window.name = 'orig';
            try {
                const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
                select.value = 'S01';
                seam.onDemoChange();
                jest.advanceTimersByTime(45000);
                window.dispatchEvent(new Event('pagehide'));
                jest.advanceTimersByTime(5000);
                expect(window.name.indexOf('omnisyn.demoscenario:enc1|')).toBe(0);
                expect(seam.consumePendingDemo(Date.now())).toEqual({ enc1: 'S01' });
                expect(window.name).toBe('orig');
                seam.applyPendingDemo();
                expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('2200');
            } finally {
                spy.mockRestore();
            }
        });

        test('sessionStorage: a flag never refreshed (aborted submit) older than 30 s does not fill', () => {
            jest.useFakeTimers();
            addScenario(ctx.toolbarEl, S01);
            const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
            select.value = 'S01';
            seam.onDemoChange();
            jest.advanceTimersByTime(45000);
            expect(window.sessionStorage.getItem(KEY)).not.toBeNull();
            expect(seam.consumePendingDemo(Date.now())).toEqual({});
            seam.applyPendingDemo();
            expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
            expect(window.sessionStorage.getItem(KEY)).toBeNull();
        });

        test('window.name carrier: a flag never refreshed older than 30 s does not fill', () => {
            jest.useFakeTimers();
            addScenario(ctx.toolbarEl, S01);
            const spy = jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
                throw new Error('blocked');
            });
            window.name = 'orig';
            try {
                const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
                select.value = 'S01';
                seam.onDemoChange();
                jest.advanceTimersByTime(45000);
                expect(seam.consumePendingDemo(Date.now())).toEqual({});
                expect(window.name).toBe('orig');
                seam.applyPendingDemo();
                expect(val(ctx.toolbarEl, '.omnisyn-gross')).toBe('');
            } finally {
                spy.mockRestore();
            }
        });
    });

    describe('single cleanup handle, pagehide persisted and pageshow', () => {
        const KEY = 'omnisyn.demoscenario.enc1';
        const NAME_TAG = 'omnisyn.demoscenario:enc1|';

        function confirmSelection() {
            addScenario(ctx.toolbarEl, S01);
            const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
            select.value = 'S01';
            seam.onDemoChange();
        }

        function pageEvent(type, persisted) {
            const event = new Event(type);
            event.persisted = persisted;
            return event;
        }

        beforeEach(() => {
            // Earlier suites arm handles without cancelling them.
            seam.cancelDemoCleanup();
        });
        afterEach(() => {
            seam.cancelDemoCleanup();
        });

        test('a confirmed selection keeps one handle marked submitted with two timers: lock release at 30 s, flag cleanup at 120 s', () => {
            jest.useFakeTimers();
            expect(seam.getDemoCleanup()).toBeNull();
            confirmSelection();
            const handle = seam.getDemoCleanup();
            expect(handle).not.toBeNull();
            expect(handle.submitted).toBe(true);
            expect(jest.getTimerCount()).toBe(2);
            jest.advanceTimersByTime(seam.LOCK_RELEASE_MS - 1);
            expect(jest.getTimerCount()).toBe(2);
            jest.advanceTimersByTime(1);
            // The lock timer fired; the cleanup timer and the flag remain.
            expect(jest.getTimerCount()).toBe(1);
            expect(JSON.parse(window.sessionStorage.getItem(KEY)).id).toBe('S01');
            expect(seam.getDemoCleanup()).toBe(handle);
            jest.advanceTimersByTime(seam.DEMO_CLEANUP_MS - seam.LOCK_RELEASE_MS);
            expect(window.sessionStorage.getItem(KEY)).toBeNull();
            expect(seam.getDemoCleanup()).toBeNull();
            expect(jest.getTimerCount()).toBe(0);
        });

        test('cancelDemoCleanup nulls the handle, resets submitted, clears the timer and detaches listeners', () => {
            jest.useFakeTimers();
            confirmSelection();
            const handle = seam.getDemoCleanup();
            seam.cancelDemoCleanup();
            expect(seam.getDemoCleanup()).toBeNull();
            expect(handle.submitted).toBe(false);
            expect(jest.getTimerCount()).toBe(0);
            const written = JSON.parse(window.sessionStorage.getItem(KEY)).ts;
            jest.advanceTimersByTime(10000);
            window.dispatchEvent(pageEvent('pagehide', false));
            expect(JSON.parse(window.sessionStorage.getItem(KEY)).ts).toBe(written);
            window.dispatchEvent(pageEvent('pageshow', true));
            expect(JSON.parse(window.sessionStorage.getItem(KEY)).id).toBe('S01');
            expect(() => seam.cancelDemoCleanup()).not.toThrow();
        });

        test('the timer callback clears the handle and removes the flag', () => {
            jest.useFakeTimers();
            confirmSelection();
            jest.advanceTimersByTime(seam.DEMO_CLEANUP_MS);
            expect(seam.getDemoCleanup()).toBeNull();
            expect(window.sessionStorage.getItem(KEY)).toBeNull();
            expect(jest.getTimerCount()).toBe(0);
        });

        test('a throwing submit clears the handle', () => {
            jest.useFakeTimers();
            ctx.form.submit = jest.fn(() => {
                throw new Error('submit failed');
            });
            expect(() => confirmSelection()).toThrow('submit failed');
            expect(seam.getDemoCleanup()).toBeNull();
            expect(window.sessionStorage.getItem(KEY)).toBeNull();
        });

        test('pagehide after submit refreshes ts, clears the handle and leaves no timer', () => {
            jest.useFakeTimers();
            confirmSelection();
            const written = JSON.parse(window.sessionStorage.getItem(KEY)).ts;
            jest.advanceTimersByTime(20000);
            window.dispatchEvent(pageEvent('pagehide', false));
            expect(JSON.parse(window.sessionStorage.getItem(KEY)).ts).toBe(written + 20000);
            expect(seam.getDemoCleanup()).toBeNull();
            expect(jest.getTimerCount()).toBe(0);
        });

        test('pagehide with persisted:true leaves the stored ts unchanged and keeps the handle armed with both timers', () => {
            jest.useFakeTimers();
            confirmSelection();
            const written = JSON.parse(window.sessionStorage.getItem(KEY)).ts;
            jest.advanceTimersByTime(20000);
            window.dispatchEvent(pageEvent('pagehide', true));
            expect(JSON.parse(window.sessionStorage.getItem(KEY)).ts).toBe(written);
            expect(seam.getDemoCleanup()).not.toBeNull();
            // t=20 s: the lock timer (30 s) and the cleanup timer (120 s) are both still pending.
            expect(jest.getTimerCount()).toBe(2);
        });

        test('pagehide before the submitted marker leaves the stored ts unchanged', () => {
            jest.useFakeTimers();
            confirmSelection();
            seam.getDemoCleanup().submitted = false;
            const written = JSON.parse(window.sessionStorage.getItem(KEY)).ts;
            jest.advanceTimersByTime(20000);
            window.dispatchEvent(pageEvent('pagehide', false));
            expect(JSON.parse(window.sessionStorage.getItem(KEY)).ts).toBe(written);
            expect(seam.getDemoCleanup()).not.toBeNull();
        });

        test('pageshow with persisted:true cancels the cleanup and removes the sessionStorage flag', () => {
            jest.useFakeTimers();
            confirmSelection();
            expect(window.sessionStorage.getItem(KEY)).not.toBeNull();
            window.dispatchEvent(pageEvent('pageshow', true));
            expect(window.sessionStorage.getItem(KEY)).toBeNull();
            expect(seam.getDemoCleanup()).toBeNull();
            expect(jest.getTimerCount()).toBe(0);
        });

        test('pageshow with persisted:true removes the window.name carrier and restores window.name', () => {
            jest.useFakeTimers();
            const spy = jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
                throw new Error('blocked');
            });
            window.name = 'orig';
            try {
                confirmSelection();
                expect(window.name.indexOf(NAME_TAG)).toBe(0);
                window.dispatchEvent(pageEvent('pageshow', true));
                expect(window.name).toBe('orig');
                expect(seam.getDemoCleanup()).toBeNull();
                expect(jest.getTimerCount()).toBe(0);
            } finally {
                spy.mockRestore();
            }
        });

        test('a non-persisted pageshow does nothing: handle and both timers stay armed', () => {
            jest.useFakeTimers();
            confirmSelection();
            const stored = window.sessionStorage.getItem(KEY);
            window.dispatchEvent(pageEvent('pageshow', false));
            window.dispatchEvent(new Event('pageshow'));
            expect(window.sessionStorage.getItem(KEY)).toBe(stored);
            expect(seam.getDemoCleanup()).not.toBeNull();
            expect(jest.getTimerCount()).toBe(2);
        });

        test('a second confirmed selection cancels the first: two timers (one lock, one cleanup), one listener pair, first deadline does not remove the second flag', () => {
            jest.useFakeTimers();
            const addSpy = jest.spyOn(window, 'addEventListener');
            const removeSpy = jest.spyOn(window, 'removeEventListener');
            try {
                confirmSelection();
                const first = seam.getDemoCleanup();
                expect(jest.getTimerCount()).toBe(2);
                jest.advanceTimersByTime(60000);
                // The first lock timer (30 s) has fired; only the first cleanup timer is left.
                expect(jest.getTimerCount()).toBe(1);
                const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
                select.value = 'S01';
                seam.onDemoChange();
                const second = seam.getDemoCleanup();
                expect(second).not.toBe(first);
                expect(first.submitted).toBe(false);
                // The first cleanup timer was cancelled; the second pair (lock + cleanup) is armed.
                expect(jest.getTimerCount()).toBe(2);
                const hide = (call) => call[0] === 'pagehide';
                const show = (call) => call[0] === 'pageshow';
                expect(addSpy.mock.calls.filter(hide).map((c) => c[1])).toEqual([first.onPageHide, second.onPageHide]);
                expect(addSpy.mock.calls.filter(show).map((c) => c[1])).toEqual([first.onPageShow, second.onPageShow]);
                expect(removeSpy.mock.calls.filter(hide).map((c) => c[1])).toEqual([first.onPageHide]);
                expect(removeSpy.mock.calls.filter(show).map((c) => c[1])).toEqual([first.onPageShow]);
                // First deadline at t=120 s, second at t=180 s; now t=60 s.
                jest.advanceTimersByTime(seam.DEMO_CLEANUP_MS - 60000 + 1000);
                expect(JSON.parse(window.sessionStorage.getItem(KEY)).id).toBe('S01');
                expect(seam.getDemoCleanup()).toBe(second);
                jest.advanceTimersByTime(seam.DEMO_CLEANUP_MS - 60000 - 1000 - 1);
                expect(window.sessionStorage.getItem(KEY)).not.toBeNull();
                jest.advanceTimersByTime(1);
                expect(window.sessionStorage.getItem(KEY)).toBeNull();
                expect(seam.getDemoCleanup()).toBeNull();
                expect(jest.getTimerCount()).toBe(0);
            } finally {
                addSpy.mockRestore();
                removeSpy.mockRestore();
            }
        });

        test('after a second selection a pagehide refreshes the flag once, through the second handle only', () => {
            jest.useFakeTimers();
            confirmSelection();
            const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
            select.value = 'S01';
            seam.onDemoChange();
            const written = JSON.parse(window.sessionStorage.getItem(KEY)).ts;
            jest.advanceTimersByTime(7000);
            window.dispatchEvent(pageEvent('pagehide', false));
            expect(JSON.parse(window.sessionStorage.getItem(KEY)).ts).toBe(written + 7000);
            expect(seam.getDemoCleanup()).toBeNull();
        });
    });

    describe('frame scope and dropFrameDemoFlags', () => {
        const OWN = 'omnisyn.demoscenario.own';
        const OTHER = 'omnisyn.demoscenario.other';
        const LEGACY = 'omnisyn.demoscenario.legacy';

        test('frameScope is the frame URL without the hash', () => {
            window.history.replaceState(null, '', '/some/page.php?x=1#frag');
            try {
                expect(window.location.hash).toBe('#frag');
                expect(seam.frameScope()).toBe(window.location.origin + '/some/page.php?x=1');
                expect(seam.frameScope()).not.toContain('#');
            } finally {
                window.history.replaceState(null, '', '/');
            }
        });

        test('writeDemoFlag records u only for a non-empty scope', () => {
            expect(seam.writeDemoFlag('own', 'S01', 5, 'http://h/a')).toBe(true);
            expect(JSON.parse(window.sessionStorage.getItem(OWN))).toEqual({ id: 'S01', ts: 5, u: 'http://h/a' });
            expect(seam.writeDemoFlag('own', 'S01', 5)).toBe(true);
            expect(JSON.parse(window.sessionStorage.getItem(OWN))).toEqual({ id: 'S01', ts: 5 });
            expect(seam.writeDemoFlag('own', 'S01', 5, '')).toBe(true);
            expect(JSON.parse(window.sessionStorage.getItem(OWN))).toEqual({ id: 'S01', ts: 5 });
        });

        test('onDemoChange stores this frame scope in the flag', () => {
            addScenario(ctx.toolbarEl, S01);
            const select = ctx.toolbarEl.querySelector('.omnisyn-demo-scenario');
            select.value = 'S01';
            seam.onDemoChange();
            expect(JSON.parse(window.sessionStorage.getItem('omnisyn.demoscenario.enc1')).u).toBe(seam.frameScope());
        });

        test('drops entries of this scope, keeps other scopes and entries without u', () => {
            seam.writeDemoFlag('own', 'S01', 1, 'http://h/a');
            seam.writeDemoFlag('other', 'S12', 1, 'http://h/b');
            seam.writeDemoFlag('legacy', 'S10', 1);
            window.sessionStorage.setItem('unrelated', 'x');
            seam.dropFrameDemoFlags('http://h/a');
            expect(window.sessionStorage.getItem(OWN)).toBeNull();
            expect(JSON.parse(window.sessionStorage.getItem(OTHER)).id).toBe('S12');
            expect(JSON.parse(window.sessionStorage.getItem(LEGACY)).id).toBe('S10');
            expect(window.sessionStorage.getItem('unrelated')).toBe('x');
        });

        test('an empty scope drops nothing', () => {
            seam.writeDemoFlag('own', 'S01', 1, 'http://h/a');
            seam.dropFrameDemoFlags('');
            expect(window.sessionStorage.getItem(OWN)).not.toBeNull();
        });

        test('an unparseable entry does not stop the drop of the others', () => {
            window.sessionStorage.setItem('omnisyn.demoscenario.bad', '{nope');
            seam.writeDemoFlag('own', 'S01', 1, 'http://h/a');
            seam.dropFrameDemoFlags('http://h/a');
            expect(window.sessionStorage.getItem(OWN)).toBeNull();
            expect(window.sessionStorage.getItem('omnisyn.demoscenario.bad')).toBe('{nope');
        });
    });

    describe('init failure paths drop only this frame flag', () => {
        const OWN = 'omnisyn.demoscenario.own';
        const OTHER = 'omnisyn.demoscenario.other';

        function flush() {
            return new Promise((resolve) => setTimeout(resolve, 0));
        }

        function seed() {
            window.sessionStorage.clear();
            const now = Date.now();
            seam.writeDemoFlag('own', 'S01', now, seam.frameScope());
            seam.writeDemoFlag('other', 'S12', now, 'http://elsewhere/encounter');
        }

        function loadScript(html, fetchImpl) {
            document.body.innerHTML = html;
            global.fetch = fetchImpl;
            let loaded;
            jest.isolateModules(() => {
                loaded = require('../../interface/modules/custom_modules/oe-module-omnisyn/public/js/omnisyn-fee-sheet.js');
            });
            return loaded;
        }

        const WITH_SAVE = '<form id="fee_sheet_form"><button name="bn_save"></button></form>';

        function expectOnlyOwnDropped() {
            expect(window.sessionStorage.getItem(OWN)).toBeNull();
            expect(JSON.parse(window.sessionStorage.getItem(OTHER)).id).toBe('S12');
        }

        function respond(status, body) {
            return jest.fn(() => Promise.resolve({
                ok: status >= 200 && status < 300,
                status: status,
                json: () => Promise.resolve(body)
            }));
        }

        afterEach(() => {
            delete global.fetch;
            document.body.innerHTML = '';
        });

        test('missing save button', () => {
            seed();
            const fetchMock = jest.fn();
            loadScript('<form id="fee_sheet_form"></form>', fetchMock);
            expect(fetchMock).not.toHaveBeenCalled();
            expectOnlyOwnDropped();
        });

        test('inactive state', async () => {
            seed();
            const fetchMock = respond(200, { state: 'disabled' });
            loadScript(WITH_SAVE, fetchMock);
            await flush();
            expect(fetchMock).toHaveBeenCalledTimes(1);
            expectOnlyOwnDropped();
        });

        test('5xx response', async () => {
            seed();
            const fetchMock = respond(500, { state: 'init', html: '<p></p>' });
            loadScript(WITH_SAVE, fetchMock);
            await flush();
            expect(fetchMock).toHaveBeenCalledTimes(1);
            expectOnlyOwnDropped();
        });

        test('non-init state', async () => {
            seed();
            const fetchMock = respond(200, { state: 'weird' });
            loadScript(WITH_SAVE, fetchMock);
            await flush();
            expect(fetchMock).toHaveBeenCalledTimes(1);
            expectOnlyOwnDropped();
        });

        test('fetch rejection', async () => {
            seed();
            const fetchMock = jest.fn(() => Promise.reject(new Error('network')));
            loadScript(WITH_SAVE, fetchMock);
            await flush();
            expect(fetchMock).toHaveBeenCalledTimes(1);
            expectOnlyOwnDropped();
        });
    });
});
