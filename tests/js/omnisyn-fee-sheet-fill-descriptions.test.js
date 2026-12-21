/**
 * @jest-environment jsdom
 */

/**
 * Tests of fillDescriptions in omnisyn-fee-sheet.js: a diagnosis line added by the demo dropdown gets its
 * description text in the empty description cell of the matching row, and nothing else changes.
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

function row(n, type, code, text) {
    return '<tr><td class="billcell">' + type +
        '<input type="hidden" name="bill[' + n + '][code_type]" value="' + type + '">' +
        '<input type="hidden" name="bill[' + n + '][code]" value="' + code + '"></td>' +
        '<td class="billcell">' + code + '</td>' +
        '<td class="billcell">' + text + '</td></tr>';
}

function page(rows) {
    document.body.innerHTML = '<form id="f"><table><tbody>' + rows.join('') + '</tbody></table></form>';
    return document.getElementById('f');
}

function cell(n) {
    return document.querySelector('input[name="bill[' + n + '][code]"]').closest('tr').cells[2];
}

const FILL = {
    codes: [
        { type: 'ICD10', code: 'K80.20', description: 'Calculus of gallbladder' },
        { type: 'CPT4', code: 'SA710B', description: '' }
    ]
};

describe('fillDescriptions', () => {
    test('writes the description into an empty cell of the matching row only', () => {
        const form = page([row(0, 'ICD10', 'K80.20', ''), row(1, 'ICD10', 'Z00.0', ''), row(2, 'CPT4', 'SA710B', '')]);
        seam.fillDescriptions(FILL, form);
        expect(cell(0).textContent).toBe('Calculus of gallbladder');
        expect(cell(1).textContent).toBe('');
        expect(cell(2).textContent).toBe('');
    });

    test('does not overwrite a cell that has text', () => {
        const form = page([row(0, 'ICD10', 'K80.20', 'Already there')]);
        seam.fillDescriptions(FILL, form);
        expect(cell(0).textContent).toBe('Already there');
    });

    test('inserts text, not HTML', () => {
        const form = page([row(0, 'ICD10', 'K80.20', '')]);
        seam.fillDescriptions({ codes: [{ type: 'ICD10', code: 'K80.20', description: '<b>x</b>' }] }, form);
        expect(cell(0).textContent).toBe('<b>x</b>');
        expect(cell(0).querySelector('b')).toBeNull();
    });

    test('skips a row without a description cell and a fill without descriptions', () => {
        const form = page(['<tr><td><input type="hidden" name="bill[0][code_type]" value="ICD10">' +
            '<input type="hidden" name="bill[0][code]" value="K80.20"></td></tr>', row(1, 'ICD10', 'K80.20', '')]);
        expect(() => seam.fillDescriptions(FILL, form)).not.toThrow();
        seam.fillDescriptions({ codes: [{ type: 'ICD10', code: 'K80.20' }] }, form);
        expect(cell(1).textContent).toBe('Calculus of gallbladder');
    });
});
