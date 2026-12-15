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

export function loadCatalogue() {
    const manifest = read('manifest.json');
    const tosp = new Map(read('tosp.json').map((row) => [row.code, row]));
    const services = new Map(read('services.json').map((row) => [row.code, row]));
    const icd10 = new Map(read('icd10.json').map((row) => [stripDots(row.formatted), row]));
    return { manifest, tosp, services, icd10 };
}

/** The catalogue entry of a fee-sheet line, with the descriptions and fee the fee sheet may show for it. */
export function entryFor(catalogue, type, code) {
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

/** Offline check of scenarios.json against the catalogue. Returns a list of problems (empty when fine). */
export function checkScenarioCodes(catalogue, steps) {
    const problems = [];
    const bands = new Set(catalogue.manifest.bands);
    for (const step of steps) {
        for (const line of step.codes ?? []) {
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
 */
export function judgeLines(catalogue, stepId, lines) {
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
        if (entry !== null && entry.fee !== null) {
            const seen = Number.parseFloat(String(line.fee ?? '').replace(/,/g, ''));
            feeOk = Number.isFinite(seen) && Math.abs(seen - Number.parseFloat(entry.fee)) < 0.005;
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
