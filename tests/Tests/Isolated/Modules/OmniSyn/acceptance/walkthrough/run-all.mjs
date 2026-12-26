/**
 * Runner for the walkthrough acceptance checks. Exits 1 on any failure.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import process from 'node:process';
import { CHECKS } from './checks.mjs';
import { L_CHECKS } from './checks-l.mjs';
import { REQ_CHECKS } from './checks-req.mjs';
import { CLEAN_CHECKS } from './checks-clean.mjs';
import { PAIR_CHECKS } from './checks-pair.mjs';

let failed = 0;
const rows = [];
for (const [criterion, name, fn] of [...CHECKS, ...L_CHECKS, ...REQ_CHECKS, ...CLEAN_CHECKS, ...PAIR_CHECKS]) {
    let result;
    try {
        result = fn();
    } catch (e) {
        result = { fails: [`check crashed: ${e instanceof Error ? e.message : 'unknown'}`], notes: [] };
    }
    const ok = result.fails.length === 0;
    if (!ok) {
        failed++;
    }
    rows.push({ criterion, name, ok, result });
}
console.log('criterion | check | result');
for (const { criterion, name, ok } of rows) {
    console.log(`${criterion.padEnd(15)} | ${name} | ${ok ? 'pass' : 'FAIL'}`);
}
for (const { name, result } of rows) {
    for (const n of result.notes) {
        console.log(`NOTE ${name}: ${n}`);
    }
    for (const f of result.fails) {
        console.log(`FAIL ${name}: ${f}`);
    }
}
console.log(`${rows.length - failed}/${rows.length} checks passed`);
process.exit(failed === 0 ? 1 - 1 : 1);
