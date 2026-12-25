/**
 * Acceptance checks for group K of the OmniSyn walkthrough (plan docs/work/omnisyn-walkthrough-refresh/plan.md, criteria
 * 2 to 14). Counts, groups and ids come from capture/scenarios.json; observed values come from capture/observed.json, the
 * README and the PNG folder. Until the capture has run, the checks on observed.json values and PNGs fail with a message
 * that names the missing artifact. Secret values are read from the process environment only and are never printed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { execFileSync } from 'node:child_process';
import { readFileSync, readdirSync, existsSync, statSync } from 'node:fs';
import { join, relative, dirname } from 'node:path';
import { Buffer } from 'node:buffer';
import process from 'node:process';
import { pathToFileURL } from 'node:url';
import {
    REPO, WALK, README, SHOTS, DROPDOWN_SHOTS, START_SHOTS, CAPTURE, MODULE, text, json, walk, section, steps, tableByHeader,
    scenarioSteps, observedRecords, BASE_STEPS, K_GROUP, K_END, L_GROUP, kRows, lRows, PLAN_COMMIT, pngInfo, printoutPlan,
} from './lib.mjs';

const DEMO_SCENARIOS = join(MODULE, 'data', 'demo_scenarios.json');
const TRAIL_SCENARIO = 'S01';
const HELD_SCENARIO = 'S34';
const PRINT_EVENT = 'omnisyn-estimate-print';
const KEY_ALIASES = {
    claimType: ['claimTypeSent', 'claimType', 'claimTypeValue', 'claimTypeUsed', 'claimTypeSelected'],
    careSetting: ['careSettingSent', 'careSetting', 'careSettingValue', 'careSettingUsed', 'careSettingSelected'],
    total: ['total', 'panelTotal', 'claimableTotal'],
    bill: ['bill', 'panelBill', 'saveCheckBill'],
    printout: ['printoutText', 'printout', 'printText', 'printoutHtml'],
    buttonConfirm: ['printConfirmAttribute', 'buttonConfirmText', 'dataConfirmText', 'confirmTextAttribute', 'printConfirmAttr'],
};

function res() {
    return { fails: [], notes: [] };
}

// ---------------------------------------------------------------- helpers
function sh(args) {
    try {
        return execFileSync('git', ['-C', REPO, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'], maxBuffer: 64 * 1024 * 1024 });
    } catch {
        return null;
    }
}

function* objects(v) {
    if (v && typeof v === 'object') {
        yield v;
        for (const x of Array.isArray(v) ? v : Object.values(v)) {
            yield* objects(x);
        }
    }
}

function* leaves(v) {
    if (v && typeof v === 'object') {
        for (const x of Array.isArray(v) ? v : Object.values(v)) {
            yield* leaves(x);
        }
    } else if (v !== null && v !== undefined) {
        yield v;
    }
}

function pick(o, names) {
    for (const n of names) {
        if (o && o[n] !== undefined && o[n] !== null) {
            return o[n];
        }
    }
    return undefined;
}

/** Number of an amount shown as "2,200", "S$2,200.00" or 2200; null if it is not one. */
function num(v) {
    if (typeof v === 'number') {
        return v;
    }
    const s = String(v ?? '').replace(/[S$,\s]/g, '');
    return /^-?\d+(\.\d+)?$/.test(s) ? Number(s) : null;
}

function hasAmount(t, amount) {
    const cleaned = String(t).replace(/(\d),(\d)/g, '$1$2');
    return new RegExp(`(?<![\\d.])${String(amount).replace('.', '\\.')}(?:\\.0+)?(?![\\d])`).test(cleaned);
}

function obsMap() {
    return new Map(observedRecords().observed.map((o) => [o.id, o]));
}

/** Role -> scenarios.json row of group K, by system, screen and slug words (plan section 2.2). */
export function roles() {
    const k = kRows();
    const clerk = k.filter((s) => s.system === 'openemr-clerk');
    const back = (screen) => k.filter((s) => s.system === 'omnisyn-backoffice' && s.screen === screen);
    const find = (list, re, not = null) => list.find((s) => re.test(s.slug) && !(not && not.test(s.slug)));
    const claims = back(4);
    return {
        dropdown: find(clerk, /dropdown/),
        check: find(clerk, /check/, /held|dropdown|print|saved?|reopen/),
        printBefore: find(clerk, /print/, /audit|check/),
        saveReopen: find(clerk, /save|reopen/, /print/),
        checkPrintSaved: clerk.find((x) => /check/.test(x.slug) && /print|saved/.test(x.slug) && !/held|dropdown/.test(x.slug)),
        auditLog: k.find((s) => s.system === 'openemr-admin'),
        held: find(clerk, /held/),
        claimsList: claims[0],
        claimDetail: claims.length > 1 ? claims[claims.length - 1] : undefined,
        queue: back(6)[0],
        audit: back(3)[0],
    };
}

function record(id, r) {
    const o = obsMap().get(id);
    if (!o) {
        r.fails.push(`observed.json has no record for ${id} (the capture of group K has not run)`);
    }
    return o;
}

function scenarioRow(id) {
    return scenarioSteps().find((s) => s.id === id);
}

function demoScenario(id) {
    return json(DEMO_SCENARIOS).scenarios.find((s) => s.id === id);
}

/**
 * Claim reference, panel Bill and panel total of a Check record (explicit fields, else the panel text). The redesigned
 * panel shows "Bill S$n" in its header and, only when MAF applies, a "Claimable total S$n" line; total is the
 * settlement total (the Claimable total when shown, else the Bill). The old "Known total" is not on the panel.
 */
function panelOf(o, r, label) {
    const t = String(o.observedText ?? '');
    const refText = /Claim (CLM-\d+)/.exec(t)?.[1];
    const billText = /(?:^|\s)Bill S\$([\d,]+(?:\.\d+)?)/.exec(t)?.[1];
    const claimableText = /Claimable total S\$([\d,]+(?:\.\d+)?)/.exec(t)?.[1];
    const ref = o.claimRef ?? refText;
    const bill = num(pick(o, KEY_ALIASES.bill) ?? billText);
    // Strict total: an explicit recorded field, else the "Claimable total S$n" line. Only when neither exists may the total
    // equal the Bill (no MAF line), and then only if the whole panel text was captured: observedText is cut at 1500 chars,
    // so a text of 1490+ chars could hide a "Claimable total" line after the cut; that case needs an explicit field. The
    // fallback also needs "Total accounted for S$n" equal to the Bill and no "Claimable total" anywhere in the text.
    let total = num(pick(o, KEY_ALIASES.total) ?? claimableText);
    let totalNote = '';
    if (total === null) {
        const accounted = num(/Total accounted for S\$([\d,]+(?:\.\d+)?)/.exec(t)?.[1]);
        if (t.length >= 1490) {
            totalNote = ' (observedText is truncated, so the Bill cannot stand in for the total: record an explicit total field)';
        } else if (t.includes('Claimable total')) {
            totalNote = ' (observedText has "Claimable total" without a readable amount)';
        } else if (accounted === null || bill === null || accounted !== bill) {
            totalNote = ` (no "Total accounted for S$n" equal to the Bill: accounted ${accounted}, Bill ${bill})`;
        } else {
            total = bill;
        }
    }
    if (o.claimRef !== undefined && refText !== undefined && o.claimRef !== refText) {
        r.fails.push(`${label}: claimRef ${o.claimRef} differs from the "Claim ..." in observedText ${refText}`);
    }
    if (total === null) {
        r.fails.push(`${label}: no panel total recorded (fields ${KEY_ALIASES.total.join('/')} or "Claimable total S$n" / "Bill S$n" in observedText)${totalNote}`);
    }
    if (bill === null) {
        r.fails.push(`${label}: no panel Bill recorded (fields ${KEY_ALIASES.bill.join('/')} or "Bill S$n" in observedText)`);
    }
    return { ref, total, bill, status: o.observedStatus };
}

function lineFees(o) {
    return (o?.lines ?? []).filter((l) => !l.deleted).map((l) => num(l.fee));
}

function sum(a) {
    return a.reduce((x, y) => x + (y ?? 0), 0);
}

// ---------------------------------------------------------------- criterion 2: rows
export function k2_rows() {
    const r = res();
    const scen = scenarioSteps();
    const k = kRows();
    if (scen.length < K_END) {
        r.fails.push(`scenarios.json has ${scen.length} steps, expected at least ${K_END} (${BASE_STEPS} + the ${K_END - BASE_STEPS} group K rows)`);
    }
    const ids = new Map();
    scen.forEach((s) => ids.set(s.id, (ids.get(s.id) ?? 0) + 1));
    const listed = new Set(json(DEMO_SCENARIOS).scenarios.map((s) => s.id));
    for (const s of k) {
        if (s.group !== K_GROUP) {
            r.fails.push(`step ${s.n} (${s.id}): group ${s.group}, rows ${BASE_STEPS + 1} to ${K_END} must be group ${K_GROUP}`);
        }
        if (ids.get(s.id) !== 1) {
            r.fails.push(`step ${s.n}: id ${s.id} is used ${ids.get(s.id)} times`);
        }
        if (listed.has(s.id)) {
            r.fails.push(`step ${s.n}: id ${s.id} is a demo scenario id`);
        }
        if ('expected' in s) {
            r.fails.push(`step ${s.n} (${s.id}): group K row carries an expected key`);
        }
        if (s.kind === 'fee') {
            r.fails.push(`step ${s.n} (${s.id}): group K row has kind fee`);
        }
    }
    // group K is only steps 68 to K_END: no K row elsewhere, and every row after K_END is group L (rows of L: checks-l.mjs)
    for (const s of scen) {
        if (s.group === K_GROUP && !(Number(s.n) > BASE_STEPS && Number(s.n) <= K_END)) {
            r.fails.push(`step ${s.n} (${s.id}): group ${K_GROUP} outside steps ${BASE_STEPS + 1} to ${K_END}`);
        }
    }
    for (const s of lRows(scen)) {
        if (s.group !== L_GROUP) {
            r.fails.push(`step ${s.n} (${s.id}): group ${s.group}, rows after step ${K_END} must be group ${L_GROUP}`);
        }
    }
    // rows 1 to 67 keep id, slug, group, kind, system and expected of the committed file
    const old = sh(['show', `${PLAN_COMMIT}:docs/omnisyn/walkthrough/capture/scenarios.json`]);
    if (old === null) {
        r.notes.push(`git cannot read ${PLAN_COMMIT}: the byte-identity of rows 1 to ${BASE_STEPS} was NOT compared`);
    } else {
        const was = JSON.parse(old).steps;
        was.slice(0, BASE_STEPS).forEach((w, i) => {
            const c = scen[i];
            const pick5 = (x) => JSON.stringify([x?.id, x?.slug, x?.group, x?.kind, x?.system, x?.expected ?? null]);
            if (pick5(c) !== pick5(w)) {
                r.fails.push(`row ${i + 1} changed: ${pick5(c)} vs committed ${pick5(w)}`);
            }
        });
        if (was.length < BASE_STEPS) {
            r.fails.push(`${PLAN_COMMIT} has only ${was.length} steps`);
        }
    }
    // the roles of the trail exist, in an order that matches the story
    const ro = roles();
    for (const [name, row] of Object.entries(ro)) {
        if (!row) {
            r.fails.push(`no group K row plays the role "${name}" (see plan section 2.2)`);
        }
    }
    const n = (x) => Number(x?.n ?? NaN);
    const order = [['dropdown', 'check'], ['check', 'printBefore'], ['printBefore', 'saveReopen'], ['saveReopen', 'checkPrintSaved'], ['checkPrintSaved', 'auditLog'],
        ['auditLog', 'held'], ['held', 'claimsList'], ['claimsList', 'claimDetail'], ['claimDetail', 'queue'], ['queue', 'audit']];
    for (const [a, b] of order) {
        if (ro[a] && ro[b] && !(n(ro[a]) < n(ro[b]))) {
            r.fails.push(`role ${a} (step ${ro[a].n}) must come before ${b} (step ${ro[b].n})`);
        }
    }
    for (const x of k.filter((s) => s.system === 'omnisyn-backoffice')) {
        if (ro.held && n(x) < n(ro.held)) {
            r.fails.push(`back-office step ${x.n} comes before the held check (step ${ro.held.n})`);
        }
    }
    if (ro.dropdown && !(ro.dropdown.slug.includes(TRAIL_SCENARIO.toLowerCase()) || ro.dropdown.scenario === TRAIL_SCENARIO)) {
        r.fails.push(`dropdown step ${ro.dropdown.n} does not name ${TRAIL_SCENARIO} (slug or scenario field)`);
    }
    if (ro.held && !(ro.held.slug.includes(HELD_SCENARIO.toLowerCase()) || ro.held.scenario === HELD_SCENARIO)) {
        r.fails.push(`held step ${ro.held.n} does not name ${HELD_SCENARIO} (slug or scenario field)`);
    }
    r.notes.push(`${k.length} group K rows: ${k.map((s) => `${s.n}=${s.slug}`).join(', ')}`);
    return r;
}

// ---------------------------------------------------------------- criterion 3: allow-list helper
const web = await import(pathToFileURL(join(CAPTURE, 'omnisyn-web.mjs')).href).catch((e) => ({ loadError: e instanceof Error ? e.message : 'unknown' }));
const WANT_ALLOWED = ['/login', '/registries', '/audit', '/queue', '/elog', '/claims'];
const REFUSED = ['/provider', '/sim/plugin', '/integrations', '/ops', '/claimsx', '/claims-admin', '/providers'];

