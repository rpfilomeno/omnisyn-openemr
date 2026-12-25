/**
 * Shared helpers for the walkthrough acceptance checks (plain Node, no dependencies).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { readFileSync, readdirSync, statSync, existsSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { Buffer } from 'node:buffer';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
export const REPO = resolve(HERE, '..', '..', '..', '..', '..', '..', '..');
export const WALK = join(REPO, 'docs', 'omnisyn', 'walkthrough');
export const README = join(WALK, 'README.md');
export const SHOTS = join(WALK, 'screenshots');
export const DROPDOWN_SHOTS = join(WALK, 'screenshots-dropdown');
/** Pictures of the start state of the OmniSyn database (group S), outside the numbered steps (plan section 3). */
export const START_SHOTS = join(WALK, 'screenshots-start');
export const MODULE = join(REPO, 'interface', 'modules', 'custom_modules', 'oe-module-omnisyn');
export const PARITY = join(MODULE, 'docs', 'CLERK_PARITY.md');
export const EVIDENCE = join(MODULE, 'docs', 'evidence', 'clerk-parity-live-2026-12-14.json');
export const OWN_DIR = HERE;

export function text(path) {
    return readFileSync(path, 'utf8');
}

/** All files below dir, skipping node_modules. */
export function walk(dir) {
    const out = [];
    for (const name of readdirSync(dir)) {
        if (name === 'node_modules') {
            continue;
        }
        const p = join(dir, name);
        if (statSync(p).isDirectory()) {
            out.push(...walk(p));
        } else {
            out.push(p);
        }
    }
    return out;
}

/** Split a markdown table row into trimmed cells. */
export function cells(line) {
    return line.trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map((c) => c.trim());
}

/** Rows of CLERK_PARITY.md: id, patient, class. */
export function parityRows() {
    const rows = [];
    for (const line of text(PARITY).split('\n')) {
        const m = /^\| ((?:S\d\d)|(?:ERR-\d\d)|REPLAY|UNPRICED) \|/.exec(line);
        if (m) {
            const c = cells(line);
            rows.push({ id: c[0], patient: c[1], klass: c[2] });
        }
    }
    return rows;
}

/** README sections: `### Step NN: title` -> body text. */
export function steps() {
    const src = text(README);
    const lines = src.split('\n');
    const out = [];
    let cur = null;
    for (const line of lines) {
        const h = /^### Step (\d{2,3}): (.*)$/.exec(line);
        if (h) {
            cur = { n: h[1], title: h[2], body: [] };
            out.push(cur);
            continue;
        }
        if (/^## /.test(line)) {
            cur = null;
        }
        if (cur) {
            cur.body.push(line);
        }
    }
    return out.map((s) => ({ ...s, body: s.body.join('\n') }));
}

/** Section text of a `## ` heading matching the regex (up to the next `## `). */
export function section(re) {
    const lines = text(README).split('\n');
    let on = false;
    const out = [];
    for (const line of lines) {
        if (/^## /.test(line)) {
            on = re.test(line);
            continue;
        }
        if (on) {
            out.push(line);
        }
    }
    return out.join('\n');
}

/** Minimal PNG parse: signature, IHDR first, dimensions, CRC of IHDR, IEND last. */
export function pngInfo(path) {
    const b = readFileSync(path);
    const sig = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);
    if (b.length < 45 || !b.subarray(0, 8).equals(sig)) {
        return { ok: false, why: 'bad signature or too short' };
    }
    if (b.readUInt32BE(8) !== 13 || b.subarray(12, 16).toString('latin1') !== 'IHDR') {
        return { ok: false, why: 'IHDR is not the first chunk' };
    }
    const width = b.readUInt32BE(16);
    const height = b.readUInt32BE(20);
    if (width === 0 || height === 0) {
        return { ok: false, why: `zero dimension ${width}x${height}`, width, height };
    }
    const crc = b.readUInt32BE(29);
    const calc = crc32(b.subarray(12, 29));
    if (crc !== calc) {
        return { ok: false, why: 'IHDR CRC mismatch', width, height };
    }
    const iend = Buffer.from([0x00, 0x00, 0x00, 0x00, 0x49, 0x45, 0x4e, 0x44, 0xae, 0x42, 0x60, 0x82]);
    if (!b.subarray(b.length - 12).equals(iend)) {
        return { ok: false, why: 'IEND chunk missing at end', width, height };
    }
    return { ok: true, width, height, size: b.length };
}

