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
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
export const REPO = resolve(HERE, '..', '..', '..', '..', '..', '..', '..');
export const WALK = join(REPO, 'docs', 'omnisyn', 'walkthrough');
export const README = join(WALK, 'README.md');
export const SHOTS = join(WALK, 'screenshots');
export const DROPDOWN_SHOTS = join(WALK, 'screenshots-dropdown');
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
        const h = /^### Step (\d\d): (.*)$/.exec(line);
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
/** The commit that holds the plan of the refresh; the committed walkthrough of steps 01 to 67 is read from it. */
export const PLAN_COMMIT = 'e3a53d6828';
