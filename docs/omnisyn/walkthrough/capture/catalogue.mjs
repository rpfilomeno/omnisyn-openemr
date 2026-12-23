/**
 * Reads the module's seeded code catalogue (data/catalogue/*.json) so that the capture can check, offline, that
 * every code of scenarios.json exists and serves the band of its scenario, and, on the fee sheet, that the
 * description and fee shown for a line equal the seeded ones. Nothing here is hard-coded: the descriptions and
 * fees come from the same files that the seed loads into OpenEMR.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
export const CATALOGUE_DIR = join(HERE, '..', '..', '..', '..', 'interface', 'modules', 'custom_modules', 'oe-module-omnisyn', 'data', 'catalogue');
const PREFIX_LENGTH = 30;
const PLACEHOLDER = /^omnisyn demo code/i;

const read = (name) => JSON.parse(readFileSync(join(CATALOGUE_DIR, name), 'utf8'));

/** Upper case, one space between words: the comparison form of a description. */
export function normalise(text) {
    return String(text ?? '').replace(/\s+/g, ' ').trim().toUpperCase();
}

const stripDots = (code) => String(code).replace(/\./g, '').toUpperCase();

/**
 * The seeded catalogue. siteLocalCode (scenarios.json) is a code that the capture creates by hand as admin and
 * that is deliberately not in the catalogue; it is kept apart so it is never mistaken for an MOH code.
 */
export function loadCatalogue(siteLocalCode = null) {
    const manifest = read('manifest.json');
    const tosp = new Map(read('tosp.json').map((row) => [row.code, row]));
    const services = new Map(read('services.json').map((row) => [row.code, row]));
    const icd10 = new Map(read('icd10.json').map((row) => [stripDots(row.formatted), row]));
    const siteLocal = new Map(siteLocalCode ? [[`${siteLocalCode.type}:${siteLocalCode.code}`, siteLocalCode]] : []);
    return { manifest, tosp, services, icd10, siteLocal };
}

/** The catalogue entry of a fee-sheet line, with the descriptions and fee the fee sheet may show for it. */
export function entryFor(catalogue, type, code) {
    const local = catalogue.siteLocal ? catalogue.siteLocal.get(`${type}:${code}`) : undefined;
    if (local !== undefined) {
        // The short text of a site-local code stays empty: the module then sends the code itself, not a TOSP band.
        return { texts: [local.text], fee: local.fee, short: '' };
    }
    if (type === 'CPT4') {
        const row = catalogue.tosp.get(code);
        return row ? { texts: [row.text], fee: row.fee, short: row.short } : null;
    }
    if (type === 'HCPCS') {
        const row = catalogue.services.get(code);
        return row ? { texts: [row.text], fee: row.fee, short: row.short } : null;
    }
    if (type === 'ICD10') {
        const row = catalogue.icd10.get(stripDots(code));
        return row ? { texts: [row.short, row.long], fee: null, short: null } : null;
    }
    return null;
}

/** A site-local line must be the declared siteLocalCode, absent from the MOH catalogue, and carry no band. */
function checkSiteLocalLine(catalogue, step, line) {
    const problems = [];
    const declared = catalogue.siteLocal.get(`${line.type}:${line.code}`);
    if (declared === undefined) {
        problems.push(`${step.id}: site-local code ${line.type} ${line.code} is not the siteLocalCode of scenarios.json`);
        return problems;
    }
    if (catalogue.tosp.has(line.code) || catalogue.services.has(line.code)) {
        problems.push(`${step.id}: site-local code ${line.code} exists in the MOH catalogue, so it is not site-local`);
    }
    if (line.band !== undefined) {
        problems.push(`${step.id}: site-local code ${line.code} must not carry a band`);
    }
    const gross = step.panel ? step.panel.gross : undefined;
    if (gross !== undefined && String(gross) !== String(declared.fee)) {
        problems.push(`${step.id}: the panel gross ${gross} differs from the fee ${declared.fee} of the site-local code`);
    }
    return problems;
}

/** Offline check of scenarios.json against the catalogue. Returns a list of problems (empty when fine). */
export function checkScenarioCodes(catalogue, steps) {
    const problems = [];
    const bands = new Set(catalogue.manifest.bands);
    for (const step of steps) {
        for (const line of step.codes ?? []) {
            if (line.siteLocal === true) {
                problems.push(...checkSiteLocalLine(catalogue, step, line));
                continue;
            }
            const entry = entryFor(catalogue, line.type, line.code);
            if (entry === null) {
                problems.push(`${step.id}: code ${line.type} ${line.code} is not in the catalogue`);
                continue;
            }
            if (line.type === 'CPT4') {
                if (!bands.has(line.band)) {
                    problems.push(`${step.id}: band ${line.band} is not in manifest.json bands`);
                }
                if (entry.short !== `TOSP ${line.band}`) {
                    problems.push(`${step.id}: ${line.code} serves ${entry.short}, the scenario needs TOSP ${line.band}`);
                }
            }
            if (line.type === 'HCPCS' && !line.code.startsWith('OS-')) {
                problems.push(`${step.id}: HCPCS code ${line.code} is not an OS- service line`);
            }
        }
        const hasBands = (step.codes ?? []).some((line) => line.type === 'CPT4');
        const hasService = (step.codes ?? []).some((line) => line.type === 'HCPCS');
        if (step.kind === 'fee' && step.payload === 'bands' && !hasBands) {
            problems.push(`${step.id}: the payload carries tosp_codes, so a CPT4 TOSP line is needed`);
        }
        if (step.kind === 'fee' && step.payload === 'services' && !hasService) {
            problems.push(`${step.id}: the payload has no tosp_codes, so an OS- service line is needed`);
        }
    }
    return problems;
}

/**
 * Judges the lines read from the fee sheet: the description starts like the seeded text, is not the old
 * placeholder, and the fee equals the seeded fee where the catalogue has one. Returns annotated lines and problems.
 * feeOverrides ("TYPE|CODE" to a plain decimal) holds the fee a scenario of the module's demo_scenarios.json
 * declares for a code: the dropdown fills that fee into the line, so it replaces the catalogue price in the check.
 */
export function judgeLines(catalogue, stepId, lines, feeOverrides = new Map()) {
    const problems = [];
    const judged = lines.map((line) => {
        const entry = entryFor(catalogue, line.type, line.code);
        const shown = normalise(line.description);
        let descriptionOk = false;
        if (entry !== null && shown !== '' && !PLACEHOLDER.test(line.description)) {
            descriptionOk = entry.texts.some((text) => {
                const want = normalise(text).slice(0, PREFIX_LENGTH);
                return shown.startsWith(want) || normalise(text).startsWith(shown.slice(0, PREFIX_LENGTH));
            });
        }
        let feeOk = null;
        const wantFee = feeOverrides.get(`${line.type}|${line.code}`) ?? (entry !== null ? entry.fee : null);
        if (entry !== null && wantFee !== null && wantFee !== undefined) {
            const seen = Number.parseFloat(String(line.fee ?? '').replace(/,/g, ''));
            feeOk = Number.isFinite(seen) && Math.abs(seen - Number.parseFloat(wantFee)) < 0.005;
        }
        if (!descriptionOk) {
            problems.push(`${stepId}: the description shown for ${line.type} ${line.code} ("${line.description}") is not the seeded one`);
        }
        if (feeOk === false) {
            problems.push(`${stepId}: the fee shown for ${line.type} ${line.code} (${line.fee}) is not the seeded fee`);
        }
        return { ...line, descriptionOk, feeOk };
    });
    return { lines: judged, problems };
}