function crc32(buf) {
    let c;
    const table = crc32.t ?? (crc32.t = Array.from({ length: 256 }, (_, n) => {
        c = n;
        for (let k = 0; k < 8; k++) {
            c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
        }
        return c >>> 0;
    }));
    let crc = 0xffffffff;
    for (const x of buf) {
        crc = table[(crc ^ x) & 0xff] ^ (crc >>> 8);
    }
    return (crc ^ 0xffffffff) >>> 0;
}

export { existsSync };

/** Rows of the README table whose header row has exactly these cells; fails loudly if the table is missing. */
export function tableByHeader(headerCells) {
    const lines = text(README).split('\n');
    const at = lines.findIndex((l) => /^\|/.test(l) && cells(l).join('|') === headerCells.join('|'));
    if (at < 0) {
        throw new Error(`README has no table with header "| ${headerCells.join(' | ')} |"`);
    }
    const rows = [];
    for (let i = at + 2; i < lines.length && /^\|/.test(lines[i]); i++) {
        const c = cells(lines[i]);
        if (c.length !== headerCells.length) {
            throw new Error(`table "${headerCells[0]}...": row has ${c.length} cells, header has ${headerCells.length}: ${lines[i].slice(0, 60)}`);
        }
        rows.push(c);
    }
    return rows;
}

export const CAPTURE = join(WALK, 'capture');
export const CATALOGUE = join(MODULE, 'data', 'catalogue');

export function json(path) {
    return JSON.parse(readFileSync(path, 'utf8'));
}

/** Steps of capture/scenarios.json with their README number (1-based position as two digits). */
export function scenarioSteps() {
    return json(join(CAPTURE, 'scenarios.json')).steps.map((s, i) => ({ ...s, n: String(i + 1).padStart(2, '0') }));
}

export function observedRecords() {
    return json(join(CAPTURE, 'observed.json'));
}

/** Catalogue lookups keyed by code, with the texts that are acceptable as the description. */
export function catalogue() {
    const tosp = new Map(json(join(CATALOGUE, 'tosp.json')).map((r) => [r.code, r]));
    const services = new Map(json(join(CATALOGUE, 'services.json')).map((r) => [r.code, r]));
    const icd = new Map();
    for (const r of json(join(CATALOGUE, 'icd10.json'))) {
        icd.set(r.dx_code, r);
        icd.set(r.formatted, r);
    }
    return { tosp, services, icd, manifest: json(join(CATALOGUE, 'manifest.json')) };
}

/** Lowercase, collapse whitespace, first 30 characters. */
export function norm30(s) {
    return String(s).toLowerCase().replace(/\s+/g, ' ').trim().slice(0, 30);
}

/** Steps 01 to 67 are the walkthrough before group K; group K rows are appended after them. */
export const BASE_STEPS = 67;
export const K_GROUP = 'K';
/** Group K is steps 68 to K_END (read only); group L (the insurer in OmniSyn) is appended as step K_END + 1 and later. */
export const K_END = 78;
export const L_GROUP = 'L';
/** The commit that holds the plan of the refresh; the committed walkthrough of steps 01 to 67 is read from it. */
export const PLAN_COMMIT = 'e3a53d6828';

/** Rows of group K by position (steps 68 to K_END); checks assert that each of them is group K. */
export function kRows(steps = scenarioSteps()) {
    return steps.filter((s) => Number(s.n) > BASE_STEPS && Number(s.n) <= K_END);
}

/** Rows after group K (step K_END + 1 on); checks assert that each of them is group L. */
export function lRows(steps = scenarioSteps()) {
    return steps.filter((s) => Number(s.n) > K_END);
}

/** The skip reason of a record: the new field name, or the one the earlier capture code wrote. Empty string when none. */
export function skipReasonOf(rec) {
    for (const f of ['printoutSkipReason', 'printoutSkippedReason']) {
        if (typeof rec?.[f] === 'string' && rec[f].trim() !== '') {
            return rec[f];
        }
    }
    return '';
}

