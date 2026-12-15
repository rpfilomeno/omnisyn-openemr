/**
 * Value-checking acceptance checks for the OmniSyn walkthrough (criteria 1, 2, 4, 5, 6, 8, 10, 11, 12).
 * Each check returns { fails: string[], notes: string[] }. Secret values are never printed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { readFileSync, readdirSync, statSync, existsSync } from 'node:fs';
import { dirname, join, relative, resolve, sep } from 'node:path';
import {
    REPO, WALK, README, SHOTS, EVIDENCE, OWN_DIR, text, walk, cells, parityRows, steps, section, pngInfo, tableByHeader,
} from './lib.mjs';

const STANDARD_LICENSE = 'https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3';
const TEARDOWN = 'sudo -n docker compose -p omnisyn-walkthrough down --volumes';
const DIVERGENT = new Set(['S33', 'ERR-25', 'UNPRICED']);

function res() {
    return { fails: [], notes: [] };
}

/** Map step number -> {id, klass, expected, recorded, observed} from the "Divergence notes" table. */
function divergenceTable() {
    const map = new Map();
    for (const c of tableByHeader(['Step', 'Id', 'Class', 'Expected', 'Recorded live (2026-12-14)', 'Observed in this capture'])) {
        map.set(c[0], { id: c[1], klass: c[2], expected: c[3], recorded: c[4], observed: c[5].replace(/`/g, '') });
    }
    return map;
}

function evidenceOracle() {
    const ev = JSON.parse(readFileSync(EVIDENCE, 'utf8'));
    const oracle = new Map();
    for (const s of ev.scenarios) {
        oracle.set(s.id, { fixture: s.expected?.s ?? null, fixtureErr: s.expected?.err ?? null, plain: s.claim_status, plainErr: s.err_codes });
    }
    const built = new Map(ev.module_built.map((m) => [m.id, m]));
    return { oracle, built };
}

// ---------------------------------------------------------------- criterion 1
export function c1_links() {
    const r = res();
    const src = text(README);
    const re = /!?\[[^\]]*\]\(([^)\s]+)\)/g;
    let m;
    let n = 0;
    while ((m = re.exec(src))) {
        const target = m[1];
        if (/^(https?:|mailto:|#)/.test(target)) {
            continue;
        }
        n++;
        const path = resolve(dirname(README), decodeURIComponent(target.split('#')[0]));
        if (!existsSync(path)) {
            r.fails.push(`broken link: ${target}`);
        }
    }
    if (n < 50) {
        r.fails.push(`only ${n} relative links found, expected at least 50 (50 images + file links)`);
    }
    r.notes.push(`${n} relative links/images resolved`);
    return r;
}

// ---------------------------------------------------------------- criterion 2
export function c2_screenshots() {
    const r = res();
    const readme = text(README);
    for (const g of ['A', 'B', 'C', 'D', 'E', 'F']) {
        if (!new RegExp(`^## ${g}\\. `, 'm').test(readme)) {
            r.fails.push(`no heading for step group ${g}`);
        }
    }
    const files = readdirSync(SHOTS).filter((f) => f.endsWith('.png'));
    const other = readdirSync(SHOTS).filter((f) => !f.endsWith('.png'));
    if (other.length) {
        r.fails.push(`non-PNG files in screenshots/: ${other.join(', ')}`);
    }
    const st = steps();
    const referenced = new Set();
    const nums = st.map((s) => s.n);
    nums.forEach((n, i) => {
        if (Number(n) !== i + 1) {
            r.fails.push(`step numbering gap at ${n}`);
        }
    });
    for (const s of st) {
        for (const kind of ['input', 'output']) {
            const matching = files.filter((f) => new RegExp(`^${s.n}-[a-z0-9-]+-${kind}\\.png$`).test(f));
            if (matching.length !== 1) {
                r.fails.push(`step ${s.n}: ${matching.length} ${kind} PNGs (need exactly 1)`);
                continue;
            }
            const f = matching[0];
            const refs = [...s.body.matchAll(/!\[[^\]]*\]\(screenshots\/([^)]+)\)/g)].map((x) => x[1]);
            if (refs.filter((x) => x === f).length !== 1) {
                r.fails.push(`step ${s.n}: ${f} not referenced exactly once in its own section`);
            }
            referenced.add(f);
            const info = pngInfo(join(SHOTS, f));
            if (!info.ok) {
                r.fails.push(`${f}: invalid PNG (${info.why})`);
            }
        }
        const slugIn = files.find((f) => f.startsWith(`${s.n}-`) && f.endsWith('-input.png'));
        const slugOut = files.find((f) => f.startsWith(`${s.n}-`) && f.endsWith('-output.png'));
        if (slugIn && slugOut && slugIn.replace(/-input\.png$/, '') !== slugOut.replace(/-output\.png$/, '')) {
            r.fails.push(`step ${s.n}: input and output slugs differ`);
        }
        if (slugIn && slugOut) {
            const h = (f) => createHash('sha256').update(readFileSync(join(SHOTS, f))).digest('hex');
            if (h(slugIn) === h(slugOut)) {
                r.fails.push(`step ${s.n}: input and output PNG are byte-identical`);
            }
        }
    }
    for (const f of files) {
        if (!referenced.has(f)) {
            r.fails.push(`orphan PNG (not tied to a step): ${f}`);
        }
    }
    const allRefs = [...readme.matchAll(/!\[[^\]]*\]\(screenshots\/([^)]+)\)/g)].map((x) => x[1]);
    for (const f of allRefs) {
        if (!files.includes(f)) {
            r.fails.push(`README references missing PNG ${f}`);
        }
    }
    if (files.length !== st.length * 2) {
        r.fails.push(`${files.length} PNGs for ${st.length} steps`);
    }
    r.notes.push(`${st.length} steps, ${files.length} PNGs`);
    return r;
}