export function k3_allow_list_helper() {
    const r = res();
    if (web.loadError !== undefined || typeof web.assertAllowedUrl !== 'function') {
        r.fails.push(`omnisyn-web.mjs cannot be imported offline: ${web.loadError ?? 'assertAllowedUrl is not exported'}`);
        return r;
    }
    if (JSON.stringify(web.ALLOWED_PATHS) !== JSON.stringify(WANT_ALLOWED)) {
        r.fails.push(`ALLOWED_PATHS is ${JSON.stringify(web.ALLOWED_PATHS)}, expected ${JSON.stringify(WANT_ALLOWED)}`);
    }
    const base = 'http://omnisyn.test:3201';
    for (const p of [...WANT_ALLOWED, '/claims/CLM-1', '/audit/x']) {
        try {
            web.assertAllowedUrl(p, base);
        } catch {
            r.fails.push(`${p} is refused, it must pass`);
        }
    }
    for (const p of REFUSED) {
        try {
            web.assertAllowedUrl(p, base);
            r.fails.push(`${p} passes the allow-list, it must throw`);
        } catch {
            // refused, as required
        }
    }
    try {
        web.assertAllowedUrl('http://elsewhere.test/claims', base);
        r.fails.push('another origin passes the allow-list');
    } catch {
        // refused
    }
    for (const name of ['openClaims', 'searchClaim', 'openClaim']) {
        if (typeof web.OmniSynWeb?.prototype?.[name] !== 'function') {
            r.fails.push(`OmniSynWeb has no ${name} helper`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- recapture (a): no PNG lost, the set is complete, each is a valid PNG under 400 KiB
const MAX_PNG_BYTES = 400 * 1024;
const WALK_REL = 'docs/omnisyn/walkthrough';

/** `git diff --name-status` of the two picture folders against the plan commit, or null when git cannot read it. */
function diffAgainstPlan() {
    if (sh(['cat-file', '-e', `${PLAN_COMMIT}^{commit}`]) === null) {
        return null;
    }
    return sh(['diff', '--name-status', '--no-renames', PLAN_COMMIT, '--', `${WALK_REL}/screenshots`, `${WALK_REL}/screenshots-dropdown`, `${WALK_REL}/screenshots-start`, `${WALK_REL}/omnisyn-walkthrough.pdf`]) ?? '';
}

export function k14_existing_untouched(paths = {}) {
    const r = res();
    const shotsDir = paths.shots ?? SHOTS;
    const ddDir = paths.dropdownShots ?? DROPDOWN_SHOTS;
    const startDir = paths.startShots ?? START_SHOTS;
    const diff = paths.diff !== undefined ? paths.diff : diffAgainstPlan();
    if (diff === null) {
        r.notes.push(`git cannot read ${PLAN_COMMIT}: deleted or renamed PNGs NOT verified`);
    } else {
        for (const l of diff.split('\n').filter(Boolean)) {
            const [st, p] = l.split('\t');
            if (st === 'D' || st.startsWith('R')) {
                r.fails.push(`${st} ${p}: a PNG or the PDF of the plan commit ${PLAN_COMMIT} was deleted or renamed (modification is allowed, deletion and rename are not)`);
            }
        }
    }
    // the file names of steps 1 to 78: exactly an input and an output per step
    const stepsAll = paths.steps ?? scenarioSteps();
    const steps78 = stepsAll.slice(0, K_END);
    if (steps78.length !== K_END) {
        r.fails.push(`scenarios.json has ${steps78.length} steps up to the end of group K, expected ${K_END}`);
    }
    // the steps after K_END (group L) add an input and an output picture each; their rows and pictures are pinned in checks-l.mjs
    const stepsL = lRows(stepsAll);
    const files = new Set(existsSync(shotsDir) ? readdirSync(shotsDir) : []);
    const plan = paths.plan ?? printoutPlan();
    const want = new Set();
    for (const s of steps78) {
        for (const kind of ['input', 'output']) {
            want.add(`${s.n}-${s.slug}-${kind}.png`);
        }
    }
    for (const x of plan.need) {
        want.add(x.file);
    }
    for (const s of stepsL) {
        for (const kind of ['input', 'output']) {
            want.add(`${s.n}-${s.slug}-${kind}.png`);
        }
    }
    for (const name of want) {
        if (!files.has(name)) {
            r.fails.push(`screenshots/${name} is missing`);
        }
    }
    for (const f of files) {
        if (f.endsWith('.png') && !want.has(f)) {
            r.fails.push(`screenshots/${f} is not expected: two PNGs per step plus a printout for each step 05 to 67 whose first panel shows the Print button and which has no skip reason`);
        }
    }
    const nPng = [...files].filter((f) => f.endsWith('.png')).length;
    if (nPng !== want.size) {
        r.fails.push(`screenshots/ holds ${nPng} PNG files, expected ${want.size} (${(steps78.length + stepsL.length) * 2} step files + ${plan.need.length} printouts)`);
    }
    // the README shows each printout image under its own step
    const readmeSrc = paths.readme !== undefined ? readFileSync(paths.readme, 'utf8') : text(README);
    for (const x of plan.need) {
        const sec = readmeSrc.split(new RegExp(`^### Step ${x.n}: .*$`, 'm'))[1]?.split(/^(?:##|###) /m)[0] ?? '';
        if (!sec.includes(`](screenshots/${x.file})`)) {
            r.fails.push(`README step ${x.n} does not show screenshots/${x.file} in its section`);
        }
        if (x.shape === 'B') {
            if (!/do not add up to the Bill of the panel/.test(sec) || !/printed the total only/.test(sec)) {
                r.fails.push(`README step ${x.n}: the printout is shape B (items withheld), the section must say the saved fee lines "do not add up to the Bill of the panel" and that the module "printed the total only"`);
            }
        } else if (x.shape === 'A') {
            const m = /the printout lists (\d+) saved fee sheet item/.exec(sec);
            if (!m || Number(m[1]) !== x.itemCount) {
                r.fails.push(`README step ${x.n}: the printout lists items, the section must say "the printout lists ${x.itemCount} saved fee sheet item(s)" (it says ${m?.[1]})`);
            }
            if (/do not add up to the Bill of the panel/.test(sec)) {
                r.fails.push(`README step ${x.n}: the section says the fee lines do not add up, but the record is shape A (items listed)`);
            }
        }
    }
    // a step excused from its printout says why in the README and shows no printout image
    for (const x of plan.skips ?? []) {
        const sec = readmeSrc.split(new RegExp(`^### Step ${x.n}: .*$`, 'm'))[1]?.split(/^(?:##|###) /m)[0] ?? '';
        if (!sec.includes(`Not captured for this step: ${x.reason}`)) {
            r.fails.push(`README step ${x.n} does not say "Not captured for this step: ${x.reason}"`);
        }
        if (sec.includes(`-printout.png)`)) {
            r.fails.push(`README step ${x.n} shows a printout image although the printout was skipped (${x.reason})`);
        }
    }
    for (const m of readmeSrc.matchAll(/\]\(screenshots\/(\d\d)-[^)]*-printout\.png\)/g)) {
        if (!plan.need.some((x) => x.n === m[1])) {
            r.fails.push(`README shows a printout image for step ${m[1]}, which has no printout (no Print button, or a skip reason)`);
        }
    }
    // every PNG (steps and dropdown) is a valid PNG of 400 KiB at most
    for (const [dir, label] of [[shotsDir, 'screenshots'], [ddDir, 'screenshots-dropdown'], [startDir, 'screenshots-start']]) {
        if (!existsSync(dir)) {
            // screenshots-start/ is written by the live run of group S: absent before it (criterion 12 of the clean-database plan fails then)
            if (label !== 'screenshots-start') {
                r.fails.push(`${label}/ does not exist`);
            }
            continue;
        }
        for (const f of readdirSync(dir).filter((x) => x.endsWith('.png'))) {
            const info = pngInfo(join(dir, f));
            if (!info.ok) {
                r.fails.push(`${label}/${f} is not a valid PNG: ${info.why}`);
            } else if (info.size > MAX_PNG_BYTES) {
                r.fails.push(`${label}/${f} is ${info.size} bytes, over the limit of ${MAX_PNG_BYTES} (400 KiB)`);
            }
        }
    }
    return r;
}

// ---------------------------------------------------------------- recapture (b): README says the screenshots show the current UI
export function k_recapture_readme(paths = {}) {
    const r = res();
    const src = paths.readme !== undefined ? readFileSync(paths.readme, 'utf8') : text(README);
    const old = [
        [/steps?\s+0?5\s+to\s+67[^\n]*(predate|were captured before|before that rule|do not show|show the toolbar of the)/i, 'says steps 05 to 67 were captured before a change'],
        [/predate[^\n.]*(toolbar|print button|print patient)/i, 'says screenshots predate the toolbar or the Print button'],
        [/(toolbar|print button)[^\n.]*predate/i, 'says the toolbar or Print button predate the screenshots'],
        [/old catalogue price/i, 'still mentions the old catalogue price'],
        [/until a recapture/i, 'still says "until a recapture"'],
        [/fee column[^\n]*still show/i, 'still says the fee column still shows an old value'],
    ];
    for (const [re, why] of old) {
        const m = re.exec(src);
        if (m) {
            r.fails.push(`README ${why}: "${m[0].slice(0, 120)}"`);
        }
    }
    const summary = /<!-- BEGIN shots-summary -->([\s\S]*?)<!-- END shots-summary -->/.exec(src)?.[1] ?? '';
    const dates = [...summary.matchAll(/\d{4}-\d\d-\d\d/g)].map((m) => m[0]);
    if (dates.length === 0) {
        r.fails.push('README shots-summary has no capture date');
    } else {
        const obs = Object.values(observedRecords().observed ?? {}).map((v) => v.capturedOn).filter((x) => typeof x === 'string').sort();
        const last = paths.lastCapture ?? obs[obs.length - 1];
        if (last !== undefined && dates[dates.length - 1] !== last) {
            r.fails.push(`README capture date ends on ${dates[dates.length - 1]}, the latest capturedOn in observed.json is ${last}`);
        }
    }
    if (!/\bscreenshots?\b[^\n]{0,200}\bcurrent\s+(UI|user interface|design|interface|module UI|panel)/i.test(src)
        && !/\bcurrent\s+(UI|user interface|design|interface|module UI)\b[^\n]{0,200}\bscreenshots?/i.test(src)) {
        r.fails.push('README does not say that the screenshots show the current UI');
    }
    if (/predate/i.test(src)) {
        r.notes.push(`README still uses "predate": ${/[^\n]*predate[^\n]*/i.exec(src)?.[0].slice(0, 160)}`);
    }
    return r;
}

// ---------------------------------------------------------------- recapture (c): observed.json against scenarios.json, Print button present
const PRINT_FIELDS = ['printButtonPresent', 'printButton'];

export function k_recapture_observed(paths = {}) {
    const r = res();
    const observed = paths.observed ?? observedRecords();
    const steps78 = paths.steps ?? scenarioSteps();
    const records = Object.values(observed.observed ?? {});
    const byStep = new Map(records.map((v) => [String(v.step), v]));
    for (const s of steps78) {
        const rec = byStep.get(s.n);
        const exp = s.expected;
        if (exp === undefined || exp === null || typeof exp.status !== 'string') {
            continue;
        }
        if (!rec) {
            r.fails.push(`step ${s.n} (${s.id}): no record in observed.json`);
        } else if (rec.observedStatus !== exp.status) {
            r.fails.push(`step ${s.n} (${s.id}): observed status ${JSON.stringify(rec.observedStatus)}, scenarios.json expects ${exp.status}`);
        }
    }
    for (const p of (paths.plan ?? printoutPlan(observed, steps78)).problems) {
        r.fails.push(p);
    }
    const panelSteps = records.filter((v) => Number(v.step) >= 5 && Number(v.step) <= 67 && (v.observedStatus === 'CLEARED' || v.observedStatus === 'ADVISORY'));
    if (panelSteps.length === 0) {
        r.fails.push('no CLEARED or ADVISORY record for steps 05 to 67 in observed.json');
    }
    const fieldOf = (v) => PRINT_FIELDS.find((f) => f in v);
    const withField = panelSteps.filter((v) => fieldOf(v) !== undefined);
    if (withField.length === 0) {
        r.notes.push(`observed.json records no Print-button field for the ${panelSteps.length} CLEARED/ADVISORY records of steps 05 to 67 (looked for ${PRINT_FIELDS.join(', ')}; trail steps use printButtonPresent): "Print patient cost estimate" on those panels is NOT verified from observed.json`);
    } else {
        for (const v of panelSteps) {
            const f = fieldOf(v);
            if (f === undefined) {
                r.fails.push(`step ${v.step} (${v.id}, ${v.observedStatus}): no Print-button field recorded (others record ${PRINT_FIELDS.join('/')})`);
            } else if (v[f] !== true) {
                r.fails.push(`step ${v.step} (${v.id}, ${v.observedStatus}): ${f} is ${JSON.stringify(v[f])}, the Print button must be present`);
            }
        }
    }
    return r;
}

// ---------------------------------------------------------------- recapture (d): capture.mjs keeps K out of the default and still asserts statuses
export function k_recapture_capture_static(paths = {}) {
    const r = res();
    const src = paths.capture !== undefined ? readFileSync(paths.capture, 'utf8') : text(join(CAPTURE, 'capture.mjs'));
    if (!/const DEFAULT_GROUPS\s*=\s*GROUP_ORDER\.filter\(\(g\)\s*=>\s*g\s*!==\s*'K'\)/.test(src)) {
        r.fails.push("capture.mjs no longer defines DEFAULT_GROUPS as GROUP_ORDER without 'K'");
    }
    if (!/new Set\(DEFAULT_GROUPS\)/.test(src)) {
        r.fails.push('capture.mjs no longer uses DEFAULT_GROUPS as the group set when none is given');
    }
    if (!/statusOk\s*=\s*result\.observedStatus\s*===\s*want\.status/.test(src)) {
        r.fails.push('capture.mjs no longer compares the observed status with the expected status (statusOk = observedStatus === want.status)');
    }
    if (!/result\.matchesExpectation\s*=\s*statusOk\b/.test(src)) {
        r.fails.push('capture.mjs matchesExpectation no longer depends on statusOk');
    }
    if (!/expected \$\{want\.status\}[^`\n]*observed/.test(src)) {
        r.fails.push('capture.mjs lost the "expected <status> ... observed" problem message');
    }
    if (!/problems\.push\(`\$\{step\.id\}: the answer panel shows no badge`\)/.test(src)) {
        r.fails.push('capture.mjs lost the "shows no badge" problem');
    }
    return r;
}

// ---------------------------------------------------------------- recapture (e): README figures equal the folders
export function k_recapture_figures(paths = {}) {
    const r = res();
    const src = paths.readme !== undefined ? readFileSync(paths.readme, 'utf8') : text(README);
    const shotsDir = paths.shots ?? SHOTS;
    const ddDir = paths.dropdownShots ?? DROPDOWN_SHOTS;
    const list = (d) => readdirSync(d).filter((f) => f.endsWith('.png'));
    const nSteps = list(shotsDir).length;
    const nDrop = list(ddDir).length;
    const summary = /<!-- BEGIN shots-summary -->([\s\S]*?)<!-- END shots-summary -->/.exec(src)?.[1] ?? '';
    const m = /There are (\d+) PNG files \((\d+) steps?,/.exec(summary);
    if (!m) {
        r.fails.push('README shots-summary has no "There are N PNG files (M steps, ..." sentence');
    } else {
        if (Number(m[1]) !== nSteps) {
            r.fails.push(`README says ${m[1]} step PNG files, screenshots/ holds ${nSteps}`);
        }
        const stepCount = (paths.steps ?? scenarioSteps()).length;
        if (Number(m[2]) !== stepCount) {
            r.fails.push(`README says ${m[2]} steps, scenarios.json has ${stepCount}`);
        }
    }
    const sizes = list(shotsDir).map((f) => statSync(join(shotsDir, f)).size);
    const largest = Math.round(Math.max(...sizes) / 1024);
    const total = Math.round(sizes.reduce((a, b) => a + b, 0) / 1024);
    const l = /largest is (\d+) KiB and together they are (\d+) KiB/.exec(summary);
    if (!l) {
        r.fails.push('README shots-summary has no "largest is N KiB and together they are M KiB" sentence');
    } else {
        if (Number(l[1]) !== largest) {
            r.fails.push(`README says the largest PNG is ${l[1]} KiB, it is ${largest} KiB`);
        }
        if (Number(l[2]) !== total) {
            r.fails.push(`README says the PNGs total ${l[2]} KiB, they total ${total} KiB`);
        }
    }
    const d = /are (\d+) more PNG files in \[`screenshots-dropdown\/`\]/.exec(summary);
    if (!d || Number(d[1]) !== nDrop) {
        r.fails.push(`README dropdown PNG sentence says ${d?.[1]}, screenshots-dropdown/ holds ${nDrop}`);
    }
    // the PDF note figures against pdfinfo and the folders (the full PDF checks are in k_pdf_regenerated)
    const note = /<!-- BEGIN pdf-note -->([\s\S]*?)<!-- END pdf-note -->/.exec(src)?.[1] ?? '';
    const pdf = paths.pdf ?? join(WALK, 'omnisyn-walkthrough.pdf');
    // The note also names the start-state pictures (plan section 3), so the three figures are read independently of the wording between them.
    const nmStep = /all (\d+) step screenshots/.exec(note);
    const nmDrop = /(\d+) dropdown screenshots/.exec(note);
    const nmPages = /embedded; (\d+) pages/.exec(note);
    const nm = nmStep && nmDrop && nmPages ? [null, nmStep[1], nmDrop[1], nmPages[1]] : null;
    if (!nm) {
        r.fails.push('pdf-note has no "all N step screenshots", "M dropdown screenshots" and "embedded; P pages" figures');
    } else {
        if (Number(nm[1]) !== nSteps || Number(nm[2]) !== nDrop) {
            r.fails.push(`pdf-note says ${nm[1]} step and ${nm[2]} dropdown screenshots, folders hold ${nSteps} and ${nDrop}`);
        }
        let pages = null;
        try {
            const out = execFileSync('pdfinfo', [pdf], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] });
            pages = Number(/^Pages:\s+(\d+)/m.exec(out)?.[1]);
        } catch {
            r.notes.push('pdfinfo not available or the PDF is unreadable: pdf-note page count NOT verified');
        }
        if (pages !== null && Number(nm[3]) !== pages) {
            r.fails.push(`pdf-note says ${nm[3]} pages, pdfinfo says ${pages}`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- recapture: no old-design picture may remain
/** The last commit before the recapture: the committed pictures of steps 05 to 67 are the old design. */
const OLD_DESIGN_COMMIT = '15319669c1';

/**
 * Every picture (input and output) of steps 05 to 67 that shows the fee sheet panel (scenarios.json kind "fee", and step
 * 37, whose fee sheet shows the "not checked" badge) must differ by git blob hash from its version at the old-design
 * commit. The steps of every other kind (gap, backoffice, admin except 37) form the allow-list: settings page, test
 * connection, reset and the OmniSyn back-office screens are not the module panel. `paths.hashes` replaces git for tests:
 * { old(file) , now(file) }.
 */
export function k_recapture_pictures_changed(paths = {}) {
    const r = res();
    const steps = paths.steps ?? scenarioSteps();
    const shotsRel = `${WALK_REL}/screenshots`;
    const oldHash = paths.hashes?.old ?? ((f) => sh(['rev-parse', `${OLD_DESIGN_COMMIT}:${shotsRel}/${f}`])?.trim() ?? null);
    const nowHash = paths.hashes?.now ?? ((f) => sh(['hash-object', join(SHOTS, f)])?.trim() ?? null);
    if (paths.hashes === undefined && sh(['cat-file', '-e', `${OLD_DESIGN_COMMIT}^{commit}`]) === null) {
        r.notes.push(`git cannot read ${OLD_DESIGN_COMMIT}: old-design pictures NOT compared`);
        return r;
    }
    const allow = [];
    let checked = 0;
    for (const s of steps) {
        const n = Number(s.n);
        if (n < 5 || n > 67) {
            continue;
        }
        const panel = s.kind === 'fee' || s.id === 'replay-late-1';
        for (const kind of ['input', 'output']) {
            const f = `${s.n}-${s.slug}-${kind}.png`;
            if (!panel) {
                allow.push(`${s.n} ${s.kind} ${s.id} ${kind}`);
                continue;
            }
            const was = oldHash(f);
            const now = nowHash(f);
            checked++;
            if (was === null || now === null) {
                r.fails.push(`${f}: cannot compare (old ${was}, now ${now})`);
            } else if (was === now) {
                r.fails.push(`${f} is byte-identical to its old-design version at ${OLD_DESIGN_COMMIT}: it was not recaptured`);
            }
        }
    }
    r.notes.push(`${checked} panel pictures compared with ${OLD_DESIGN_COMMIT}; allow-list (not the module panel: kinds gap, backoffice, admin except step 37): ${allow.length} pictures of steps ${[...new Set(allow.map((x) => x.split(' ')[0]))].join(', ')}`);
    return r;
}

// ---------------------------------------------------------------- recapture: a printout whose panel Total is 0 is a weak illustration
export function k_recapture_weak_illustration(paths = {}) {
    const r = res();
    const observed = paths.observed ?? observedRecords();
    const steps = paths.steps ?? scenarioSteps();
    const src = paths.readme !== undefined ? readFileSync(paths.readme, 'utf8') : text(README);
    let n = 0;
    for (const s of steps) {
        const rec = Object.values(observed.observed ?? {}).find((v) => String(v.step) === s.n);
        if (!rec || rec.printoutItemsWithheld !== true || rec.printoutPanelTotalCents !== 0) {
            continue;
        }
        n++;
        const sec = src.split(new RegExp(`^### Step ${s.n}: .*$`, 'm'))[1]?.split(/^(?:##|###) /m)[0] ?? '';
        const para = sec.split('\n').find((l) => l.startsWith('**Printout after Save.**')) ?? '';
        if (!/weak illustration/i.test(para)) {
            r.fails.push(`README step ${s.n} (${s.id}): the printout has withheld items and a panel Total of 0, its paragraph must say it is a "weak illustration"`);
        }
    }
    r.notes.push(`${n} printouts with withheld items and a panel Total of 0`);
    return r;
}

// ---------------------------------------------------------------- criterion 5, 6, 12: README structure
export function k5_readme_structure() {
    const r = res();
    const src = text(README);
    const k = kRows();
    const lines = src.split('\n');
    const idx = (re) => lines.findIndex((l) => re.test(l));
    const iK = idx(/^## K\. Estimate and OmniSyn records$/);
    const iG = idx(/^## G\. /);
    const iF = idx(/^## F\. /);
    if (iK < 0) {
        r.fails.push('README has no "## K. Estimate and OmniSyn records" heading');
    } else if (!(iG < iK && iK < iF)) {
        r.fails.push(`## K. is at line ${iK + 1}, it must sit between ## G. (${iG + 1}) and ## F. (${iF + 1})`);
    }
    if (lines.filter((l) => /^## K\. /.test(l)).length > 1) {
        r.fails.push('more than one "## K." heading');
    }
    const stepsAll = steps();
    for (const s of k) {
        const rs = stepsAll.find((x) => x.n === s.n);
        if (!rs) {
            r.fails.push(`README has no "### Step ${s.n}:" heading`);
            continue;
        }
        const at = lines.findIndex((l) => l.startsWith(`### Step ${s.n}: `));
        if (iK >= 0 && !(at > iK && at < iF)) {
            r.fails.push(`step ${s.n} heading (line ${at + 1}) is not under ## K.`);
        }
        for (const kind of ['input', 'output']) {
            if (!rs.body.includes(`](screenshots/${s.n}-${s.slug}-${kind}.png)`)) {
                r.fails.push(`step ${s.n}: ${kind} image is not shown in its section`);
            }
        }
    }
    // the dropdown PNG count sentence matches the folder (criterion 6)
    const dd = existsSync(DROPDOWN_SHOTS) ? readdirSync(DROPDOWN_SHOTS).filter((f) => f.endsWith('.png')).length : 0;
    const m = /are (\d+) more PNG files in \[`screenshots-dropdown\/`\]/.exec(src);
    if (!m || Number(m[1]) !== dd) {
        r.fails.push(`README dropdown PNG sentence says ${m?.[1]}, screenshots-dropdown/ has ${dd}`);
    }
    // "Which screens are used" lists the screens of group K with their step numbers
    const ro = roles();
    const used = tableByHeader(['OmniSyn screen', 'Used in', 'For']);
    const rowOf = (n) => used.find((c) => c[0].startsWith(`Screen ${n},`));
    const want = [[4, [ro.claimsList, ro.claimDetail]], [6, [ro.queue]], [3, [ro.audit]]];
    for (const [screen, rows] of want) {
        const row = rowOf(screen);
        if (!row) {
            r.fails.push(`"Which screens are used" has no Screen ${screen} row`);
            continue;
        }
        for (const s of rows) {
            if (s && !new RegExp(`(^|[^\\d])${s.n}([^\\d]|$)`).test(row[1])) {
                r.fails.push(`"Which screens are used": Screen ${screen} row does not list step ${s.n} ("${row[1]}")`);
            }
        }
    }
    if (rowOf(4) && !/Claims Decision Engine/.test(rowOf(4)[0])) {
        r.fails.push('Screen 4 row is not named "Claims Decision Engine"');
    }
    const allow = /allow-list of OmniSyn web paths \(([^)]*)\)/.exec(src)?.[1].match(/`[^`]+`/g)?.map((x) => x.slice(1, -1)) ?? [];
    if (allow.join(',') !== WANT_ALLOWED.join(',')) {
        r.fails.push(`README allow-list sentence lists [${allow}], expected ${WANT_ALLOWED}`);
    }
    // the dropdown section says it is offered on a new sheet only and points to the trail steps
    const ddSec = src.split(/^### Fill a scenario from the fee sheet$/m)[1]?.split(/^#{2,3} (?!The dropdown)/m)[0] ?? '';
    if (!/new (fee )?sheet/i.test(ddSec)) {
        r.fails.push('"Fill a scenario from the fee sheet" does not say the dropdown is offered on a new sheet only');
    }
    for (const x of [ro.dropdown, ro.saveReopen, ro.checkPrintSaved]) {
        if (x && !new RegExp(`\\b${x.n}\\b`).test(ddSec)) {
            r.fails.push(`"Fill a scenario from the fee sheet" does not point to step ${x.n}`);
        }
    }
    if (!/until (the clerk presses )?\*{0,2}Save|not (yet )?(stored|saved)/i.test(ddSec)) {
        r.fails.push('"Fill a scenario from the fee sheet" does not say the lines the dropdown adds are not stored until Save');
    }
    // the credentials and regenerate texts know group K
    if (!/\bK\b[^\n]*(admin|OMNISYN_WEB)|(admin|OMNISYN_WEB)[^\n]*\bK\b|--group[^\n]*\bK\b/.test(section(/Regenerate/))) {
        r.fails.push('"Regenerate the screenshots" does not mention group K');
    }
    return r;
}

// ---------------------------------------------------------------- criterion 7: S01 from the dropdown
const REF = /^CLM-\d+$/;

/** Codes of the saved lines: the lines recorded at Save and reopen, else those the dropdown added. */
function savedLines(ro) {
    const sv = obsMap().get(ro.saveReopen?.id);
    const dd = obsMap().get(ro.dropdown?.id);
    return (sv?.lines?.length ? sv.lines : dd?.lines ?? []).filter((l) => !l.deleted);
}

export function k7_dropdown_and_saved_sheet() {
    const r = res();
    const ro = roles();
    const demo = demoScenario(TRAIL_SCENARIO);
    if (!ro.dropdown || !ro.check || !ro.saveReopen) {
        r.fails.push('roles dropdown, check or saveReopen are missing in scenarios.json');
        return r;
    }
    const d = record(ro.dropdown.id, r);
    const c = record(ro.check.id, r);
    const s = record(ro.saveReopen.id, r);
    if (d) {
        if (d.filledBy !== 'dropdown') {
            r.fails.push(`step ${ro.dropdown.n}: filledBy is ${JSON.stringify(d.filledBy)}, expected "dropdown"`);
        }
        if (d.dropdownFillMatches !== true) {
            r.fails.push(`step ${ro.dropdown.n}: dropdownFillMatches is ${JSON.stringify(d.dropdownFillMatches)}, expected true`);
        }
        if (Array.isArray(d.dropdownFillDiff) && d.dropdownFillDiff.length !== 0) {
            r.fails.push(`step ${ro.dropdown.n}: dropdownFillDiff is not empty: ${JSON.stringify(d.dropdownFillDiff).slice(0, 200)}`);
        }
        if (typeof d.dropdownConfirmText !== 'string' || d.dropdownConfirmText.trim() === '') {
            r.fails.push(`step ${ro.dropdown.n}: dropdownConfirmText is empty`);
        }
        const opts = pick(d, ['dropdownOptions', 'dropdownOptionList', 'options']) ?? d.dropdownOption;
        const list = Array.isArray(opts) ? opts.map((x) => (typeof x === 'string' ? x : JSON.stringify(x))) : [String(opts ?? '')];
        if (!list.some((x) => new RegExp(`(^|[^A-Z0-9-])${TRAIL_SCENARIO}\\b`).test(x))) {
            r.fails.push(`step ${ro.dropdown.n}: the dropdown option list read from the page does not contain ${TRAIL_SCENARIO}: ${JSON.stringify(opts).slice(0, 120)}`);
        } else if (!Array.isArray(opts)) {
            r.notes.push('only the chosen option is recorded, not the whole option list (dropdownOptions array)');
        }
        const codes = (d.lines ?? []).map((l) => l.code);
        for (const want of demo.codes) {
            if (!codes.includes(want.code)) {
                r.fails.push(`step ${ro.dropdown.n}: line ${want.code} of ${TRAIL_SCENARIO} not recorded (lines: ${codes})`);
            }
        }
        if (sum(lineFees(d)) !== Number(demo.panel.gross)) {
            r.fails.push(`step ${ro.dropdown.n}: line fees add up to ${sum(lineFees(d))}, ${TRAIL_SCENARIO} gross is ${demo.panel.gross}`);
        }
    }
    let usedType = demo.panel.claimType;
    let usedCare = demo.panel.careSetting;
    if (c) {
        const t = pick(c, KEY_ALIASES.claimType);
        const k = pick(c, KEY_ALIASES.careSetting);
        if (t === undefined || k === undefined) {
            r.notes.push(`step ${ro.check.n}: claim type / care setting of the Check are not recorded; the ${TRAIL_SCENARIO} panel values stand in`);
        } else {
            usedType = t;
            usedCare = k;
        }
    }
    if (s) {
        if (s.saveSubmitted !== true) {
            r.fails.push(`step ${ro.saveReopen.n}: saveSubmitted is ${JSON.stringify(s.saveSubmitted)}, expected true`);
        }
        if (!REF.test(s.saveClaimRef ?? '')) {
            r.fails.push(`step ${ro.saveReopen.n}: saveClaimRef ${JSON.stringify(s.saveClaimRef)} does not match ^CLM-\\d+$`);
        } else if (c?.claimRef && s.saveClaimRef !== c.claimRef) {
            r.fails.push(`step ${ro.saveReopen.n}: saveClaimRef ${s.saveClaimRef} differs from step ${ro.check.n}'s ${c.claimRef} (OmniSyn returns the same claim for the same content)`);
        }
        for (const name of ['claimTypeDisabled', 'careSettingDisabled', 'grossReadOnly']) {
            if (s[name] !== true) {
                r.fails.push(`step ${ro.saveReopen.n}: ${name} is ${JSON.stringify(s[name])}, expected true`);
            }
        }
        if (s.demoDropdownPresent !== false) {
            r.fails.push(`step ${ro.saveReopen.n}: demoDropdownPresent is ${JSON.stringify(s.demoDropdownPresent)}, expected false`);
        }
        const fees = lineFees(s).length > 0 ? lineFees(s) : lineFees(d);
        if (fees.length === 0) {
            r.fails.push(`step ${ro.saveReopen.n}: no saved line fees recorded`);
        } else if (num(s.grossValue) !== sum(fees)) {
            r.fails.push(`step ${ro.saveReopen.n}: grossValue ${JSON.stringify(s.grossValue)} != sum of saved line fees ${sum(fees)}`);
        }
        const t = pick(s, KEY_ALIASES.claimType);
        const k = pick(s, KEY_ALIASES.careSetting);
        if (t !== usedType) {
            r.fails.push(`step ${ro.saveReopen.n}: claim type ${JSON.stringify(t)} != the Check's ${JSON.stringify(usedType)}`);
        }
        if (k !== usedCare) {
            r.fails.push(`step ${ro.saveReopen.n}: care setting ${JSON.stringify(k)} != the Check's ${JSON.stringify(usedCare)}`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 8: the Checks
export function k8_checks() {
    const r = res();
    const ro = roles();
    if (!ro.check || !ro.held || !ro.checkPrintSaved) {
        r.fails.push('roles check, checkPrintSaved or held are missing in scenarios.json');
        return r;
    }
    const origin = obsMap().get(TRAIL_SCENARIO);
    const panels = new Map();
    for (const [role, sid] of [[ro.check, TRAIL_SCENARIO], [ro.checkPrintSaved, TRAIL_SCENARIO], [ro.held, HELD_SCENARIO]]) {
        const o = record(role.id, r);
        if (!o) {
            continue;
        }
        const want = scenarioRow(sid).expected.status;
        if (o.observedStatus !== want) {
            r.fails.push(`step ${role.n}: observedStatus ${JSON.stringify(o.observedStatus)} != the ${sid} row's expected ${want}`);
        }
        if (!REF.test(o.claimRef ?? '')) {
            r.fails.push(`step ${role.n}: claimRef ${JSON.stringify(o.claimRef)} does not match ^CLM-\\d+$`);
        }
        const p = panelOf(o, r, `step ${role.n}`);
        panels.set(role, p);
        if (role === ro.check) {
            if (o.printButtonPresent !== true) {
                r.fails.push(`step ${role.n}: printButtonPresent is ${JSON.stringify(o.printButtonPresent)}, expected true`);
            }
            if (origin) {
                const op = panelOf(origin, r, `step ${scenarioRow(TRAIL_SCENARIO).n} (${TRAIL_SCENARIO})`);
                if (p.total !== op.total || p.bill !== op.bill) {
                    r.fails.push(`step ${role.n}: total/Bill ${p.total}/${p.bill} differ from the ${TRAIL_SCENARIO} step ${op.total}/${op.bill}`);
                }
            }
        }
    }
    const a = obsMap().get(ro.check.id);
    const b = obsMap().get(ro.checkPrintSaved.id);
    const sv = obsMap().get(ro.saveReopen?.id);
    if (a && b) {
        if (a.claimRef !== b.claimRef) {
            r.fails.push(`step ${ro.checkPrintSaved.n}: claimRef ${b.claimRef} differs from step ${ro.check.n}'s ${a.claimRef}; the same fee sheet content returns the same claim`);
        }
        if (sv?.saveClaimRef && sv.saveClaimRef !== b.claimRef) {
            r.fails.push(`step ${ro.checkPrintSaved.n}: claimRef ${b.claimRef} differs from the Save-time saveClaimRef ${sv.saveClaimRef}`);
        }
        const pa = panels.get(ro.check);
        const pb = panels.get(ro.checkPrintSaved);
        if (pa && pb && (pa.total !== pb.total || pa.bill !== pb.bill)) {
            r.fails.push(`step ${ro.checkPrintSaved.n}: total/Bill ${pb.total}/${pb.bill} differ from step ${ro.check.n} ${pa.total}/${pa.bill}`);
        }
        if (a.observedStatus !== b.observedStatus) {
            r.fails.push(`step ${ro.checkPrintSaved.n}: status ${b.observedStatus} differs from step ${ro.check.n} ${a.observedStatus}`);
        }
    }
    const h = obsMap().get(ro.held.id)?.claimRef;
    if (h && h === a?.claimRef) {
        r.fails.push(`the held claim ${h} has the same reference as the SYN-P01 claim`);
    }
    return r;
}

/**
 * What the recorded printout shows: its text (a printoutText-style key) or the structured record (printoutItems,
 * printoutTotalCents, itemSumCents). Returns { text, items, totalCents, itemSumCents } with undefined for what is not recorded.
 */
function printoutOf(o) {
    return {
        text: pick(o, KEY_ALIASES.printout),
        items: Array.isArray(o.printoutItems) ? o.printoutItems : undefined,
        totalCents: typeof o.printoutTotalCents === 'number' ? o.printoutTotalCents : undefined,
        itemSumCents: typeof o.itemSumCents === 'number' ? o.itemSumCents : undefined,
        totalShown: o.printoutTotal,
    };
}

/** Reports a missing or wrong total on a printout; returns true when the printout carries any evidence. */
function checkPrintTotal(r, label, o, total) {
    const p = printoutOf(o);
    if (typeof p.text === 'string' && p.text !== '') {
        if (total != null && !hasAmount(p.text, total)) {
            r.fails.push(`${label}: the printout does not show the total ${total}`);
        }
        return true;
    }
    if (p.totalCents === undefined && p.totalShown === undefined) {
        r.fails.push(`${label}: no printout recorded (a printoutText or printoutTotalCents key)`);
        return false;
    }
    if (total != null && p.totalCents !== undefined && p.totalCents !== Math.round(total * 100)) {
        r.fails.push(`${label}: printoutTotalCents ${p.totalCents} != the panel total ${total}`);
    }
    if (total != null && p.totalShown !== undefined && num(p.totalShown) !== total) {
        r.fails.push(`${label}: printoutTotal ${JSON.stringify(p.totalShown)} != the panel total ${total}`);
    }
    return true;
}

// ---------------------------------------------------------------- criterion 8 and 9: the printouts
export function k9_prints() {
    const r = res();
    const ro = roles();
    if (!ro.printBefore || !ro.checkPrintSaved || !ro.check) {
        r.fails.push('roles printBefore, checkPrintSaved or check are missing in scenarios.json');
        return r;
    }
    const c = record(ro.check.id, r);
    const p1 = record(ro.printBefore.id, r);
    const p2 = record(ro.checkPrintSaved.id, r);
    const codes = savedLines(ro).map((l) => l.code);
    if (codes.length === 0 && ro.saveReopen) {
        r.fails.push('no saved line codes recorded (steps of the dropdown and of Save) to look for in the printouts');
    }
    const panel = c ? panelOf(c, r, `step ${ro.check.n}`) : null;
    if (p1) {
        const confirmKey = Object.keys(p1).find((k) => /(attr|button).*confirm|confirm.*(attr|button)/i.test(k));
        const attr = confirmKey ? p1[confirmKey] : pick(p1, KEY_ALIASES.buttonConfirm);
        const attrOk = typeof attr === 'boolean' ? attr : attr === p1.confirmText;
        if (p1.confirmShown !== true) {
            r.fails.push(`step ${ro.printBefore.n}: confirmShown is ${JSON.stringify(p1.confirmShown)}, expected true (print before Save is the total-only case)`);
        }
        if (typeof p1.confirmText !== 'string' || p1.confirmText.trim() === '') {
            r.fails.push(`step ${ro.printBefore.n}: confirmText is empty`);
        }
        if (attr === undefined) {
            r.fails.push(`step ${ro.printBefore.n}: the button's data-omnisyn-print-confirm text is not recorded (a key such as buttonConfirmText)`);
        } else if (!attrOk) {
            r.fails.push(`step ${ro.printBefore.n}: confirmText differs from the button attribute text`);
        }
        if (p1.itemsListed !== false) {
            r.fails.push(`step ${ro.printBefore.n}: itemsListed is ${JSON.stringify(p1.itemsListed)}, expected false after OK`);
        }
        const countKey = Object.keys(p1).find((k) => /(saved|billing).*(line|item).*count|line.*count/i.test(k));
        if (countKey === undefined || p1[countKey] !== 0) {
            r.fails.push(`step ${ro.printBefore.n}: the saved billing line count before Print is ${JSON.stringify(countKey === undefined ? undefined : p1[countKey])}, expected 0 (key such as savedLineCountBeforePrint)`);
        }
        const evidence = checkPrintTotal(r, `step ${ro.printBefore.n}`, p1, panel?.total);
        const po = printoutOf(p1);
        if (evidence && typeof po.text === 'string') {
            for (const code of codes) {
                if (po.text.includes(code)) {
                    r.fails.push(`step ${ro.printBefore.n}: the total-only printout lists the line ${code}`);
                }
            }
        } else if (evidence && ((po.items?.length ?? 0) !== 0 || (po.itemSumCents ?? 0) !== 0)) {
            r.fails.push(`step ${ro.printBefore.n}: the total-only printout lists items (${po.items?.length}, sum ${po.itemSumCents})`);
        }
        if (!Object.keys(p1).some((k) => /note/i.test(k) && p1[k])) {
            r.notes.push(`step ${ro.printBefore.n}: the note under the button is not recorded`);
        }
    }
    if (p2) {
        const own = panelOf(p2, r, `step ${ro.checkPrintSaved.n}`);
        if (p2.confirmShown !== false) {
            r.fails.push(`step ${ro.checkPrintSaved.n}: confirmShown is ${JSON.stringify(p2.confirmShown)}, expected false (saved lines add up)`);
        }
        if (p2.itemsListed !== true) {
            r.fails.push(`step ${ro.checkPrintSaved.n}: itemsListed is ${JSON.stringify(p2.itemsListed)}, expected true`);
        }
        for (const t of [own.total, panel?.total]) {
            checkPrintTotal(r, `step ${ro.checkPrintSaved.n}`, p2, t);
        }
        const po = printoutOf(p2);
        if (typeof po.text === 'string' && po.text !== '') {
            for (const code of codes) {
                if (!po.text.includes(code)) {
                    r.fails.push(`step ${ro.checkPrintSaved.n}: the printout does not list the saved line ${code}`);
                }
            }
        } else {
            const saved = savedLines(ro);
            if ((po.items?.length ?? 0) !== saved.length || saved.length === 0) {
                r.fails.push(`step ${ro.checkPrintSaved.n}: the printout lists ${po.items?.length ?? 0} items, ${saved.length} saved lines`);
            }
            for (const l of saved) {
                const hit = (po.items ?? []).find((i) => (l.description ? i.description === l.description : true) && num(i.fee) === num(l.fee));
                if (!hit) {
                    r.fails.push(`step ${ro.checkPrintSaved.n}: no printout item for the saved line ${l.code} (${l.fee})`);
                }
            }
            if (po.itemSumCents !== po.totalCents) {
                r.fails.push(`step ${ro.checkPrintSaved.n}: the items add up to ${po.itemSumCents} cents, the printout total is ${po.totalCents}`);
            }
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 10: OpenEMR audit rows
export function k10_audit_rows() {
    const r = res();
    const ro = roles();
    if (!ro.auditLog || !ro.check || !ro.checkPrintSaved || !ro.printBefore) {
        r.fails.push('roles auditLog, check, printBefore or checkPrintSaved are missing in scenarios.json');
        return r;
    }
    const o = record(ro.auditLog.id, r);
    const ref = obsMap().get(ro.check.id)?.claimRef;
    const refs = [ref];
    const saveRef = obsMap().get(ro.saveReopen?.id)?.saveClaimRef;
    if (!o) {
        return r;
    }
    let rows = null;
    for (const [, v] of Object.entries(o)) {
        if (Array.isArray(v) && v.some((x) => JSON.stringify(x).includes(PRINT_EVENT))) {
            rows = v;
            break;
        }
    }
    if (!rows) {
        r.fails.push(`step ${ro.auditLog.n}: no recorded array of log rows contains "${PRINT_EVENT}"`);
        return r;
    }
    if (o.auditRowsMatch === false) {
        r.fails.push(`step ${ro.auditLog.n}: the capture's own comparison of the log rows with the expected claim references is false (auditRowsMatch)`);
    }
    const printed = rows.filter((x) => new RegExp(`${PRINT_EVENT}(?![-\\w])`).test(JSON.stringify(x)));
    const refused = rows.filter((x) => JSON.stringify(x).includes(`${PRINT_EVENT}-refused`));
    const produced = 2;
    if (printed.length !== produced) {
        r.fails.push(`step ${ro.auditLog.n}: ${printed.length} ${PRINT_EVENT} rows, exactly ${produced} printouts were produced (steps ${ro.printBefore.n} and ${ro.checkPrintSaved.n})`);
    }
    if (refused.length !== 0) {
        r.fails.push(`step ${ro.auditLog.n}: ${refused.length} ${PRINT_EVENT}-refused rows`);
    }
    const got = printed.map((x) => /claim_ref=(CLM-\d+)/.exec(JSON.stringify(x))?.[1]);
    for (const [i, g] of got.entries()) {
        if (g === undefined) {
            r.fails.push(`step ${ro.auditLog.n}: print row ${i} has no "claim_ref=CLM-n" comment`);
        } else if (!refs.includes(g)) {
            r.fails.push(`step ${ro.auditLog.n}: print row claim_ref=${g} is not the claim reference of step ${ro.check.n} or ${ro.checkPrintSaved.n} (${refs})`);
        }
    }
    // both printouts belong to the one claim of steps 69, 71 and 72: one row per printout, so the count per claim equals the printouts of it
    if (got.filter((g) => g === ref).length !== produced) {
        r.fails.push(`step ${ro.auditLog.n}: claim ${ref} has ${got.filter((g) => g === ref).length} print rows, expected ${produced} (one per printout)`);
    }
    if (saveRef && saveRef !== ref) {
        r.fails.push(`step ${ro.auditLog.n}: the Save-time claim ${saveRef} differs from ${ref}`);
    }
    return r;
}

// ---------------------------------------------------------------- criterion 11: the OmniSyn records
export function k11_omnisyn_records() {
    const r = res();
    const ro = roles();
    const need = ['claimsList', 'claimDetail', 'queue', 'audit', 'check', 'checkPrintSaved', 'held'];
    if (need.some((x) => !ro[x])) {
        r.fails.push(`roles missing in scenarios.json: ${need.filter((x) => !ro[x])}`);
        return r;
    }
    const get = (row) => record(row.id, r);
    const list = get(ro.claimsList);
    const detail = get(ro.claimDetail);
    const queue = get(ro.queue);
    const audit = get(ro.audit);
    const trail = [[ro.check, TRAIL_SCENARIO], [ro.checkPrintSaved, TRAIL_SCENARIO], [ro.held, HELD_SCENARIO]];
    const panels = [];
    for (const [row] of trail) {
        const o = obsMap().get(row.id);
        if (o) {
            panels.push({ row, o, ...panelOf(o, { fails: [], notes: [] }, '') });
        }
    }
    if (list) {
        const distinct = [];
        for (const p of panels) {
            if (!distinct.some((d) => d.ref === p.ref)) {
                distinct.push(p);
            }
        }
        if (distinct.length !== 2) {
            r.fails.push(`the trail has ${distinct.length} distinct claim references (${distinct.map((d) => d.ref)}), expected 2: one for SYN-P01 (steps ${ro.check.n} and ${ro.checkPrintSaved.n}) and one for SYN-P06`);
        }
        if (typeof list.rowsOnPage === 'number' && list.rowsOnPage !== distinct.length) {
            r.fails.push(`step ${ro.claimsList.n}: ${list.rowsOnPage} rows on the Claims page, ${distinct.length} distinct claims in the trail (each listed once)`);
        }
        for (const p of distinct) {
            // a row of the claims list: an object that holds the claim reference as one of its own values
            const hits = [...objects(list)].filter((x) => !Array.isArray(x) && Object.values(x).some((v) => v !== null && typeof v !== 'object' && String(v).includes(p.ref)) && Object.keys(x).length > 1);
            if (!p.ref || hits.length === 0) {
                r.fails.push(`step ${ro.claimsList.n}: no record for claim ${p.ref} (step ${p.row.n})`);
                continue;
            }
            // a record with a rowsOnPage count reads each trail step against the page; otherwise the rows themselves are counted
            if (typeof list.rowsOnPage !== 'number' && hits.length !== 1) {
                r.fails.push(`step ${ro.claimsList.n}: claim ${p.ref} is listed ${hits.length} times, once per distinct claim is expected`);
            }
            // the page's own columns, when the record names them, must equal the panel (not only a self-reported flag)
            for (const h of hits) {
                if (h.claimableTotal !== undefined && num(h.claimableTotal) !== p.total) {
                    r.fails.push(`step ${ro.claimsList.n}: ${p.ref} Claimable total ${h.claimableTotal} != the panel Total ${p.total}`);
                }
                // Screen 4's own Known total is the OmniSyn web app's recorded value; the panel no longer shows it, but for a
                // claim without MAF it is the amount the panel accounts for (its Bill)
                if (h.knownTotal !== undefined && num(h.knownTotal) !== p.bill) {
                    r.fails.push(`step ${ro.claimsList.n}: ${p.ref} Known total ${h.knownTotal} != the panel Bill ${p.bill}`);
                }
                if (typeof h.knownTotal !== 'number') {
                    r.fails.push(`step ${ro.claimsList.n}: ${p.ref} Known total ${JSON.stringify(h.knownTotal)} of Screen 4 is not recorded as a number`);
                }
                if (h.panelBill !== undefined && num(h.panelBill) !== p.bill) {
                    r.fails.push(`step ${ro.claimsList.n}: ${p.ref} panelBill ${h.panelBill} != the panel Bill ${p.bill}`);
                }
                if (h.status !== undefined && h.status !== p.status) {
                    r.fails.push(`step ${ro.claimsList.n}: ${p.ref} Status ${h.status} != the panel status ${p.status}`);
                }
                if (h.source !== undefined && h.source !== 'OPENEMR') {
                    r.fails.push(`step ${ro.claimsList.n}: ${p.ref} Source ${h.source}, expected OPENEMR`);
                }
                if (h.member !== undefined && h.member !== (p.row === ro.held ? scenarioRow(HELD_SCENARIO).patient : scenarioRow(TRAIL_SCENARIO).patient)) {
                    r.fails.push(`step ${ro.claimsList.n}: ${p.ref} Member ${h.member} is not the patient token`);
                }
                if (h.matchesPanel === false) {
                    r.fails.push(`step ${ro.claimsList.n}: ${p.ref} matchesPanel is false`);
                }
            }
            const vals = [...leaves(hits[0])];
            if (!vals.some((v) => String(v).trim() === 'OPENEMR')) {
                r.fails.push(`step ${ro.claimsList.n}: ${p.ref} has no Source OPENEMR: ${JSON.stringify(vals).slice(0, 200)}`);
            }
            if (!vals.some((v) => String(v).trim() === p.status)) {
                r.fails.push(`step ${ro.claimsList.n}: ${p.ref} status is not ${p.status}: ${JSON.stringify(vals).slice(0, 200)}`);
            }
                        const token = p.row === ro.held ? scenarioRow(HELD_SCENARIO).patient : scenarioRow(TRAIL_SCENARIO).patient;
            if (!vals.some((v) => String(v).trim() === token)) {
                r.fails.push(`step ${ro.claimsList.n}: ${p.ref} Member is not the patient token ${token}`);
            }
            for (const [label, v] of [['Claimable total', p.total], ['Known total (Screen 4, equals the Bill)', p.bill]]) {
                if (v === null || !vals.some((x) => num(x) === v)) {
                    r.fails.push(`step ${ro.claimsList.n}: ${p.ref} ${label} ${v} is not among the recorded values`);
                }
            }
        }
    }
    const heldPanel = panels.find((p) => p.row === ro.held);
    const accident = scenarioRow(HELD_SCENARIO).extra?.accident_ref;
    if (detail) {
        const flat = JSON.stringify(detail);
        if (!flat.includes('CONFIRM_ACCIDENT')) {
            r.fails.push(`step ${ro.claimDetail.n}: no CONFIRM_ACCIDENT task recorded`);
        }
        if (!/pending/i.test(flat)) {
            r.fails.push(`step ${ro.claimDetail.n}: the task state "pending" is not recorded`);
        }
        if (accident && !flat.includes(accident)) {
            r.fails.push(`step ${ro.claimDetail.n}: accident reference ${accident} is not recorded`);
        }
        if (heldPanel?.ref && !flat.includes(heldPanel.ref)) {
            r.fails.push(`step ${ro.claimDetail.n}: the held claim ${heldPanel.ref} is not recorded`);
        }
    }
    let taskRef;
    if (queue) {
        const flat = JSON.stringify(queue);
        taskRef = /HITL-\d{8}-\d{4}/.exec(flat)?.[0];
        if (!taskRef) {
            r.fails.push(`step ${ro.queue.n}: no task reference HITL-yyyymmdd-nnnn recorded`);
        }
        if (!flat.includes('CONFIRM_ACCIDENT')) {
            r.fails.push(`step ${ro.queue.n}: task type CONFIRM_ACCIDENT not recorded`);
        }
        if (accident && !flat.includes(accident)) {
            r.fails.push(`step ${ro.queue.n}: accident reference ${accident} not recorded`);
        }
        for (const t of queue.tasks ?? []) {
            if (t.decision && !/^(pending|none|no decision)$/i.test(String(t.decision))) {
                r.fails.push(`step ${ro.queue.n}: a decision ${JSON.stringify(t.decision)} is recorded; group K is read only`);
            }
            if (t.answer || t.notice) {
                r.fails.push(`step ${ro.queue.n}: an answer or notice is recorded; group K is read only`);
            }
        }
        if (/Recorded:|APPROVED|REJECTED/.test(flat)) {
            r.fails.push(`step ${ro.queue.n}: the record shows a decision (Recorded/APPROVED/REJECTED)`);
        }
    }
    if (detail && queue && taskRef && JSON.stringify(detail).match(/HITL-\d{8}-\d{4}/) && !JSON.stringify(detail).includes(taskRef)) {
        r.fails.push(`step ${ro.claimDetail.n} and step ${ro.queue.n} name different tasks`);
    }
    if (audit) {
        if (typeof audit.chain !== 'string' || audit.chain.trim() === '') {
            r.fails.push(`step ${ro.audit.n}: no chain status recorded`);
        }
        const flat = JSON.stringify(audit);
        const auditRows = [...objects(audit)].filter((x) => Array.isArray(x)).flatMap((x) => x).filter((x) => x !== null);
        for (const token of new Set([scenarioRow(TRAIL_SCENARIO).patient, scenarioRow(HELD_SCENARIO).patient])) {
            if (!flat.includes(token)) {
                r.fails.push(`step ${ro.audit.n}: no validation row for ${token}`);
            }
            // one VALIDATED row per distinct claim: each patient has one claim in the trail
            const found = auditRows.filter((x) => x && x.found === true && x.patient === token);
            if (new Set(found.map((x) => x.auditRef)).size > 1) {
                r.fails.push(`step ${ro.audit.n}: ${token} has ${new Set(found.map((x) => x.auditRef)).size} different audit rows for its claim, expected one`);
            }
            const validatedAll = auditRows.filter((x) => JSON.stringify(x).includes(token) && /VALIDATED/.test(JSON.stringify(x)));
            // entries that only repeat one audit row (the same auditRef, read for another step) count once
            const validated = [...new Map(validatedAll.map((x) => [x.auditRef ?? JSON.stringify(x), x])).values()];
            if (validated.length !== 1) {
                r.fails.push(`step ${ro.audit.n}: ${validated.length} VALIDATED audit rows for ${token}, expected exactly 1 (one per distinct claim, not one per check)`);
            }
        }
        if (!Object.keys(audit).some((k) => /access/i.test(k))) {
            r.notes.push(`step ${ro.audit.n}: no Access log record (reported, not asserted)`);
        }
    }
    // read only: no decision was posted by any group K step
    const posted = kRows().map((x) => [x, obsMap().get(x.id)?.decisionsPosted]);
    if (!posted.some(([, v]) => v === 0)) {
        r.fails.push('no group K record carries decisionsPosted: 0');
    }
    for (const [x, v] of posted) {
        if (v !== undefined && v !== 0) {
            r.fails.push(`step ${x.n}: decisionsPosted is ${JSON.stringify(v)}, expected 0`);
        }
    }
    // e-LOG counts before and after are recorded and equal
    const all = kRows().map((x) => obsMap().get(x.id)).filter(Boolean);
    const before = all.map((o) => Object.entries(o).find(([k]) => /elog.*before|before.*elog/i.test(k))).find(Boolean);
    const after = all.map((o) => Object.entries(o).find(([k]) => /elog.*after|after.*elog/i.test(k))).find(Boolean);
    if (!before || !after) {
        r.fails.push('the e-LOG desk counts before and after group K are not recorded (keys containing elog and before/after)');
    } else if (JSON.stringify(before[1]) !== JSON.stringify(after[1])) {
        r.fails.push(`the e-LOG desk changed: before ${JSON.stringify(before[1])}, after ${JSON.stringify(after[1])}`);
    }
    return r;
}

/**
 * Checks the README sentence about the Settlement Desk tab. The one sentence that names "Settlement Desk" must say that the
 * tab is in OmniSyn's navigation and is not one of the numbered screens 1 to 8, and must not claim that no such screen or
 * tab exists. The sentence right after it (which refers to the tab as "it") must say the walkthrough never opens it.
 * Returns a list of problems (empty when the text is right).
 */
export function settlementProblems(src) {
    const out = [];
    const sentences = src.split(/\n\s*\n/).flatMap((para) => para.replace(/\n/g, ' ').split(/(?<=[.!?])\s+(?=[A-Z`])/));
    const at = sentences.flatMap((x, i) => (/Settlement Desk/.test(x) ? [i] : []));
    if (at.length !== 1) {
        out.push(`README must have exactly one sentence that names "Settlement Desk", found ${at.length}`);
        return out;
    }
    const sent = sentences[at[0]];
    if (/\bthere is no\b|\bno (OmniSyn )?(screen|tab)\b|\bdoes not (exist|have)\b|\bno such\b|\bnot (a|an) (OmniSyn )?(screen|tab)\b|\bdoes ?n[o']t\b[^.]{0,20}\bexist/i.test(sent)) {
        out.push(`README claims that no "Settlement Desk" screen or tab exists: ${sent.slice(0, 140)}`);
    }
    if (!/\bnavigation\b/i.test(sent) || !/\btab\b/i.test(sent)) {
        out.push('the "Settlement Desk" sentence does not say that it is a tab in the OmniSyn navigation');
    }
    if (!/\bnot one of the (numbered )?screens 1 to 8\b/i.test(sent)) {
        out.push('the "Settlement Desk" sentence does not say that it is not one of screens 1 to 8');
    }
    const next = sentences[at[0] + 1] ?? '';
    if (!/\b(never|do not|does not)\b[^.]{0,40}\bopen/i.test(next) || !/\bit\b/i.test(next)) {
        out.push('the sentence after the "Settlement Desk" sentence does not say that the walkthrough never opens it');
    }
    return out;
}

/** Negative self-test of settlementProblems: the real README text passes, bad sentences fail. */
export function k_settlement_selftest() {
    const r = res();
    const good = 'OmniSyn\'s navigation also has a tab "Settlement Desk" (a finance screen that is not one of the numbered screens 1 to 8). The module and this walkthrough never open it.';
    if (settlementProblems(good).length !== 0) {
        r.fails.push(`self-test: a correct sentence was rejected: ${settlementProblems(good).join('; ')}`);
    }
    const bad = {
        'no such tab': 'There is no "Settlement Desk" screen or tab in OmniSyn. The module and this walkthrough never open it.',
        'does not exist': 'OmniSyn\'s navigation tab "Settlement Desk" does not exist and is not one of the numbered screens 1 to 8. The walkthrough never opens it.',
        'missing never-open': 'OmniSyn\'s navigation also has a tab "Settlement Desk" that is not one of the numbered screens 1 to 8. The walkthrough shows it.',
        'numbered screen': 'OmniSyn\'s navigation also has a tab "Settlement Desk", screen 9. The walkthrough never opens it.',
        'not in navigation': 'The "Settlement Desk" is a page of OmniSyn that is not one of the numbered screens 1 to 8. The walkthrough never opens it.',
        'absent': 'OmniSyn has other screens. The walkthrough never opens it.',
    };
    for (const [label, sentence] of Object.entries(bad)) {
        if (settlementProblems(sentence).length === 0) {
            r.fails.push(`self-test: the bad text "${label}" was accepted`);
        }
    }
    if (settlementProblems(text(README)).length !== 0) {
        r.notes.push('the real README is judged by k12_readme_text');
    }
    return r;
}

// ---------------------------------------------------------------- criterion 12: README text of group K
export function k12_readme_text() {
    const r = res();
    const ro = roles();
    const k = kRows();
    const src = text(README);
    const kText = section(/^## K\. /);
    const rt = json(join(CAPTURE, 'readme-text.json')).steps;
    const kObs = JSON.stringify(k.map((x) => obsMap().get(x.id) ?? null));
    const obsFlat = kObs.replace(/(\d),(\d)/g, '$1$2');
    const typed = /CLM-\d|HITL-\d|\bS\$|\d{3,}|\b\d+\.\d\d\b/;
    for (const s of k) {
        const entry = JSON.stringify(rt[s.id] ?? {}).replace(/\b(S|ERR-)\d\d\b|SYN-P\d\d\b|\{[a-zA-Z]+\}/g, '');
        if (typed.test(entry)) {
            r.fails.push(`readme-text.json ${s.id} (step ${s.n}) has a typed claim reference or figure: ${typed.exec(entry)?.[0]}`);
        }
    }
    for (const s of k.filter((x) => x.system === 'omnisyn-backoffice')) {
        const entry = JSON.stringify(rt[s.id] ?? {}).replace(/\b(S|ERR-)\d\d\b|SYN-P\d\d\b|\{[a-zA-Z]+\}/g, '').replace(/Screen \d/g, '');
        if (/\b\d+\b/.test(entry)) {
            r.fails.push(`readme-text.json ${s.id} (step ${s.n}): a typed number or count: ${/\b\d+\b/.exec(entry)?.[0]}`);
        }
    }
    // every figure the K section prints is a value of observed.json
    const prose = kText.split('\n').filter((l) => !/^!\[|^### Step|^\[|\.png|capture of/.test(l)).join('\n').replace(/\d{4}-\d\d-\d\d/g, '').replace(/\b(S|ERR-)\d\d\b|SYN-P\d\d\b/g, '');
    for (const t of new Set(prose.match(/CLM-\d+|HITL-\d{8}-\d{4}/g) ?? [])) {
        if (!kObs.includes(t)) {
            r.fails.push(`K section prints ${t}, which is not in observed.json`);
        }
    }
    for (const t of new Set(prose.replace(/CLM-\d+|HITL-[\d-]+/g, '').match(/\d[\d,]*\.\d+|\d{3,}/g) ?? [])) {
        const plain = t.replace(/,/g, '');
        if (!obsFlat.includes(plain)) {
            r.fails.push(`K section prints the figure ${t}, which is not in the K records of observed.json`);
        }
    }
    // the records table
    const at = src.indexOf('Where a check shows up in OmniSyn');
    if (at < 0) {
        r.fails.push('README has no table "Where a check shows up in OmniSyn"');
    } else {
        const after = src.slice(at).split('\n');
        const head = after.findIndex((l) => /^\|/.test(l));
        const rows = [];
        for (let i = head; i >= 0 && i < after.length && /^\|/.test(after[i]); i++) {
            rows.push(after[i]);
        }
        const header = rows[0] ?? '';
        for (const col of ['Claims', 'Audit', 'Work Queue', 'e-LOG']) {
            if (!header.includes(col)) {
                r.fails.push(`records table header lacks "${col}": ${header.slice(0, 100)}`);
            }
        }
        for (const row of [ro.check, ro.held].filter(Boolean)) {
            const ref = obsMap().get(row.id)?.claimRef;
            const line = rows.find((l) => ref && l.includes(ref));
            if (!line) {
                r.fails.push(`records table has no row for the claim of step ${row.n} (${ref})`);
            } else if (!/not applicable/i.test(line)) {
                r.fails.push(`records table row of ${ref} does not say e-LOG is "not applicable"`);
            }
        }
        const held = obsMap().get(ro.held?.id)?.claimRef;
        const heldRow = rows.find((l) => held && l.includes(held));
        if (heldRow && !/Work Queue|queue|task|HITL-/i.test(heldRow.replace(header, ''))) {
            r.fails.push('records table row of the held claim does not show the Work Queue');
        }
    }
    // re-checking the same fee sheet content returns the same claim (keywords, not exact wording)
    const same = kText.split(/\n\s*\n/).find((para) => /same (claim|reference)/i.test(para) && /audit/i.test(para) && /\b(one|single)\b/i.test(para) && /(re-?check|check(ed)? again|three checks|same (fee sheet|content))/i.test(para));
    if (!same) {
        r.fails.push('K section does not say that re-checking the same fee sheet content returns the same claim (one claim and one audit row from the three checks)');
    }
    // the introduction explains why a printout before Save is the total-only case
    const intro = kText.split(/\n\s*\n/).find((para) => /before/i.test(para) && /save|saving|saved/i.test(para) && /total/i.test(para) && /(until|before) (the clerk presses |you press )?\*{0,2}Save|not (yet )?(stored|saved)|until Save/i.test(para) && /only/i.test(para));
    if (!intro) {
        r.fails.push('K section does not say that a printout before saving is the total-only case, because the dropdown lines are not stored until Save');
    }
    // Settlement Desk is a tab in OmniSyn's navigation, not one of the numbered screens 1 to 8, and the walkthrough never opens it.
    for (const p of settlementProblems(src)) {
        r.fails.push(p);
    }
    // (c) it is not the name of a numbered screen 1 to 8 or of a step
    for (const st of scenarioSteps()) {
        for (const f of [st.title, st.id, st.slug]) {
            if (/Settlement[ -]Desk/i.test(String(f))) {
                r.fails.push(`step ${st.n} (${st.id}) uses "Settlement Desk" as a name: ${f}`);
            }
        }
    }
    ls_loop: for (const [i, l] of src.split('\n').entries()) {
        if (!/Settlement Desk/.test(l)) {
            continue ls_loop;
        }
        if (/^#{1,6} /.test(l) || /Screen [1-8]\b[^.\n]{0,30}(is|called|named|=|:)\s*["`*]*Settlement Desk/.test(l) || /^\|[^\n]*\bScreen [1-8]\b[^\n]*Settlement Desk/.test(l)) {
            r.fails.push(`README.md:${i + 1}: "Settlement Desk" used as the name of a screen or a heading: ${l.slice(0, 100)}`);
        }
    }
    for (const w of ['Claimable total', 'Split', 'printout']) {
        if (!kText.includes(w)) {
            r.fails.push(`K section does not name "${w}" as a place where the settlement is shown`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 13: secrets over the new PNGs
export function k13_new_png_secrets() {
    const r = res();
    const k = kRows();
    const names = ['OMNISYN_INTEGRATION_KEY', 'OMNISYN_INTEGRATION_ID', 'OMNISYN_BASE_URL', 'OMNISYN_WEB_PASSWORD', 'OPENEMR_ADMIN_PASSWORD'];
    const secrets = names.map((n) => [n, process.env[n]]).filter(([, v]) => v && v.length >= 8);
    for (const s of k) {
        for (const kind of ['input', 'output']) {
            const f = `${s.n}-${s.slug}-${kind}.png`;
            const p = join(SHOTS, f);
            if (!existsSync(p)) {
                r.fails.push(`${f} is missing (the capture of group K has not run)`);
                continue;
            }
            const b = readFileSync(p);
            const body = b.toString('latin1');
            for (const [n, v] of secrets) {
                if (body.includes(Buffer.from(v, 'utf8').toString('latin1'))) {
                    r.fails.push(`${f}: contains the value of ${n} (value not shown)`);
                }
            }
            // text chunks (tEXt, zTXt, iTXt, eXIf) carry no URL, token or header
            let off = 8;
            while (off + 12 <= b.length) {
                const len = b.readUInt32BE(off);
                const type = b.subarray(off + 4, off + 8).toString('latin1');
                const data = b.subarray(off + 8, off + 8 + len).toString('latin1');
                if (['tEXt', 'zTXt', 'iTXt', 'eXIf'].includes(type) && /https?:\/\/|Bearer|eyJ|x-omnisyn|password/i.test(data)) {
                    r.fails.push(`${f}: ${type} chunk holds a URL, token or header`);
                }
                off += 12 + len;
            }
        }
    }
    if (secrets.length === 0) {
        r.notes.push('no OMNISYN_*/OPENEMR_ADMIN_PASSWORD value of 8 or more characters in the environment: values NOT scanned in the new PNGs (chunk scan only)');
    }
    // the K section and K records carry no key-shaped token
    const kObs = JSON.stringify(k.map((x) => obsMap().get(x.id) ?? null));
    for (const t of (kObs + text(README)).match(/(?<![A-Za-z0-9_-])[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-])/g) ?? []) {
        if (/[A-Z]/.test(t) && /[a-z]/.test(t) && /\d/.test(t)) {
            r.fails.push('a 43-character base64url-shaped token in README or the K records');
        }
    }
    if (/Bearer |eyJ[A-Za-z0-9_-]|x-omnisyn[\w-]*\s*[:=]\s*\S/i.test(kObs)) {
        r.fails.push('a bearer, JWT or x-omnisyn header value in the K records');
    }
    const staged = sh(['diff', '--cached', '--name-only']) ?? '';
    if (staged.split('\n').some((p) => /(^|\/)\.env/.test(p))) {
        r.fails.push('an .env file is staged');
    }
    return r;
}

// ---------------------------------------------------------------- static checks of the capture code
/**
 * Checks the page request logger of omnisyn-web.mjs (comments already stripped). Every non-GET/HEAD/OPTIONS request goes to
 * this.writes, except POST .../auth/login (counted in authRequests) and POST .../auth/logout (counted in signOutLog): the web app signs
 * a demo user out itself after the idle time of the role, so those two are not writes to a claim. Nothing else may be skipped.
 * Returns the list of problems (empty when the logger matches).
 */
export function requestLoggerProblems(webCode) {
    const problems = [];
    const start = webCode.indexOf("this.page.on('request'");
    if (start < 0) {
        return ["no page.on('request') listener"];
    }
    const end = webCode.indexOf('await this.login()', start);
    const body = webCode.slice(start, end < 0 ? start + 1500 : end);
    const gate = /if \(request\.method\(\) !== 'GET' && request\.method\(\) !== 'HEAD' && request\.method\(\) !== 'OPTIONS'\) \{/;
    if (!gate.test(body)) {
        problems.push('the listener does not act on every method other than GET, HEAD and OPTIONS');
    }
    const login = /if \(request\.method\(\) === 'POST' && \/\^\(\\\/api\)\?\\\/auth\\\/login\$\/\.test\(path\)\) \{\s*this\.authRequests \+= 1;\s*return;\s*\}/;
    const logout = /if \(request\.method\(\) === 'POST' && \/\^\(\\\/api\)\?\\\/auth\\\/logout\$\/\.test\(path\)\) \{\s*this\.signOutLog\.push\(this\.user\);\s*return;\s*\}/;
    if (!login.test(body)) {
        problems.push('the sign-in request (anchored POST /auth/login) is not excluded and counted in authRequests');
    }
    if (!logout.test(body)) {
        problems.push('the sign-out request (anchored POST /auth/logout) is not excluded and counted in signOutLog');
    }
    if ((body.match(/\breturn\b/g) ?? []).length !== 2) {
        problems.push('the listener returns in other places than the two auth exclusions (a general skip)');
    }
    if (!/this\.writes\.push\(\{ method: request\.method\(\), path \}\);/.test(body)) {
        problems.push('the listener does not push method and path of the other requests to this.writes');
    }
    if (!/signOutLog\.push[\s\S]*writes\.push/.test(body)) {
        problems.push('writes.push does not come after the two exclusions');
    }
    return problems;
}

export function k_static_capture() {
    const r = res();
    const cap = text(join(CAPTURE, 'capture.mjs'));
    const code = cap.replace(/^\s*(\*|\/\/|\/\*).*$/gm, '');
    const go = /const GROUP_ORDER = \[([^\]]*)\]/.exec(code)?.[1].match(/'[A-Z]'/g)?.map((x) => x[1]) ?? [];
    const iG = go.indexOf('G');
    const iK = go.indexOf('K');
    const iF = go.indexOf('F');
    if (!(iK >= 0 && iG >= 0 && iF >= 0 && iG < iK && iK < iF)) {
        r.fails.push(`GROUP_ORDER is [${go}], K must run after G and before F`);
    }
    const out = /const OUT_OF_FILE_ORDER = \[([^\]]*)\]/.exec(code)?.[1].match(/'[A-Z]'/g)?.map((x) => x[1]) ?? [];
    for (const g of ['H', 'I', 'J', 'K']) {
        if (!out.includes(g)) {
            r.fails.push(`OUT_OF_FILE_ORDER [${out}] lacks ${g}`);
        }
    }
    const bo = /const BACKOFFICE_GROUPS = \[([^\]]*)\]/.exec(code)?.[1].match(/'[A-Z]'/g)?.map((x) => x[1]) ?? [];
    if (!bo.includes('K')) {
        r.fails.push(`BACKOFFICE_GROUPS [${bo}] lacks K`);
    }
    const screens = /const BACKOFFICE_SCREENS = \[([^\]]*)\]/.exec(code)?.[1].split(',').map((x) => Number(x.trim())) ?? [];
    if (screens.join() !== '2,3,4,6,7') {
        r.fails.push(`BACKOFFICE_SCREENS is [${screens}], expected 2,3,4,6,7`);
    }
    // group K needs the admin login (step 73 reads the OpenEMR log): K is in ADMIN_GROUPS and the start-up test on ADMIN_GROUPS exits 2
    const admin = /const ADMIN_GROUPS = \[([^\]]*)\]/.exec(code)?.[1].match(/'[A-Z]'/g)?.map((x) => x[1]) ?? [];
    if (!admin.includes('K')) {
        r.fails.push(`ADMIN_GROUPS [${admin}] lacks K (step 73 needs the admin login)`);
    }
    if (!/ADMIN_GROUPS\.some\(\(g\) => groups\.has\(g\)\)\s*&&\s*\(adminUser === ''\s*\|\|\s*adminPassword === ''\)\)\s*\{\s*fail2\(/.test(code)) {
        r.fails.push('capture.mjs does not exit 2 when an ADMIN_GROUPS group is requested without OPENEMR_ADMIN_USER and OPENEMR_ADMIN_PASSWORD');
    }
    const names = /const SCREEN_NAMES = \{([^}]*)\}/.exec(text(join(CAPTURE, 'render-readme.mjs')))?.[1] ?? '';
    if (!/4:\s*'Claims Decision Engine'/.test(names)) {
        r.fails.push("render-readme.mjs SCREEN_NAMES lacks 4: 'Claims Decision Engine'");
    }
    // read only: the mechanism is (1) a network listener that records every non-GET request of the OmniSyn page, (2) a filter that
    // counts the decision requests, (3) a start mark before the four OmniSyn steps and (4) a recorded and asserted count of 0.
    const webSrc = text(join(CAPTURE, 'omnisyn-web.mjs'));
    const webCode = webSrc.replace(/^\s*(\*|\/\/|\/\*).*$/gm, '');
    for (const problem of requestLoggerProblems(webCode)) {
        r.fails.push(`omnisyn-web.mjs page.on('request'): ${problem}`);
    }
    const filt = /decisionsSince\(\)\s*\{[\s\S]*?\.filter\(\(w\) => (\/[^/]+\/[a-z]*)\.test\(w\.path\)\)/.exec(webCode)?.[1];
    if (!filt) {
        r.fails.push('omnisyn-web.mjs decisionsSince() does not filter this.writes by a path pattern');
    } else {
        const re = new RegExp(filt.slice(1, filt.lastIndexOf('/')), filt.slice(filt.lastIndexOf('/') + 1));
        for (const path of ['/api/claims/CLM-1/decision', '/api/claims/CLM-1/adjudication', '/api/hitl/tasks/HITL-20261222-0001/decide', '/api/hitl/tasks/HITL-20261222-0001/decision']) {
            if (!re.test(path)) {
                r.fails.push(`the decision filter ${filt} does not match ${path}`);
            }
        }
        for (const path of ['/api/claims', '/api/claims/CLM-1', '/api/audit']) {
            if (re.test(path)) {
                r.fails.push(`the decision filter ${filt} matches the read path ${path}`);
            }
        }
    }
    const fnBody = (name) => {
        const m = new RegExp(`(?:async )?function ${name}\\s*\\([^)]*\\)\\s*\\{`).exec(code);
        if (!m) {
            return null;
        }
        let depth = 0;
        for (let i = m.index + m[0].length - 1; i < code.length; i++) {
            if (code[i] === '{') {
                depth++;
            } else if (code[i] === '}' && --depth === 0) {
                return code.slice(m.index, i + 1);
            }
        }
        return null;
    };
    const kFns = ['runGroupK', 'runClaimsListStep', 'runClaimDetailStep', 'runQueueHeldStep', 'runAuditValidationsStep', 'runTrailRecordStep'];
    const found = new Map(kFns.map((n) => [n, fnBody(n)]));
    for (const [n, body] of found) {
        if (body === null) {
            r.fails.push(`capture.mjs has no function ${n} for group K`);
        }
    }
    // no call that decides, answers, posts or submits anywhere in the group K functions
    const forbiddenCall = /\.(decide|writeReason|canDecide)\(|\bfetch\(|\.(post|put|patch|delete)\(|getByRole\([^)]*(adjudicat|decide|approve|reject|dismiss|submit)|\.(submit|requestSubmit)\(|reset-demo|omnisyn-reset/i;
    for (const [n, body] of found) {
        if (body && forbiddenCall.test(body)) {
            r.fails.push(`capture.mjs ${n}: ${forbiddenCall.exec(body)?.[0]} (group K is read only on the OmniSyn side)`);
        }
    }
    const grp = found.get('runGroupK') ?? '';
    const iMark = grp.indexOf('site.beginReadOnly()');
    const iFirst = grp.indexOf("'omnisyn-claims-list'");
    if (iMark < 0 || iFirst < 0 || iMark > iFirst) {
        r.fails.push('runGroupK does not call site.beginReadOnly() before the first OmniSyn step (omnisyn-claims-list)');
    }
    const all = [...found.values()].filter(Boolean).join('\n');
    if (!/decisionsPosted:\s*site\.decisionsSince\(\)/.test(all)) {
        r.fails.push('group K does not record decisionsPosted from site.decisionsSince()');
    }
    if (!/decisionsSince\(\)[\s\S]{0,40}!==\s*0[\s\S]{0,200}problems\.push\(/.test(all) && !/const decisionsPosted = site\.decisionsSince\(\);[\s\S]{0,60}if \(decisionsPosted !== 0\)[\s\S]{0,120}problems\.push\(/.test(all)) {
        r.fails.push('group K does not fail the run when decisionsSince() is not 0');
    }
    // the read-only helpers of the web class
    const forbidden = /\bdecide\w*\s*\(|adjudicat\w*\s*\(|reset-demo|omnisyn-reset|method:\s*['"](?:POST|PUT|PATCH|DELETE)/i;
    for (const name of ['openClaims', 'searchClaim', 'openClaim']) {
        const m = new RegExp(`async ${name}\\([^)]*\\)\\s*\\{[\\s\\S]*?\\n    \\}\\n`).exec(webSrc);
        if (!m) {
            r.fails.push(`omnisyn-web.mjs has no method ${name}`);
        } else if (forbidden.test(m[0].replace(/^\s*(\*|\/\/).*$/gm, ''))) {
            r.fails.push(`omnisyn-web.mjs ${name}: ${forbidden.exec(m[0])?.[0]} (group K is read only on the OmniSyn side)`);
        } else if (/click\([^)]*(adjudicat|decid|decision|submit|approve|reject|dismiss)/i.test(m[0])) {
            r.fails.push(`omnisyn-web.mjs ${name} clicks a decision control`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- walkthrough refresh, round 2: README hygiene and trail records
const TRAIL_STEPS = ['68', '69', '70', '71', '72'];
const TASK_REF = /HITL-\d{8}-\d{4}/g;

function readmeStep(n) {
    return steps().find((s) => s.n === n);
}

/** Lines recorded by a trail step: fee-sheet lines (code, description, fee) and printout items (description, fee). */
function recordedLines(o) {
    const out = [];
    for (const key of ['lines', 'savedLines']) {
        for (const [i, l] of (Array.isArray(o[key]) ? o[key] : []).entries()) {
            out.push({ where: `${key}[${i}]`, l, needCode: true });
        }
    }
    for (const [i, l] of (Array.isArray(o.printoutItems) ? o.printoutItems : []).entries()) {
        out.push({ where: `printoutItems[${i}]`, l, needCode: false });
    }
    return out;
}

function blank(v) {
    return v === undefined || v === null || String(v).trim() === '' || /^(undefined|null|NaN|\[object Object\])$/.test(String(v).trim());
}

// requirement 1: no "undefined" / "[object Object]" / "NaN" in the README, every recorded trail line complete
export function k_readme_no_placeholders_and_complete_lines() {
    const r = res();
    text(README).split('\n').forEach((line, i) => {
        for (const re of [/\bundefined\b/, /\bNaN\b/, /\[object Object\]/]) {
            if (re.test(line)) {
                r.fails.push(`README.md:${i + 1}: contains "${re.exec(line)[0]}": ${line.trim().slice(0, 100)}`);
            }
        }
    });
    const obs = obsMap();
    let checked = 0;
    for (const n of TRAIL_STEPS) {
        const row = scenarioSteps().find((s) => s.n === n);
        const o = row ? obs.get(row.id) : undefined;
        if (!o) {
            r.fails.push(`observed.json has no record for step ${n}`);
            continue;
        }
        for (const { where, l, needCode } of recordedLines(o)) {
            checked++;
            const missing = [];
            if (blank(l?.description)) {
                missing.push('description');
            }
            if (needCode && blank(l?.code)) {
                missing.push('code');
            }
            const amount = l?.fee ?? l?.amount;
            if (blank(amount) || num(amount) === null) {
                missing.push('amount');
            }
            if (missing.length > 0) {
                r.fails.push(`observed.json step ${n} ${where}: empty or invalid ${missing.join(', ')} (${JSON.stringify(l).slice(0, 120)})`);
            }
        }
        // the README tables of these steps have no empty cell
        const body = readmeStep(n)?.body ?? '';
        for (const line of body.split('\n').filter((x) => /^\|/.test(x) && !/^\|[\s:|-]+$/.test(x))) {
            if (cellsOf(line).some((c) => c === '')) {
                r.fails.push(`README step ${n}: table row with an empty cell: ${line.slice(0, 100)}`);
            }
        }
    }
    r.notes.push(`${checked} recorded lines of steps ${TRAIL_STEPS[0]} to ${TRAIL_STEPS[TRAIL_STEPS.length - 1]} checked`);
    return r;
}

function cellsOf(line) {
    return line.trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map((c) => c.trim());
}

const CREATED_FLAGS = ['createdDuringCheck', 'taskCreatedDuringCheck', 'createdByCheck', 'isNew', 'newlyCreated'];
const AGE_FIELDS = ['taskAge', 'taskAgeDays', 'age', 'ageDays'];
const BEFORE_LISTS = ['olderPendingTasks', 'taskRefsBefore', 'taskRefsBeforeCheck', 'pendingTaskRefsBefore', 'tasksBeforeCheck', 'tasksBefore'];

/** Task reference of a record field that is either the reference string or an object with a taskRef. */
function refOf(x) {
    return typeof x === 'string' ? x : (x && typeof x === 'object' && typeof x.taskRef === 'string' ? x.taskRef : undefined);
}

function refsOf(list) {
    return (Array.isArray(list) ? list : []).map((t) => (typeof t === 'string' ? t : t?.taskRef)).filter(Boolean);
}

/** Does any record show that the task `ref` was created by the S34 check (age 0, flag, or absent from a before-list)? */
function createdByCheck(ref, records) {
    for (const o of records) {
        if (!o) {
            continue;
        }
        const own = [o, ...(Array.isArray(o.tasks) ? o.tasks.filter((t) => t?.taskRef === ref) : [])];
        for (const x of own) {
            if (CREATED_FLAGS.some((f) => x[f] === true) && (x === o ? refOf(o.createdTask ?? o.taskRef ?? o.heldTaskRef ?? o.createdTaskRef) === ref || o.tasks : true)) {
                return true;
            }
            if (AGE_FIELDS.some((f) => x[f] === 0) && (x !== o ? true : refOf(o.createdTask ?? o.taskRef ?? o.heldTaskRef ?? o.createdTaskRef) === ref)) {
                return true;
            }
        }
        for (const f of BEFORE_LISTS) {
            if (Array.isArray(o[f]) && !refsOf(o[f]).includes(ref)) {
                return true;
            }
        }
    }
    return false;
}

// requirement 2: steps 76 and 77 name the task created by the SYN-P06 (S34) check, the same id on both
export function k_held_task_is_the_created_one() {
    const r = res();
    const obs = obsMap();
    const rows = scenarioSteps();
    const held = rows.find((s) => s.n === '74');
    const detail = rows.find((s) => s.n === '76');
    const queue = rows.find((s) => s.n === '77');
    const o74 = held && obs.get(held.id);
    const o76 = detail && obs.get(detail.id);
    const o77 = queue && obs.get(queue.id);
    for (const [n, o] of [['74', o74], ['76', o76], ['77', o77]]) {
        if (!o) {
            r.fails.push(`observed.json has no record for step ${n}`);
        }
    }
    if (!o76 || !o77) {
        return r;
    }
    const named = (o) => refOf(o.createdTask ?? o.taskRef ?? o.heldTaskRef ?? o.createdTaskRef);
    let id76 = named(o76);
    const tasks = Array.isArray(o76.tasks) ? o76.tasks : [];
    if (id76 === undefined) {
        const flagged = tasks.filter((t) => CREATED_FLAGS.some((f) => t[f] === true) || AGE_FIELDS.some((f) => t[f] === 0));
        if (flagged.length === 1) {
            id76 = flagged[0].taskRef;
        } else if (tasks.length === 1) {
            id76 = tasks[0].taskRef;
        } else {
            r.fails.push(`step 76 lists ${tasks.length} tasks (${tasks.map((t) => t.taskRef).join(', ')}) and records none as the task created by the check (no taskRef/heldTaskRef/createdTaskRef field, no flag ${CREATED_FLAGS[0]}, no age 0)`);
        }
    }
    const id77 = named(o77);
    if (id77 === undefined) {
        r.fails.push('step 77 records no task reference');
    }
    if (id76 !== undefined && id77 !== undefined && id76 !== id77) {
        r.fails.push(`step 76 names task ${id76} but step 77 names ${id77}: they must be the same task`);
    }
    const id = id77 ?? id76;
    if (id76 !== undefined && tasks.length > 0 && !refsOf(tasks).includes(id76)) {
        r.fails.push(`step 76 createdTask ${id76} is not among the tasks listed on the page (${refsOf(tasks).join(', ')})`);
    }
    if (Array.isArray(o76.olderPendingTasks) && id76 !== undefined && refsOf(o76.olderPendingTasks).includes(id76)) {
        r.fails.push(`step 76 createdTask ${id76} is listed in olderPendingTasks (the older task, not the one the check created)`);
    }
    const provenance = id !== undefined && createdByCheck(id, [o74, o76, o77]);
    if (id !== undefined && !provenance) {
        r.fails.push(`task ${id}: no record shows it was created by the S34 check (need age 0, a ${CREATED_FLAGS.join('/')} flag, or a before-the-check task list without it on step 74, 76 or 77)`);
    }
    // README: the same id on both steps, and the wording claims only what observed.json shows
    const b76 = readmeStep('76')?.body ?? '';
    const b77 = readmeStep('77')?.body ?? '';
    const ids76 = new Set(b76.match(TASK_REF) ?? []);
    const ids77 = new Set(b77.match(TASK_REF) ?? []);
    if (id !== undefined) {
        if (!ids76.has(id)) {
            r.fails.push(`README step 76 does not name task ${id}`);
        }
        if (!ids77.has(id)) {
            r.fails.push(`README step 77 does not name task ${id}`);
        }
        const accidentLine = b77.split('\n').find((l) => /^- Accident/.test(l)) ?? '';
        const inLine = accidentLine.match(TASK_REF) ?? [];
        if (inLine.length > 0 && !inLine.includes(id)) {
            r.fails.push(`README step 77 accident bullet names ${inLine.join(', ')}, not the task ${id} of the check`);
        }
    }
    if (/the task of the held claim/i.test(text(README)) && !provenance) {
        r.fails.push('README calls a task "the task of the held claim" but observed.json does not show it was created during the S34 check (task age 0 / absent before the check)');
    }
    return r;
}

// requirement 3: step 68 records the dropdown option labels; step 69 records claim type and care setting sent; README cites them
export function k_dropdown_labels_and_check_values() {
    const r = res();
    const obs = obsMap();
    const rows = scenarioSteps();
    const o68 = obs.get(rows.find((s) => s.n === '68')?.id);
    const o69 = obs.get(rows.find((s) => s.n === '69')?.id);
    if (!o68 || !o69) {
        r.fails.push('observed.json has no record for step 68 or 69');
        return r;
    }
    const raw = o68.dropdownOptions ?? o68.dropdownOptionLabels ?? o68.dropdownLabels;
    const labels = (Array.isArray(raw) ? raw : []).map((x) => (typeof x === 'string' ? x : x?.label ?? x?.text));
    const ids = Array.isArray(o68.dropdownOptionIds) ? o68.dropdownOptionIds : [];
    if (labels.length === 0) {
        r.fails.push('step 68 records no option labels (dropdownOptions / dropdownOptionLabels / dropdownLabels array of texts)');
    } else {
        if (ids.length > 0 && labels.length !== ids.length) {
            r.fails.push(`step 68 records ${labels.length} option labels but ${ids.length} option ids`);
        }
        labels.forEach((l, i) => {
            if (blank(l)) {
                r.fails.push(`step 68 option label ${i} is empty`);
            } else if (ids[i] !== undefined && !String(l).startsWith(ids[i])) {
                r.fails.push(`step 68 option label "${l}" does not belong to option id ${ids[i]}`);
            } else if (String(l).trim() === ids[i]) {
                r.fails.push(`step 68 option label "${l}" is only the id, not the label text`);
            }
        });
        const body68 = readmeStep('68')?.body ?? '';
        for (const l of labels.filter((x) => !blank(x))) {
            if (!body68.includes(String(l))) {
                r.fails.push(`README step 68 does not cite the option label "${l}"`);
            }
        }
    }
    const scenario = demoScenario(TRAIL_SCENARIO);
    const wantType = scenario?.panel?.claimType;
    const wantCare = scenario?.panel?.careSetting;
    const type = pick(o69, KEY_ALIASES.claimType);
    const care = pick(o69, KEY_ALIASES.careSetting);
    if (blank(type)) {
        r.fails.push(`step 69 records no claim type sent with the Check (fields ${KEY_ALIASES.claimType.join('/')})`);
    } else if (wantType !== undefined && type !== wantType) {
        r.fails.push(`step 69 claim type ${type} differs from ${TRAIL_SCENARIO} in demo_scenarios.json (${wantType})`);
    }
    if (blank(care)) {
        r.fails.push(`step 69 records no care setting sent with the Check (fields ${KEY_ALIASES.careSetting.join('/')})`);
    } else if (wantCare !== undefined && care !== wantCare) {
        r.fails.push(`step 69 care setting ${care} differs from ${TRAIL_SCENARIO} in demo_scenarios.json (${wantCare})`);
    }
    const o74 = obs.get(rows.find((x) => x.n === '74')?.id);
    const held = demoScenario(HELD_SCENARIO);
    if (o74) {
        const t74 = pick(o74, KEY_ALIASES.claimType);
        const c74 = pick(o74, KEY_ALIASES.careSetting);
        if (!blank(t74) && held?.panel?.claimType !== undefined && t74 !== held.panel.claimType) {
            r.fails.push(`step 74 claim type ${t74} differs from ${HELD_SCENARIO} (${held.panel.claimType})`);
        }
        if (!blank(c74) && held?.panel?.careSetting !== undefined && c74 !== held.panel.careSetting) {
            r.fails.push(`step 74 care setting ${c74} differs from ${HELD_SCENARIO} (${held.panel.careSetting})`);
        }
    }
    const body69 = readmeStep('69')?.body ?? '';
    if (!blank(type) && !new RegExp(`claim type[^\\n]{0,80}${String(type)}`, 'i').test(body69)) {
        r.fails.push(`README step 69 does not cite the claim type ${type} sent with the Check`);
    }
    if (!blank(care) && !new RegExp(`care setting[^\\n]{0,80}${String(care)}`, 'i').test(body69)) {
        r.fails.push(`README step 69 does not cite the care setting ${care} sent with the Check`);
    }
    return r;
}

// requirement 4: no "(hidden in the walkthrough)" as an actor label in README tables
export function k_no_hidden_actor_label() {
    const r = res();
    text(README).split('\n').forEach((line, i) => {
        if (/^\|/.test(line) && /\(hidden in the walkthrough\)/.test(line)) {
            r.fails.push(`README.md:${i + 1}: table row uses "(hidden in the walkthrough)" as a label: ${line.trim().slice(0, 110)}`);
        }
    });
    return r;
}

// ---------------------------------------------------------------- the PDF is regenerated from the README by capture/make-pdf.mjs
const SECRET_ENV = ['OMNISYN_INTEGRATION_KEY', 'OMNISYN_INTEGRATION_ID', 'OMNISYN_WEB_PASSWORD', 'OMNISYN_WEB_USER', 'OPENEMR_ADMIN_PASSWORD', 'OPENEMR_ADMIN_USER'];

function tool(cmd, args) {
    try {
        return execFileSync(cmd, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'], maxBuffer: 256 * 1024 * 1024 });
    } catch {
        return null;
    }
}

const alnum = (s) => s.replace(/[^\p{L}\p{N}]+/gu, '').toLowerCase();

/** Page count of a PDF, or null when pdfinfo cannot read it. */
function pdfPages(path) {
    const m = /^Pages:\s+(\d+)/m.exec(tool('pdfinfo', [path]) ?? '');
    return m ? Number(m[1]) : null;
}

/**
 * paths (all optional, for tests on copies): readme, pdf, makePdf, shots, dropdownShots, minPages and totalSteps (default: every scenarios.json step; 78 before group L).
 */
export function k_pdf_regenerated(paths = {}) {
    const r = res();
    const readmePath = paths.readme ?? README;
    const pdfPath = paths.pdf ?? join(WALK, 'omnisyn-walkthrough.pdf');
    const makePdf = paths.makePdf ?? join(CAPTURE, 'make-pdf.mjs');
    const shotsDir = paths.shots ?? SHOTS;
    const ddDir = paths.dropdownShots ?? DROPDOWN_SHOTS;
    const src = readFileSync(readmePath, 'utf8');
    const totalSteps = paths.totalSteps ?? scenarioSteps().length;

    // (a) the script
    if (!existsSync(makePdf)) {
        r.fails.push('capture/make-pdf.mjs does not exist');
    } else {
        const code = readFileSync(makePdf, 'utf8');
        if (!/(from\s+|import\s*\(\s*|require\s*\(\s*)['"]playwright-core['"]/.test(code)) {
            r.fails.push('make-pdf.mjs does not import playwright-core');
        }
        if (!/['"]--check['"]/.test(code)) {
            r.fails.push('make-pdf.mjs has no --check mode');
        }
        if (!/['"]--verify['"]/.test(code)) {
            r.fails.push('make-pdf.mjs has no --verify mode');
        }
        for (const name of SECRET_ENV) {
            if (code.includes(name)) {
                r.fails.push(`make-pdf.mjs references the secret env name ${name}`);
            }
        }
        if (/process\.env\.\w*(KEY|PASSWORD|SECRET|TOKEN)\w*|process\.env\[[^\]]*(KEY|PASSWORD|SECRET|TOKEN)/i.test(code)) {
            r.fails.push('make-pdf.mjs reads an environment variable whose name looks secret');
        }
    }

    // (b) the PDF
    const haveTools = tool('pdfinfo', ['-v']) !== null || existsSync('/usr/bin/pdfinfo');
    const pngs = (d) => (existsSync(d) ? readdirSync(d).filter((f) => f.endsWith('.png')).length : 0);
    const pages = haveTools && existsSync(pdfPath) ? pdfPages(pdfPath) : null;
    if (!existsSync(pdfPath)) {
        r.fails.push('omnisyn-walkthrough.pdf does not exist');
    } else if (!haveTools || tool('pdftotext', ['-v']) === null && !existsSync('/usr/bin/pdftotext')) {
        r.notes.push('pdfinfo/pdftotext are not installed on this host: the PDF content, page count and pdf-note figures are NOT verified');
    } else if (pages === null) {
        r.fails.push('pdfinfo cannot read omnisyn-walkthrough.pdf (not a valid PDF)');
    } else {
        const info = tool('pdfinfo', [pdfPath]) ?? '';
        if (!/^Title:\s+OmniSyn walkthrough\s*$/m.test(info)) {
            r.fails.push('PDF title is not "OmniSyn walkthrough"');
        }
        const minPages = paths.minPages ?? totalSteps;
        if (pages < minPages) {
            r.fails.push(`PDF has ${pages} pages, fewer than ${minPages} (one per step at minimum)`);
        }
        const txt = tool('pdftotext', ['-layout', pdfPath, '-']) ?? '';
        const flat = alnum(txt);
        const kHead = /^## K\.\s*(.+)$/m.exec(src)?.[1];
        if (!kHead) {
            r.fails.push('README has no "## K." heading');
        } else if (!flat.includes(alnum(kHead))) {
            r.fails.push(`PDF text lacks the group K heading "${kHead}"`);
        }
        // The claim references the group K records show (steps 75 and 76) come from the committed observed.json, never from a typed number.
        const kClaimRefs = new Set();
        for (const rec of json(join(CAPTURE, 'observed.json')).observed.filter((o) => o.step === '75' || o.step === '76')) {
            for (const c of rec.claims ?? []) {
                kClaimRefs.add(c.claimRef);
            }
            if (rec.claimRef !== undefined) {
                kClaimRefs.add(rec.claimRef);
            }
        }
        const claimRefs = [...kClaimRefs].filter((x) => /^CLM-\d+$/.test(String(x)));
        if (claimRefs.length === 0) {
            r.fails.push('observed.json records no claim reference in steps 75 and 76, the PDF text cannot be compared');
        }
        for (const ref of claimRefs) {
            if (!flat.includes(alnum(ref))) {
                r.fails.push(`PDF text lacks ${ref} (a claim reference recorded in observed.json steps 75 and 76)`);
            }
        }
        const readmeSteps = [...src.matchAll(/^### Step (\d{2,3}): (.*)$/gm)];
        const lastNo = String(totalSteps).padStart(2, '0');
        const last = readmeSteps.find((m) => m[1] === lastNo);
        if (!last) {
            r.fails.push(`README has no step ${lastNo}`);
        } else if (!flat.includes(alnum(last[2]))) {
            r.fails.push(`PDF text lacks the title of step ${lastNo}: ${last[2]}`);
        }
        if (readmeSteps.length !== totalSteps) {
            r.fails.push(`README has ${readmeSteps.length} step headings, expected ${totalSteps} (every scenarios.json step)`);
        }
        // every README heading must appear in full ("Step NN: title", whitespace-normalised), once each, in README order (the README is grouped, so numbers are not ascending)
        const ws = (t) => t.replace(/\s+/g, ' ');
        const pdfWs = ws(txt);
        const missing = [];
        let from = 0;
        let outOfOrder = false;
        for (const m of readmeSteps) {
            const want = ws(`Step ${m[1]}: ${m[2]}`).trim();
            const at = pdfWs.indexOf(want, from);
            if (at === -1) {
                missing.push(m[1]);
                if (pdfWs.includes(want)) {
                    outOfOrder = true;
                }
            } else {
                from = at + want.length;
            }
        }
        if (missing.length > 0) {
            r.fails.push(`PDF text lacks, or has out of README order, the full heading "Step NN: title" of step(s) ${missing.join(', ')}${outOfOrder ? ' (present but out of order)' : ''}`);
        }
        const pdfHeads = [...pdfWs.matchAll(/Step (\d{2,3}): /g)].map((m) => m[1]);
        if (pdfHeads.length !== totalSteps) {
            r.fails.push(`PDF text holds ${pdfHeads.length} "Step NN:" headings, expected exactly ${totalSteps}`);
        } else {
            const want = readmeSteps.map((m) => m[1]);
            if (pdfHeads.some((n, i) => n !== want[i])) {
                r.fails.push(`PDF "Step NN:" heading sequence differs from the README heading sequence: PDF ${pdfHeads.join(' ')} vs README ${want.join(' ')}`);
            }
        }
        // size against the referenced PNGs
        const refs = new Set([...src.matchAll(/\]\(((?:\.\/)?screenshots(?:-dropdown|-start)?\/[^)\s]+\.png)\)/g), ...src.matchAll(/src="((?:\.\/)?screenshots(?:-dropdown|-start)?\/[^"]+\.png)"/g)].map((m) => m[1].replace(/^\.\//, '')));
        let total = 0;
        for (const f of refs) {
            const abs = join(dirname(readmePath), f);
            if (existsSync(abs)) {
                total += statSync(abs).size;
            }
        }
        const size = statSync(pdfPath).size;
        if (refs.size === 0 || size < 0.6 * total) {
            r.fails.push(`PDF is ${size} bytes, below 60 percent of the ${total} bytes of the ${refs.size} PNGs the README references`);
        }
        r.notes.push(`PDF: ${pages} pages, ${size} bytes; ${refs.size} referenced PNGs, ${total} bytes`);
    }

    // (c) the pdf-note
    const note = /<!-- BEGIN pdf-note -->([\s\S]*?)<!-- END pdf-note -->/.exec(src)?.[1] ?? '';
    if (note === '') {
        r.fails.push('README has no pdf-note block');
    } else {
        const nSteps = pngs(shotsDir);
        const nDrop = pngs(ddDir);
        if (!new RegExp(`\\b${nSteps} step (screenshots|PNG)`).test(note)) {
            r.fails.push(`pdf-note does not say "${nSteps} step screenshots" (screenshots/ holds ${nSteps} PNGs)`);
        }
        if (!new RegExp(`\\b${nDrop} dropdown (screenshots|PNG)`).test(note)) {
            r.fails.push(`pdf-note does not say "${nDrop} dropdown screenshots" (screenshots-dropdown/ holds ${nDrop} PNGs)`);
        }
        for (const m of note.matchAll(/\b(\d+) (step|dropdown) (screenshots|PNG)/g)) {
            const want = m[2] === 'step' ? nSteps : nDrop;
            if (Number(m[1]) !== want) {
                r.fails.push(`pdf-note says "${m[0]}", the folder holds ${want}`);
            }
        }
        if (pages !== null) {
            if (!new RegExp(`\\b${pages} pages`).test(note)) {
                r.fails.push(`pdf-note does not say "${pages} pages" (pdfinfo says ${pages})`);
            }
            for (const m of note.matchAll(/\b(\d+) pages/g)) {
                if (Number(m[1]) !== pages) {
                    r.fails.push(`pdf-note says "${m[0]}", pdfinfo says ${pages}`);
                }
            }
        }
        if (!new RegExp(`steps? (0?1|1) to ${totalSteps}\\b`, 'i').test(note)) {
            r.fails.push(`pdf-note does not say "steps 1 to ${totalSteps}"`);
        }
        if (!note.includes('make-pdf.mjs')) {
            r.fails.push('pdf-note does not name make-pdf.mjs');
        }
        for (const bad of [/one-off/i, /stale/i, /no script/i]) {
            if (bad.test(note)) {
                r.fails.push(`pdf-note still contains the old wording ${bad}`);
            }
        }
    }

    // (d) the regenerate section
    const reg = src.split(/^## Regenerate the screenshots$/m)[1]?.split(/^## /m)[0] ?? '';
    if (!reg.includes('make-pdf.mjs')) {
        r.fails.push('"Regenerate the screenshots" does not mention make-pdf.mjs');
    }
    return r;
}

export const K_CHECKS = [
    ['K 2', 'checks-k.mjs:k2_rows', k2_rows],
    ['K 3', 'checks-k.mjs:k3_allow_list_helper', k3_allow_list_helper],
    ['K 5, 6, 16', 'checks-k.mjs:k5_readme_structure', k5_readme_structure],
    ['K 7', 'checks-k.mjs:k7_dropdown_and_saved_sheet', k7_dropdown_and_saved_sheet],
    ['K 8', 'checks-k.mjs:k8_checks', k8_checks],
    ['K 9', 'checks-k.mjs:k9_prints', k9_prints],
    ['K 10', 'checks-k.mjs:k10_audit_rows', k10_audit_rows],
    ['K 11', 'checks-k.mjs:k11_omnisyn_records', k11_omnisyn_records],
    ['K 12', 'checks-k.mjs:k12_readme_text', k12_readme_text],
    ['K 13', 'checks-k.mjs:k13_new_png_secrets', k13_new_png_secrets],
    ['recapture a', 'checks-k.mjs:k14_existing_untouched', () => k14_existing_untouched()],
    ['recapture b', 'checks-k.mjs:k_recapture_readme', () => k_recapture_readme()],
    ['recapture c', 'checks-k.mjs:k_recapture_observed', () => k_recapture_observed()],
    ['recapture d', 'checks-k.mjs:k_recapture_capture_static', () => k_recapture_capture_static()],
    ['recapture f', 'checks-k.mjs:k_recapture_pictures_changed', () => k_recapture_pictures_changed()],
    ['recapture g', 'checks-k.mjs:k_recapture_weak_illustration', () => k_recapture_weak_illustration()],
    ['recapture e', 'checks-k.mjs:k_recapture_figures', () => k_recapture_figures()],
    ['K PDF', 'checks-k.mjs:k_pdf_regenerated', () => k_pdf_regenerated()],
    ['K static', 'checks-k.mjs:k_static_capture', k_static_capture],
    ['K R2-1', 'checks-k.mjs:k_readme_no_placeholders_and_complete_lines', k_readme_no_placeholders_and_complete_lines],
    ['K R2-2', 'checks-k.mjs:k_held_task_is_the_created_one', k_held_task_is_the_created_one],
    ['K R2-3', 'checks-k.mjs:k_dropdown_labels_and_check_values', k_dropdown_labels_and_check_values],
    ['K R2-4', 'checks-k.mjs:k_no_hidden_actor_label', k_no_hidden_actor_label],
    ['K R4-1', 'checks-k.mjs:k_settlement_selftest', k_settlement_selftest],
];

void walk;
void relative;
void WALK;