/**
 * The printout pictures the recapture requires: one `<NN>-<slug>-printout.png` for EVERY step 05 to 67 whose first panel
 * shows the Print button (printButtonPresent or panelPrintButton true), whatever its status, unless the record carries a
 * non-empty skip reason (printoutSkipReason, or printoutSkippedReason of the earlier capture code). A step with a printout
 * must record printoutItemsListed true, printoutTotalEqualsPanel true, printoutShot equal to the file name, and the saved
 * status equal to the first panel's status (printoutSavedStatus === observedStatus, printoutSameStatusAsCheck true).
 * A step with a skip reason has no file and no printoutShot; its reason must be truthful: "no Print button" needs a
 * record without the button, "dated visit" needs an encounterDate, "the answer is X" needs observedStatus X. A step with
 * an answer panel and neither a button nor a reason fails (a skipped scenario, status "skipped", is exempt: it has no panel).
 * `skips` lists the excused steps with their reason.
 */
export function printoutPlan(observed = observedRecords(), steps = scenarioSteps()) {
    const byStep = new Map(Object.values(observed.observed ?? {}).map((v) => [String(v.step), v]));
    const need = [];
    const skips = [];
    const problems = [];
    for (const s of steps) {
        const n = Number(s.n);
        const rec = byStep.get(s.n);
        if (n < 5 || n > 67 || !rec) {
            continue;
        }
        const file = `${s.n}-${s.slug}-printout.png`;
        const reason = skipReasonOf(rec);
        const button = rec.printButtonPresent === true || rec.panelPrintButton === true;
        const status = rec.observedStatus;
        const where = `step ${s.n} (${s.id}, ${status})`;
        if (reason !== '') {
            skips.push({ n: s.n, slug: s.slug, id: s.id, reason, file });
            if (rec.printoutShot !== undefined && rec.printoutShot !== null) {
                problems.push(`${where}: has a skip reason and also records printoutShot ${JSON.stringify(rec.printoutShot)}`);
            }
            if (/no Print button/i.test(reason) && button) {
                problems.push(`${where}: the skip reason says there is no Print button, the record says printButtonPresent ${rec.printButtonPresent} / panelPrintButton ${rec.panelPrintButton}`);
            }
            if (/dated visit/i.test(reason) && (typeof rec.encounterDate !== 'string' || rec.encounterDate === '' || !button)) {
                problems.push(`${where}: the skip reason says dated visit, the record has encounterDate ${JSON.stringify(rec.encounterDate)} and Print button ${button}`);
            }
            const said = /the answer is ([A-Z_]+)/.exec(reason)?.[1];
            if (said !== undefined && said !== status) {
                problems.push(`${where}: the skip reason says the answer is ${said}`);
            }
        } else if (button) {
            if (status === 'skipped') {
                problems.push(`${where}: skipped scenario with a Print button has no printoutSkipReason or printoutSkippedReason`);
                continue;
            }
            const withheld = rec.printoutItemsWithheld === true;
            need.push({ n: s.n, slug: s.slug, id: s.id, file, shape: withheld ? 'B' : 'A', itemCount: rec.printoutItemCount });
            const money = (v) => {
                const m = /(\d+(?:\.\d+)?)/.exec(String(v ?? '').replace(/,/g, ''));
                return m ? Math.round(Number(m[1]) * 100) : null;
            };
            if (withheld) {
                // shape B: the saved fee lines do not add up to the panel Total (FeeTotalMatcher), so the items are withheld and the module asks first
                if (rec.printoutItemsListed !== false) {
                    problems.push(`${where}: shape B (items withheld) needs printoutItemsListed false, it is ${JSON.stringify(rec.printoutItemsListed)}`);
                }
                if (rec.printoutItemCount !== 0) {
                    problems.push(`${where}: shape B needs printoutItemCount 0, it is ${JSON.stringify(rec.printoutItemCount)}`);
                }
                if (rec.printoutConfirmShown !== true) {
                    problems.push(`${where}: shape B needs printoutConfirmShown true, it is ${JSON.stringify(rec.printoutConfirmShown)}`);
                }
                if (typeof rec.printoutConfirmText !== 'string' || rec.printoutConfirmText.trim() === '') {
                    problems.push(`${where}: shape B needs a non-empty printoutConfirmText`);
                }
                if (typeof rec.printoutWithheldBecause !== 'string' || rec.printoutWithheldBecause.trim() === '') {
                    problems.push(`${where}: shape B needs a non-empty printoutWithheldBecause`);
                }
                const sum = rec.printoutSavedFeeSumCents;
                const tot = rec.printoutPanelTotalCents;
                if (!Number.isInteger(sum) || !Number.isInteger(tot)) {
                    problems.push(`${where}: shape B needs printoutSavedFeeSumCents and printoutPanelTotalCents as whole numbers (${JSON.stringify(sum)}, ${JSON.stringify(tot)})`);
                } else {
                    if (sum === tot) {
                        problems.push(`${where}: shape B says the saved fee lines do not add up to the panel Total, but printoutSavedFeeSumCents equals printoutPanelTotalCents (${sum})`);
                    }
                    if (money(rec.printoutTotal) !== tot) {
                        problems.push(`${where}: printoutTotal ${JSON.stringify(rec.printoutTotal)} is not printoutPanelTotalCents ${tot}`);
                    }
                }
            } else {
                // shape A: the items are listed and no confirm box appears; the saved fees add up to the panel Total
                if (rec.printoutItemsListed !== true) {
                    problems.push(`${where}: printoutItemsListed is ${JSON.stringify(rec.printoutItemsListed)}, expected true`);
                }
                if (!(typeof rec.printoutItemCount === 'number' && rec.printoutItemCount > 0)) {
                    problems.push(`${where}: shape A needs printoutItemCount > 0, it is ${JSON.stringify(rec.printoutItemCount)}`);
                }
                if (rec.printoutConfirmShown !== false) {
                    problems.push(`${where}: shape A needs printoutConfirmShown false, it is ${JSON.stringify(rec.printoutConfirmShown)}`);
                }
                // printoutSavedFeeCents is null when a diagnosis line (no fee) is on the sheet: then the billable lines recorded in `lines` are summed
                const billable = (rec.lines ?? []).filter((l) => l.type !== 'ICD10' && l.deleted !== true);
                const fromLines = billable.length > 0 && billable.every((l) => /^\d+(\.\d+)?$/.test(String(l.fee ?? ''))) ? Math.round(billable.reduce((a, l) => a + Number(l.fee), 0) * 100) : null;
                const saved = rec.printoutSavedFeeSumCents ?? rec.printoutSavedFeeCents ?? fromLines;
                const panel = rec.printoutPanelTotalCents ?? rec.panelTotalCents ?? money(rec.printoutTotal);
                if (!Number.isInteger(saved) || !Number.isInteger(panel) || saved !== panel) {
                    problems.push(`${where}: shape A needs the saved fee sum to equal the panel Total (${JSON.stringify(saved)} vs ${JSON.stringify(panel)} cents)`);
                }
            }
            if (rec.printoutTotalEqualsPanel !== true) {
                problems.push(`${where}: printoutTotalEqualsPanel is ${JSON.stringify(rec.printoutTotalEqualsPanel)}, expected true`);
            }
            if (rec.printoutShot !== file) {
                problems.push(`${where}: printoutShot is ${JSON.stringify(rec.printoutShot)}, expected ${file}`);
            }
            if (rec.printoutSavedStatus !== status) {
                problems.push(`${where}: printoutSavedStatus is ${JSON.stringify(rec.printoutSavedStatus)}, the first panel's status is ${status}`);
            }
            if (rec.printoutSameStatusAsCheck !== true) {
                problems.push(`${where}: printoutSameStatusAsCheck is ${JSON.stringify(rec.printoutSameStatusAsCheck)}, expected true`);
            }
        } else if (status === 'skipped') {
            if (rec.printButtonPresent !== false && rec.panelPrintButton !== false) {
                problems.push(`${where}: skipped scenario records neither a Print button nor printButtonPresent/panelPrintButton false`);
            }
        } else if (typeof status === 'string') {
            problems.push(`${where}: no Print button and no skip reason (a step without the button must record why)`);
            if (rec.printoutShot !== undefined && rec.printoutShot !== null) {
                problems.push(`${where}: records printoutShot ${JSON.stringify(rec.printoutShot)} but has no Print button`);
            }
        }
    }
    return { need, skips, problems };
}