// ---------------------------------------------------------------- criterion 4
export function c4_expected_status() {
    const r = res();
    const { oracle, built } = evidenceOracle();
    const parity = new Map(parityRows().map((x) => [x.id, x]));
    const div = divergenceTable();
    const obsFile = JSON.parse(readFileSync(join(WALK, 'capture', 'observed.json'), 'utf8')).observed;
    const obsById = new Map(obsFile.map((o) => [o.id, o]));
    const notes = section(/^## Divergence notes/);
    for (const s of steps()) {
        const d = div.get(s.n);
        const exp = /^Expected \(class ([RPG])\): (.*)$/m.exec(s.body);
        if (!exp) {
            if (!d) {
                r.notes.push(`step ${s.n}: setup/admin/gap step, no status`);
            }
            continue;
        }
        if (!d) {
            r.fails.push(`step ${s.n}: has Expected line but no row in the Divergence notes table`);
            continue;
        }
        const id = d.id;
        const o = oracle.get(id);
        const b = built.get(id);
        if (!o) {
            r.fails.push(`${id}: not in the evidence JSON`);
            continue;
        }
        if (parity.get(id)?.klass !== exp[1] || d.klass !== exp[1]) {
            r.fails.push(`${id}: class README step ${exp[1]} / table ${d.klass} / CLERK_PARITY ${parity.get(id)?.klass}`);
        }
        const status = /`([A-Z_]+)`/.exec(exp[2])?.[1];
        const codes = [...exp[2].replace(/Recorded live divergence[\s\S]*$/, '').matchAll(/ERR-\d\d/g)].map((x) => x[0]);
        const fixtureStatus = o.fixture ?? b?.expected?.s ?? o.plain;
        const liveStatus = b?.claim_status ?? o.plain;
        if (DIVERGENT.has(id)) {
            const recordedLive = b.claim_status;
            if (status !== fixtureStatus) {
                r.fails.push(`${id}: README expected ${status}, fixture ${fixtureStatus}`);
            }
            if (!new RegExp(`fixture expects \`${fixtureStatus}\``).test(s.body)) {
                r.fails.push(`${id}: step text does not state the fixture expectation ${fixtureStatus}`);
            }
            if (!new RegExp(`live API answered \`${recordedLive}\``).test(s.body)) {
                r.fails.push(`${id}: step text does not state the recorded live status ${recordedLive}`);
            }
            if (d.expected !== fixtureStatus || d.recorded !== recordedLive) {
                r.fails.push(`${id}: Divergence table expected/recorded (${d.expected} / ${d.recorded}) != ${fixtureStatus} / ${recordedLive}`);
            }
        } else {
            const want = o.fixture ?? liveStatus;
            if (status !== want) {
                r.fails.push(`${id}: README expected ${status}, fixture/evidence ${want}`);
            }
            if (b && b.claim_status !== status && !(b.label === 'MODULE-MATCH' && false)) {
                r.fails.push(`${id}: README expected ${status}, recorded live ${b.claim_status}`);
            }
            if (d.expected !== status) {
                r.fails.push(`${id}: Divergence table expected ${d.expected} != step text ${status}`);
            }
            const wantCodes = o.fixtureErr ?? b?.err_codes ?? o.plainErr ?? [];
            if ([...codes].sort().join() !== [...wantCodes].sort().join()) {
                r.fails.push(`${id}: README error codes [${codes}] != oracle [${wantCodes}]`);
            }
        }
        // Observed: step text, table and observed.json must agree.
        const obsStep = /^Observed in the capture of [\d-]+: `([A-Z_]+)`/m.exec(s.body)?.[1];
        const observedTable = /^([A-Z_]+)/.exec(d.observed)?.[1];
        const rec = obsById.get(id);
        if (!obsStep || obsStep !== observedTable || (rec && rec.observedStatus !== obsStep)) {
            r.fails.push(`${id}: observed status disagrees: step ${obsStep}, table ${observedTable}, observed.json ${rec?.observedStatus}`);
        }
        if (obsStep && status && obsStep !== status && !DIVERGENT.has(id)) {
            if (!new RegExp(`\\*\\*${id}\\*\\* \\(step ${s.n}\\)[^\\n]*Observed here: \`${obsStep}\``).test(notes)) {
                r.fails.push(`${id}: observed ${obsStep} differs from expected ${status} and is not disclosed in Divergence notes`);
            }
            r.notes.push(`${id}: observed ${obsStep} != expected ${status} (disclosed in README)`);
        }
        if (DIVERGENT.has(id) && !new RegExp(`\\*\\*${id}\\*\\* \\(step ${s.n}\\)[\\s\\S]*Observed here`).test(notes)) {
            r.fails.push(`${id}: no "Observed here" statement in Divergence notes`);
        }
    }
    for (const id of DIVERGENT) {
        if (![...div.values()].some((v) => v.id === id)) {
            r.fails.push(`${id}: divergent scenario missing from Divergence table`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 5
export function c5_coverage() {
    const r = res();
    const parity = parityRows();
    const rows = tableByHeader(['Id', 'Patient', 'Class', 'Coverage']).map((x) => ({ id: x[0], patient: x[1], klass: x[2], cov: x[3] }));
    if (parity.length !== 57) {
        r.fails.push(`CLERK_PARITY.md has ${parity.length} rows, plan says 57`);
    }
    const seen = new Map();
    for (const x of rows) {
        seen.set(x.id, (seen.get(x.id) ?? 0) + 1);
    }
    for (const p of parity) {
        const n = seen.get(p.id) ?? 0;
        if (n !== 1) {
            r.fails.push(`${p.id}: appears ${n} times in the coverage table`);
            continue;
        }
        const x = rows.find((y) => y.id === p.id);
        if (x.klass !== p.klass) {
            r.fails.push(`${p.id}: class ${x.klass} != ${p.klass}`);
        }
        if (x.patient !== p.patient) {
            r.fails.push(`${p.id}: patient ${x.patient} != ${p.patient}`);
        }
        if (!/^(Captured, step \d\d|Same mechanism as|Outside OpenEMR|Gap by design)/.test(x.cov)) {
            r.fails.push(`${p.id}: coverage cell has no recognised category: ${x.cov.slice(0, 40)}`);
        }
        if (p.klass === 'G' && !/Gap by design|gap by design/.test(x.cov)) {
            r.fails.push(`${p.id}: G row not described as gap`);
        }
        if (p.klass === 'P' && /^Same mechanism/.test(x.cov)) {
            r.fails.push(`${p.id}: P row described as same mechanism`);
        }
    }
    for (const x of rows) {
        if (!parity.some((p) => p.id === x.id)) {
            r.fails.push(`${x.id}: in README table but not in CLERK_PARITY.md`);
        }
    }
    const cnt = { R: 0, P: 0, G: 0 };
    parity.forEach((p) => cnt[p.klass]++);
    const claim = /has 57 scenario rows \((\d+) R reproducible, (\d+) P partial, (\d+) G gap\)/.exec(text(README));
    if (!claim || Number(claim[1]) !== cnt.R || Number(claim[2]) !== cnt.P || Number(claim[3]) !== cnt.G) {
        r.fails.push(`README class counts ${claim?.slice(1)} != computed ${JSON.stringify(cnt)}`);
    }
    // Cross-reference: "Captured, step NN" must point at a step whose id equals the row; "(step NN)" refs must match captured rows.
    const div = divergenceTable();
    const captured = new Map();
    for (const x of rows) {
        const m = /^Captured, step (\d\d)/.exec(x.cov);
        if (m) {
            captured.set(x.id, m[1]);
            const stepId = div.get(m[1])?.id;
            const special = { S41: '21' };
            const alsoOk = (x.id === 'S41' && m[1] === '21');
            if (stepId !== x.id && !alsoOk) {
                r.fails.push(`${x.id}: says captured at step ${m[1]}, which is ${stepId ?? 'a step with no id'}`);
            }
        }
    }
    for (const x of rows) {
        const m = /(?:Same mechanism as|equals) ([A-Z0-9-]+) \(step (\d\d)\)/.exec(x.cov);
        if (m && captured.get(m[1]) !== m[2]) {
            r.fails.push(`${x.id}: refers to ${m[1]} at step ${m[2]}, but ${m[1]} is captured at ${captured.get(m[1])}`);
        }
    }
    r.notes.push(`${rows.length} README rows vs ${parity.length} CLERK_PARITY rows; ${JSON.stringify(cnt)}`);
    return r;
}

// ---------------------------------------------------------------- criterion 6
export function c6_secrets() {
    const r = res();
    const names = ['OMNISYN_INTEGRATION_KEY', 'OMNISYN_INTEGRATION_ID', 'OMNISYN_BASE_URL', 'DOKPLOY_API_KEY', 'DOKPLOY_URL', 'OPENEMR_ADMIN_PASSWORD'];
    const secrets = [];
    for (const n of names) {
        const v = process.env[n];
        if (v) {
            secrets.push({ label: `env:${n}`, value: v });
        } else {
            r.notes.push(`env ${n} not set, not scanned`);
        }
    }
    const envFile = '/home/ubuntu/workspace/omnisyn-poc-local/walkthrough.env';
    if (existsSync(envFile)) {
        for (const line of readFileSync(envFile, 'utf8').split('\n')) {
            if (/^OMNISYN_INTEGRATION_KEY=/.test(line)) {
                const v = line.replace(/^OMNISYN_INTEGRATION_KEY=/, '').trim().replace(/^['"]|['"]$/g, '');
                if (v) {
                    secrets.push({ label: 'walkthrough.env:OMNISYN_INTEGRATION_KEY', value: v });
                }
                break;
            }
        }
    } else {
        r.notes.push('walkthrough.env not readable, not scanned');
    }
    const files = walk(WALK);
    for (const f of files) {
        const body = readFileSync(f).toString('latin1');
        const rel = relative(REPO, f);
        for (const s of secrets) {
            if (body.includes(Buffer.from(s.value, 'utf8').toString('latin1'))) {
                r.fails.push(`${rel}: contains the value of ${s.label} (value not shown)`);
            }
        }
        if (/eyJ[A-Za-z0-9_-]{8,}/.test(body)) {
            r.fails.push(`${rel}: JWT-shaped string`);
        }
        if (/Bearer\s+[A-Za-z0-9._~+\/=-]{8,}/.test(body)) {
            r.fails.push(`${rel}: Bearer token`);
        }
        if (/x-omnisyn[\w-]*\s*[:=]\s*\S/i.test(body)) {
            r.fails.push(`${rel}: x-omnisyn header value`);
        }
        if (/x-omnisyn/i.test(body)) {
            r.notes.push(`${rel}: mentions x-omnisyn without a value (informational)`);
        }
    }
    r.notes.push(`${files.length} files scanned against ${secrets.length} secret values: ${secrets.map((s) => s.label).join(', ')}`);
    return r;
}

// ---------------------------------------------------------------- criterion 8
export function c8_cleanup() {
    const r = res();
    const src = text(README);
    const sec = section(/^Cleanup$|^## Cleanup/i) || section(/Cleanup/);
    if (!/^## Cleanup/m.test(src)) {
        r.fails.push('no "## Cleanup" heading');
    }
    if (!sec.includes('`RESET DEMO`')) {
        r.fails.push('Cleanup section lacks the typed confirmation `RESET DEMO`');
    }
    if (!sec.includes(TEARDOWN)) {
        r.fails.push('Cleanup section lacks the exact teardown command');
    }
    if (!/encounter/i.test(sec) || !/billing/i.test(sec)) {
        r.fails.push('Cleanup section does not say scenarios write encounters and billing rows');
    }
    if (!/(?:Group F|group F)[^\n]*(skipped|not captured)/.test(src)) {
        r.fails.push('README does not say what happens to group F without an admin login');
    }
    return r;
}

// ---------------------------------------------------------------- criterion 10
export function c10_size() {
    const r = res();
    const files = readdirSync(SHOTS).filter((f) => f.endsWith('.png'));
    const sizes = files.map((f) => statSync(join(SHOTS, f)).size);
    const max = Math.max(...sizes);
    const total = sizes.reduce((a, b) => a + b, 0);
    const over = files.filter((f, i) => sizes[i] > 400 * 1024);
    if (over.length) {
        r.fails.push(`over 400 KB: ${over.join(', ')}`);
    }
    const m = /There are (\d+) PNG files; the largest is (\d+) KB and together they are (\d+) KB/.exec(text(README));
    if (!m) {
        r.fails.push('README does not state count/max/total');
        return r;
    }
    const ok = (claimed, bytes) => [1024, 1000].some((u) => [Math.round, Math.floor, Math.ceil].some((fn) => fn(bytes / u) === claimed));
    if (Number(m[1]) !== files.length) {
        r.fails.push(`README says ${m[1]} PNGs, found ${files.length}`);
    }
    if (!ok(Number(m[2]), max)) {
        r.fails.push(`README max ${m[2]} KB, computed ${max} bytes (${(max / 1024).toFixed(1)} KiB)`);
    }
    if (!ok(Number(m[3]), total)) {
        r.fails.push(`README total ${m[3]} KB, computed ${total} bytes (${(total / 1024).toFixed(1)} KiB)`);
    }
    r.notes.push(`max ${max} bytes, total ${total} bytes, ${files.length} files`);
    return r;
}

// ---------------------------------------------------------------- criterion 11
export function c11_license_and_spelling() {
    const r = res();
    const mjs = [
        ...walk(join(WALK, 'capture')).filter((f) => f.endsWith('.mjs')),
        ...walk(OWN_DIR).filter((f) => f.endsWith('.mjs')),
    ];
    for (const f of mjs) {
        const head = text(f).slice(0, 1500);
        const m = /@license\s+(.*)/.exec(head);
        if (!m || m[1].trim() !== STANDARD_LICENSE) {
            r.fails.push(`${relative(REPO, f)}: @license missing or not the standard value`);
        }
    }
    r.notes.push(`${mjs.length} .mjs files with license header checked`);
    let cs = null;
    for (const cmd of [['codespell', ['--version']], ['python3', ['-m', 'codespell_lib', '--version']]]) {
        try {
            cs = cmd;
            execFileSync(cmd[0], cmd[1], { stdio: 'pipe' });
            break;
        } catch {
            cs = null;
        }
    }
    if (!cs) {
        r.notes.push('codespell not installed on this host: spelling NOT checked');
    } else {
        try {
            execFileSync(cs[0], cs[0] === 'codespell' ? ['--config', join(REPO, '.codespellrc'), WALK] : ['-m', 'codespell_lib', WALK], { stdio: 'pipe' });
        } catch (e) {
            r.fails.push(`codespell: ${String(e.stdout ?? e.message).slice(0, 500)}`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 12
export function c12_scope() {
    const r = res();
    const out = execFileSync('git', ['-C', REPO, 'status', '--porcelain', '-uall'], { encoding: 'utf8' });
    const allowed = [
        'docs/omnisyn/walkthrough/',
        'interface/modules/custom_modules/oe-module-omnisyn/README.md',
        'tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/',
        'docs/work/omnisyn-test-walkthrough/',
    ];
    const lines = out.split('\n').filter(Boolean);
    for (const l of lines) {
        const p = l.slice(3).replace(/^"|"$/g, '');
        if (!allowed.some((a) => p === a || p.startsWith(a))) {
            r.fails.push(`path outside allowed set: ${l}`);
        }
        if (p.includes('/node_modules/')) {
            r.fails.push(`node_modules is not ignored: ${p}`);
        }
    }
    const base = execFileSync('git', ['-C', REPO, 'merge-base', 'HEAD', 'master'], { encoding: 'utf8' }).trim();
    const committed = execFileSync('git', ['-C', REPO, 'diff', '--name-only', base, 'HEAD'], { encoding: 'utf8' }).split('\n').filter(Boolean);
    for (const p of committed) {
        if (!allowed.some((a) => p === a || p.startsWith(a))) {
            r.fails.push(`committed path outside allowed set: ${p}`);
        }
    }
    const diff = execFileSync('git', ['-C', REPO, 'diff', '-U0', base, '--', 'interface/modules/custom_modules/oe-module-omnisyn/README.md'], { encoding: 'utf8' });
    const changed = diff.split('\n').filter((l) => /^[+-][^+-]/.test(l));
    if (changed.length !== 2 || !changed[1].includes('docs/omnisyn/walkthrough/README.md')) {
        r.fails.push(`module README diff is not a single-line pointer change (${changed.length} changed lines)`);
    }
    if (!/Demo scenarios/.test(execFileSync('git', ['-C', REPO, 'diff', '-U12', base, '--', 'interface/modules/custom_modules/oe-module-omnisyn/README.md'], { encoding: 'utf8' }))) {
        r.fails.push('module README change is not inside the "Demo scenarios" section');
    }
    r.notes.push(`${lines.length} status lines checked`);
    return r;
}

// ---------------------------------------------------------------- capture script, static
export function c9s_capture_static() {
    const r = res();
    const src = text(join(WALK, 'capture', 'capture.mjs'));
    const envUses = [...src.matchAll(/process\.env\.([A-Z0-9_]+)/g)].map((x) => x[1]);
    const allowed = new Set(['OPENEMR_BASE_URL', 'OPENEMR_DEMO_PASSWORD', 'OPENEMR_ADMIN_USER', 'OPENEMR_ADMIN_PASSWORD', 'PLAYWRIGHT_CHROMIUM_PATH', 'CAPTURE_ONLY']);
    for (const n of new Set(envUses)) {
        if (!allowed.has(n)) {
            r.fails.push(`reads unexpected env variable ${n}`);
        }
    }
    if (/process\.env\[|process\.env\s*[,)=;]|\{[^}]*\}\s*=\s*process\.env/.test(src)) {
        r.fails.push('accesses process.env dynamically');
    }
    if (/OMNISYN_INTEGRATION_KEY|OMNISYN_INTEGRATION_ID|DOKPLOY/.test(src)) {
        r.fails.push('mentions OmniSyn/Dokploy secret variable names');
    }
    if (!/^import /m.test(src) || /from\s+'(?!node:|playwright-core)/.test(src)) {
        r.notes.push('imports beyond node: builtins and playwright-core');
    }
    // Secret-holding identifiers must not appear in output calls.
    const holders = ['demoPassword', 'adminPassword'];
    for (const [i, line] of src.split('\n').entries()) {
        if (/(log\(|stdout\.write|stderr\.write|console\.)/.test(line) && holders.some((h) => line.includes(h))) {
            r.fails.push(`line ${i + 1}: password variable referenced in an output call`);
        }
    }
    const typedKey = /fill\([^)]*(integration_key|key)['"]/i.test(src);
    if (typedKey) {
        r.fails.push('script types into a key field');
    }
    // Restore base URL in finally.
    const fo = /async function runFailOpen[\s\S]*?\n}\n/.exec(src)?.[0] ?? '';
    const fin = /\} finally \{\s*\n\s*if \(!\(await restoreBaseUrl\(page, settingsUrl, original\)\)\)/.test(fo);
    if (!fin) {
        r.fails.push('runFailOpen does not call restoreBaseUrl(original) in a finally block');
    }
    // No network before the usage check: usage exit(2) must precede first goto / launch.
    const exit2 = src.indexOf('process.exit(2)');
    const firstNet = Math.min(...['chromium.launch', '.goto(', 'fetch('].map((s) => { const i = src.indexOf(s); return i < 0 ? Infinity : i; }));
    if (exit2 < 0 || exit2 > firstNet) {
        r.fails.push('usage exit(2) does not precede the first browser/network call');
    }
    return r;
}

// ---------------------------------------------------------------- error codes observed (run last)
export function c4b_error_codes_observed() {
    const r = res();
    const observed = new Map(JSON.parse(readFileSync(join(WALK, 'capture', 'observed.json'), 'utf8')).observed.map((o) => [o.id, o]));
    const div = divergenceTable();
    const src = text(README);
    const heading = /^#{2,3} .*(what was and was not checked|not observed).*$/im.exec(src);
    let disclosure = '';
    if (heading) {
        const rest = src.slice(heading.index + heading[0].length);
        disclosure = rest.split(/^#{2,3} /m)[0];
    } else {
        r.notes.push('README has no heading matching "what was and was not checked" or "not observed"');
    }
    for (const s of steps()) {
        const exp = /^Expected \(class [RPG]\): (.*)$/m.exec(s.body);
        const id = div.get(s.n)?.id;
        if (!exp || !id) {
            continue;
        }
        const codes = [...exp[1].replace(/Recorded live divergence[\s\S]*$/, '').matchAll(/ERR-\d\d/g)].map((x) => x[0]);
        const got = observed.get(id)?.observedErrors ?? [];
        for (const code of codes) {
            if (got.includes(code)) {
                continue;
            }
            const disclosed = heading && (new RegExp(`\\b${id}\\b`).test(disclosure) || new RegExp(`step ${s.n}\\b`, 'i').test(disclosure)) && disclosure.includes(code);
            if (!disclosed) {
                r.fails.push(`step ${s.n} ${id}: expected ${code} is not in observed.json observedErrors [${got}] and is not named under the "not observed" disclosure${heading ? '' : ' (disclosure section missing)'}`);
            }
        }
    }
    return r;
}

export const CHECKS = [
    ['1', 'checks.mjs:c1_links', c1_links],
    ['2', 'checks.mjs:c2_screenshots', c2_screenshots],
    ['4', 'checks.mjs:c4_expected_status', c4_expected_status],
    ['5', 'checks.mjs:c5_coverage', c5_coverage],
    ['6', 'checks.mjs:c6_secrets', c6_secrets],
    ['8', 'checks.mjs:c8_cleanup', c8_cleanup],
    ['10', 'checks.mjs:c10_size', c10_size],
    ['11', 'checks.mjs:c11_license_and_spelling', c11_license_and_spelling],
    ['12', 'checks.mjs:c12_scope', c12_scope],
    ['9 (static part)', 'checks.mjs:c9s_capture_static', c9s_capture_static],
    ['4 (error codes)', 'checks.mjs:c4b_error_codes_observed', c4b_error_codes_observed],
];
