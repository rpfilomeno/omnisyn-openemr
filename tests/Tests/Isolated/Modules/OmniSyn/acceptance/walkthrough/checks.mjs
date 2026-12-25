/**
 * Value-checking acceptance checks for the redone OmniSyn walkthrough (plan docs/work/omnisyn-walkthrough-redo/plan.md,
 * criteria 1 to 12; plus docs/work/omnisyn-walkthrough-divergences/plan.md, criteria 1 to 13 in c13). Each check returns { fails: string[], notes: string[] }. Secret values are read from the process
 * environment only and are never printed.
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
import { Buffer } from 'node:buffer';
import process from 'node:process';
import { basename, dirname, join, relative, resolve } from 'node:path';
import {
    REPO, WALK, README, SHOTS, CAPTURE, EVIDENCE, MODULE, OWN_DIR, text, walk, parityRows, steps, section, pngInfo, tableByHeader,
    scenarioSteps, observedRecords, catalogue, norm30, json, DROPDOWN_SHOTS, START_SHOTS, BASE_STEPS, K_GROUP, K_END, L_GROUP, kRows, lRows, printoutPlan,
} from './lib.mjs';
import { K_CHECKS } from './checks-k.mjs';
import { pairOrder, pairBlocks } from './pair-model.mjs';

const STANDARD_LICENSE = 'https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3';
const VERSION = '2026-12-redo';
const SITE_LOCAL = 'SITE-LOCAL-1';
const SITE_LOCAL_TEXT = 'Site-local procedure (not in the MOH TOSP list)';
const GROUP_ORDER = ['A', 'B', 'C', 'D', 'E', 'G', 'F'];
// Round 2: the new steps (appended after step 40) belong to groups I and J, which may add README headings.
// The walkthrough refresh appends group K after step 67; its own heading sits between G and F (checks-k.mjs).
// Group L (the insurer in OmniSyn, steps after K_END) has its own heading between K and F (checks-l.mjs).
const NEW_GROUPS = ['I', 'J', 'K', 'L'];
// Steps 01 to 40 of the round-1 walkthrough; the round-2 steps are appended after them.
const ORIGINAL_STEPS = 40;
// Steps 01 to 67 (BASE_STEPS, 40 original + 27 of round 2) are unchanged. The size of the walkthrough is derived from
// scenarios.json (67 + N steps, two PNGs per step); the five dropdown pictures of the round-2 capture are the floor.
const DROPDOWN_PNG_FLOOR = 5;
// id:slug of steps 01 to 40 as of the round-1 commit; they must not change or move.
const ORIGINAL_SLUGS = [
    'login-picker:login-picker',
    'patient-search:patient-search',
    'new-encounter:new-encounter',
    'fee-sheet-toolbar:fee-sheet-toolbar',
    'S01:s01-cleared',
    'S02:s02-screening-blocked',
    'S03:s03-unbundling-advisory',
    'S18:s18-statutory-override',
    'S08:s08-minor-no-guardian',
    'ERR-15:err15-named-doctor',
    'ERR-18:err18-approved-log',
    'S10:s10-cdmp',
    'S12:s12-referral',
    'S25:s25-exclusion',
    'S31:s31-oncology-lines',
    'S44:s44-accident-reference',
    'S33:s33-diagnosis-code-match',
    'ERR-25:err25-cob-referred',
    'UNPRICED:unpriced-site-local',
    'S41:s41-no-identity-fields',
    'S34:s34-work-injury-unconfirmed',
    'S34-answer:s34-confirm-accident-answer',
    'S35:s35-work-injury-confirmed',
    'S36:s36-cap-spill',
    'S37:s37-window-expired',
    'S36-registry:accident-records-registry',
    'S38:s38-disputed-referred',
    'S39:s39-chronic-referred',
    'S38-rulings:mom-and-medical-rulings',
    'S40:s40-late-presentation',
    'S40-review:adjuster-review-late',
    'S22:s22-clean-claim',
    'S26:s26-clean-claim',
    'S22-elog:elog-desk-evidence',
    'settings:settings-page',
    'test-connection:test-connection',
    'replay-late-1:replay-late-delivery-1',
    'replay-late-2:replay-late-delivery-2',
    'replay-audit:audit-evidence',
    'reset-demo:reset-demo',
];
const EVIDENCE_SOURCE = 'clerk-parity-live-2026-12-14.json';
// Scenarios that were "checked live, not screenshotted" in round 1 and must now read "Captured, step NN".
const NOW_CAPTURED = ['S04', 'S05', 'S06', 'S07', 'S09', 'S11', 'S13', 'S14', 'S15', 'S16', 'S17', 'S19', 'S20', 'S21', 'S23', 'S24', 'S27', 'S28', 'S29', 'S30', 'S32', 'S42', 'S43', 'S45', 'S46', 'S47', 'S48'];
const DROPDOWN_PHRASE = 'In the dropdown, checked live, not screenshotted';
// No step diverges any more: S33 matches since OmniSyn PR #27 (issue #26) made the diagnosis match code-aware.
const DIVERGENT = new Set();
const AS_OF = '2026-11-27';
const DATED_STEPS = new Set(['S36', 'S44']);
// Round 2: S29 and S46 are dated the same way (visit dated AS_OF); only their date is required, not the long round-1 prose.
const DATED_NEW_STEPS = new Set(['S29', 'S46']);
const ALL_DATED = new Set([...DATED_STEPS, ...DATED_NEW_STEPS]);
const CLASS_P = ['REPLAY', 'S22', 'S26', 'S33', 'S34', 'S35', 'S36', 'S37', 'S38', 'S39', 'S40', 'ERR-25', 'ERR-27', 'UNPRICED'];
const TASK_TYPES = new Set(['CONFIRM_ACCIDENT', 'MOM_RULING', 'MEDICAL_OFFICER', 'ADJUSTER_REVIEW']);
const NOT_PERFORMED = 'Not performed (module has no such call)';
const ALIASES = { 'ERR-14': ['S08'], 'ERR-27': ['S34'], 'ERR-28': ['S41'] };

function res() {
    return { fails: [], notes: [] };
}

function systemText(s) {
    if (s.system === 'openemr-clerk') {
        return 'OpenEMR module';
    }
    if (s.system === 'openemr-admin') {
        return 'OpenEMR admin';
    }
    return `OmniSyn back-office, Screen ${s.screen}`;
}

/** Map step number -> divergence-table row. */
function divergenceTable() {
    const map = new Map();
    for (const c of tableByHeader(['Step', 'Id', 'Class', 'Expected (walkthrough)', 'Recorded live (2026-12-14)', 'Observed in this capture'])) {
        map.set(c[0], { id: c[1], klass: c[2], expected: c[3], recorded: c[4], observed: c[5].replace(/`/g, '') });
    }
    return map;
}

function evidenceOracle() {
    const ev = json(EVIDENCE);
    const oracle = new Map();
    for (const s of ev.scenarios) {
        oracle.set(s.id, { fixture: s.expected?.s ?? null, fixtureErr: s.expected?.err ?? null, plain: s.claim_status, plainErr: s.err_codes });
    }
    return { oracle, built: new Map(ev.module_built.map((m) => [m.id, m])) };
}

// ---------------------------------------------------------------- criterion 1
export function c1_links() {
    const r = res();
    const src = text(README);
    const re = /(!?)\[[^\]]*\]\(([^)\s]+)\)/g;
    let m;
    let n = 0;
    const imgRefs = [];
    while ((m = re.exec(src))) {
        const target = m[2];
        if (/^(https?:|mailto:|#)/.test(target)) {
            continue;
        }
        n++;
        const path = resolve(dirname(README), decodeURIComponent(target.split('#')[0]));
        if (!existsSync(path)) {
            r.fails.push(`broken link: ${target}`);
        }
        if (m[1] === '!') {
            imgRefs.push(target);
        }
    }
    const seen = new Set();
    for (const t of imgRefs) {
        if (seen.has(t)) {
            r.fails.push(`PNG referenced twice: ${t}`);
        }
        seen.add(t);
    }
    const onDisk = readdirSync(SHOTS).filter((f) => f.endsWith('.png'));
    for (const f of onDisk) {
        if (!seen.has(`screenshots/${f}`)) {
            r.fails.push(`PNG on disk but not referenced by the README: ${f}`);
        }
    }
    // The step screenshots (two per scenarios.json step) stay pinned; the only other images are exactly the files of screenshots-dropdown/.
    const ddFiles = existsSync(DROPDOWN_SHOTS) ? readdirSync(DROPDOWN_SHOTS) : [];
    for (const f of ddFiles) {
        if (!seen.has(`screenshots-dropdown/${f}`)) {
            r.fails.push(`file in screenshots-dropdown/ not referenced by the README: ${f}`);
        }
    }
    const stepRefs = imgRefs.filter((t) => t.startsWith('screenshots/'));
    const ddRefs = imgRefs.filter((t) => t.startsWith('screenshots-dropdown/'));
    const startRefs = imgRefs.filter((t) => t.startsWith('screenshots-start/'));
    const otherRefs = imgRefs.filter((t) => !t.startsWith('screenshots/') && !t.startsWith('screenshots-dropdown/') && !t.startsWith('screenshots-start/'));
    if (otherRefs.length) {
        r.fails.push(`images referenced outside screenshots/, screenshots-dropdown/ and screenshots-start/: ${otherRefs.join(', ')}`);
    }
    // The start-state pictures (group S) are the sole files of screenshots-start/ and each is referenced once (checked above for duplicates).
    const startFiles = existsSync(START_SHOTS) ? readdirSync(START_SHOTS) : [];
    for (const f of startFiles) {
        if (!seen.has(`screenshots-start/${f}`)) {
            r.fails.push(`file in screenshots-start/ not referenced by the README: ${f}`);
        }
    }
    for (const t of startRefs) {
        if (!startFiles.includes(t.slice('screenshots-start/'.length))) {
            r.fails.push(`README references a missing start-state image: ${t}`);
        }
    }
    const wantImages = scenarioSteps().length * 2 + printoutPlan().need.length;
    if (scenarioSteps().length < BASE_STEPS || stepRefs.length < BASE_STEPS * 2) {
        r.fails.push(`${stepRefs.length} step images referenced, ${scenarioSteps().length} steps; at least ${BASE_STEPS} steps = ${BASE_STEPS * 2} images`);
    }
    const ddShots = json(join(CAPTURE, 'observed.json')).dropdownDemo?.shots ?? [];
    const ddCaptured = ddShots.filter((x) => x.captured === true).length;
    if (ddFiles.length !== ddCaptured || ddFiles.length < DROPDOWN_PNG_FLOOR) {
        r.fails.push(`${ddFiles.length} files in screenshots-dropdown/, observed.json records ${ddCaptured} captured dropdown shots, floor ${DROPDOWN_PNG_FLOOR}`);
    }
    if (stepRefs.length !== wantImages) {
        r.fails.push(`${stepRefs.length} step images referenced, scenarios.json has ${scenarioSteps().length} steps plus ${printoutPlan().need.length} printouts = ${wantImages} images`);
    }
    for (const t of ddRefs) {
        if (!ddFiles.includes(t.slice('screenshots-dropdown/'.length))) {
            r.fails.push(`README references a missing dropdown image: ${t}`);
        }
    }
    if (ddRefs.length !== ddFiles.length) {
        r.fails.push(`${ddRefs.length} dropdown images referenced, ${ddFiles.length} files in screenshots-dropdown/`);
    }
    r.notes.push(`${n} relative links/images resolved; ${stepRefs.length} step images and ${ddRefs.length} dropdown images referenced, ${onDisk.length} PNGs on disk, ${ddFiles.length} dropdown files`);
    return r;
}

// ---------------------------------------------------------------- criterion 2
export function c2_steps_and_screenshots() {
    const r = res();
    const readme = text(README);
    const scen = scenarioSteps();
    const st = steps();
    if (scen.length < ORIGINAL_STEPS) {
        r.fails.push(`scenarios.json has ${scen.length} steps, fewer than the original ${ORIGINAL_STEPS}`);
    }
    if (scen.length < BASE_STEPS) {
        r.fails.push(`scenarios.json has ${scen.length} steps, fewer than the ${BASE_STEPS} of the walkthrough before group K`);
    }
    if (kRows(scen).some((x) => x.group !== K_GROUP)) {
        r.fails.push(`rows ${BASE_STEPS + 1} to ${K_END} that are not group K: ${kRows(scen).filter((x) => x.group !== K_GROUP).map((x) => x.id)}`);
    }
    if (lRows(scen).some((x) => x.group !== L_GROUP)) {
        r.fails.push(`rows after step ${K_END} that are not group L: ${lRows(scen).filter((x) => x.group !== L_GROUP).map((x) => x.id)}`);
    }
    if (scen.some((x) => x.group === K_GROUP && !kRows(scen).includes(x))) {
        r.fails.push(`group K rows outside steps ${BASE_STEPS + 1} to ${K_END}: ${scen.filter((x) => x.group === K_GROUP && !kRows(scen).includes(x)).map((x) => x.id)}`);
    }
    ORIGINAL_SLUGS.forEach((want, i) => {
        const got = scen[i] ? `${scen[i].id}:${scen[i].slug}` : 'missing';
        if (got !== want) {
            r.fails.push(`step ${String(i + 1).padStart(2, '0')} is ${got}, the original is ${want}`);
        }
    });
    if (st.length !== scen.length) {
        r.fails.push(`README has ${st.length} "### Step NN" headings, scenarios.json has ${scen.length} steps`);
    }
    // README order is the pair order of plan section 3 (each fee step directly followed by its claim view; the clusters, the K trail and the closing steps as listed in pair-model.mjs).
    const readmeOrder = pairOrder().map((n) => ({ n: String(n).padStart(2, '0') }));
    st.forEach((s, i) => {
        if (s.n !== readmeOrder[i]?.n) {
            r.fails.push(`README step order: position ${i + 1} is step ${s.n}, expected step ${readmeOrder[i]?.n}`);
        }
    });
    // group headings in order, F last
    const headings = [...readme.matchAll(/^## ([A-Z])\. /gm)].map((x) => x[1]);
    // The original headings keep their order; new-group headings (I, J) are allowed anywhere, nothing else is.
    if (headings.filter((h) => !NEW_GROUPS.includes(h)).join('') !== GROUP_ORDER.join('')) {
        r.fails.push(`group headings are [${headings}], expected ${GROUP_ORDER.join(',')} (plus optional ${NEW_GROUPS.join(',')})`);
    }
    const hasL = lRows(scen).length > 0 || headings.includes(L_GROUP);
    if (hasL) {
        // the L overview comes first: exactly one L directly before A; exactly one K, directly before F (plan section 2, section layout)
        if (headings.filter((h) => h === 'L').length !== 1 || headings.indexOf('L') !== headings.indexOf('A') - 1
            || headings.filter((h) => h === 'K').length !== 1 || headings.indexOf('K') !== headings.indexOf('F') - 1) {
            r.fails.push(`group headings are [${headings}]: exactly one L directly before A, and exactly one K directly before F, is expected`);
        }
    } else if (headings.filter((h) => h === 'K').length !== 1 || headings.indexOf('K') !== headings.indexOf('F') - 1) {
        r.fails.push(`group headings are [${headings}]: exactly one K, directly before F, is expected`);
    }
    // each step sits under the heading of its scenarios.json group
    let group = null;
    const groupOfStep = new Map();
    for (const line of readme.split('\n')) {
        const g = /^## ([A-Z])\. /.exec(line);
        if (g) {
            group = g[1];
        } else if (/^## I and J\. /.test(line)) {
            // the one section of the new steps; their group comes from scenarios.json (I or J)
            group = 'I and J';
        } else if (/^## /.test(line)) {
            group = null;
        }
        const h = /^### Step (\d{2,3}): /.exec(line);
        if (h) {
            groupOfStep.set(h[1], group);
        }
    }
    const files = readdirSync(SHOTS);
    const pngs = files.filter((f) => f.endsWith('.png'));
    if (files.length !== pngs.length) {
        r.fails.push(`non-PNG files in screenshots/: ${files.filter((f) => !f.endsWith('.png')).join(', ')}`);
    }
    const printouts = printoutPlan().need;
    if (pngs.length !== scen.length * 2 + printouts.length) {
        r.fails.push(`${pngs.length} PNGs, scenarios.json has ${scen.length} steps = ${scen.length * 2} PNGs plus ${printouts.length} printouts`);
    }
    for (const s of scen) {
        // Group H (S44, S36) is captured first but stays under its narrative section C or G, so step numbers do not move.
        // Claim views stand under the heading of their OpenEMR partner step; steps 130 and 131 under the closing section (no group letter).
        const partnerStep = pairBlocks().find((b) => b.s.includes(Number(s.n)) && b.kind !== 'whole')?.o[0];
        const wholeRun = pairBlocks().some((b) => b.kind === 'whole' && b.s.includes(Number(s.n)));
        const placed = groupOfStep.get(s.n);
        const partnerPlace = partnerStep === undefined ? undefined : groupOfStep.get(String(partnerStep).padStart(2, '0'));
        const wholeOk = wholeRun && placed === null;
        const claimOk = s.group === L_GROUP && !wholeRun && partnerPlace !== undefined && placed === partnerPlace && placed !== L_GROUP && placed !== null;
        if (wholeRun && !wholeOk) {
            r.fails.push(`step ${s.n}: README under group ${placed}, expected the closing section without a group letter`);
        }
        if (s.group === L_GROUP && !wholeRun && !claimOk) {
            r.fails.push(`step ${s.n}: README under group ${placed}, its OpenEMR partner step ${String(partnerStep).padStart(2, '0')} is under ${partnerPlace}`);
        }
        const hOk = s.group === 'H' && ['S44', 'S36'].includes(s.id) && (placed === 'C' || placed === 'G');
        // New steps (group I or J, after step 40) sit under the README heading the generator gives them, but under some group.
        const newOk = ['I', 'J'].includes(s.group) && Number(s.n) > ORIGINAL_STEPS && placed === 'I and J';
        if (placed !== s.group && !hOk && !newOk && !wholeOk && !claimOk && s.group !== L_GROUP) {
            r.fails.push(`step ${s.n}: README under group ${groupOfStep.get(s.n)}, scenarios.json says ${s.group}`);
        }
        if (s.group === 'H' && !/Group H \(S44, S36\)[\s\S]*must be captured first/.test(text(README))) {
            r.fails.push(`step ${s.n}: README prose does not say group H is captured first`);
        }
        const rs = st.find((x) => x.n === s.n);
        if (!rs) {
            continue;
        }
        for (const kind of ['input', 'output']) {
            const f = `${s.n}-${s.slug}-${kind}.png`;
            if (!pngs.includes(f)) {
                r.fails.push(`step ${s.n}: ${f} missing from screenshots/`);
                continue;
            }
            const refs = [...rs.body.matchAll(/!\[[^\]]*\]\(screenshots\/([^)]+)\)/g)].map((x) => x[1]);
            if (refs.filter((x) => x === f).length !== 1) {
                r.fails.push(`step ${s.n}: ${f} not referenced exactly once in its own section`);
            }
            const info = pngInfo(join(SHOTS, f));
            if (!info.ok) {
                r.fails.push(`${f}: invalid PNG (${info.why})`);
            } else if (info.size > 400 * 1024) {
                r.fails.push(`${f}: ${info.size} bytes, over 400 KB`);
            }
        }
        const h = (f) => createHash('sha256').update(readFileSync(join(SHOTS, f))).digest('hex');
        const fi = `${s.n}-${s.slug}-input.png`;
        const fo = `${s.n}-${s.slug}-output.png`;
        if (pngs.includes(fi) && pngs.includes(fo) && h(fi) === h(fo)) {
            r.fails.push(`step ${s.n}: input and output PNG are byte-identical`);
        }
    }
    // PNGs not belonging to a scenarios.json step
    const wanted = new Set([...scen.flatMap((s) => [`${s.n}-${s.slug}-input.png`, `${s.n}-${s.slug}-output.png`]), ...printouts.map((x) => x.file)]);
    for (const f of pngs) {
        if (!wanted.has(f)) {
            r.fails.push(`PNG not tied to a scenarios.json step: ${f}`);
        }
    }
    // distinct duplicate content across steps (same bytes used for two different shots)
    const byHash = new Map();
    for (const f of pngs) {
        const hh = createHash('sha256').update(readFileSync(join(SHOTS, f))).digest('hex');
        byHash.set(hh, [...(byHash.get(hh) ?? []), f]);
    }
    for (const fs of byHash.values()) {
        if (fs.length > 1) {
            r.notes.push(`identical bytes: ${fs.join(' = ')}`);
        }
    }
    // size statement
    const sizes = pngs.map((f) => statSync(join(SHOTS, f)).size);
    const max = Math.max(...sizes);
    const total = sizes.reduce((a, b) => a + b, 0);
    const claim = /There are (\d+) PNG files \((\d+) steps, [^)]*\); the largest is (\d+) KiB and together they are (\d+) KiB \(1 KiB = 1024 bytes\)/.exec(readme);
    if (!claim) {
        r.fails.push('README does not state "There are N PNG files (M steps, an input and an output each); the largest is X KiB and together they are Y KiB (1 KiB = 1024 bytes)"');
    } else {
        const kib = (bytes) => Math.round(bytes / 1024);
        if (Number(claim[1]) !== pngs.length) {
            r.fails.push(`README says ${claim[1]} PNGs, found ${pngs.length}`);
        }
        if (Number(claim[2]) !== st.length) {
            r.fails.push(`README says ${claim[2]} steps, found ${st.length}`);
        }
        if (Number(claim[3]) !== kib(max)) {
            r.fails.push(`README max ${claim[3]} KiB, computed ${kib(max)} KiB (${max} bytes)`);
        }
        if (Number(claim[4]) !== kib(total)) {
            r.fails.push(`README total ${claim[4]} KiB, computed ${kib(total)} KiB (${total} bytes)`);
        }
    }
    r.notes.push(`${st.length} README steps, ${scen.length} scenarios.json steps, ${pngs.length} PNGs, max ${max} bytes, total ${total} bytes`);
    return r;
}

// ---------------------------------------------------------------- criterion 3
export function c3_systems_no_screen_1_or_8() {
    const r = res();
    const scen = scenarioSteps();
    const st = steps();
    for (const s of scen) {
        const rs = st.find((x) => x.n === s.n);
        if (!['openemr-clerk', 'openemr-admin', 'omnisyn-backoffice'].includes(s.system)) {
            r.fails.push(`step ${s.n}: scenarios.json system "${s.system}" is not allowed`);
        }
        if (s.system === 'omnisyn-backoffice' && ![2, 3, 4, 6, 7].includes(s.screen)) {
            r.fails.push(`step ${s.n}: back-office screen ${s.screen} is not one of 2, 3, 4, 6, 7`);
        }
        if (s.system !== 'omnisyn-backoffice' && s.screen !== undefined) {
            r.fails.push(`step ${s.n}: non-back-office step carries a screen`);
        }
        if (/screen[-_ ]?[18]\b|provider|simulator|\/sim\b|clerk-screen/i.test(`${s.slug} ${s.id} ${JSON.stringify(s.screen ?? '')}`)) {
            r.fails.push(`step ${s.n}: slug/id looks like Screen 1 or 8: ${s.slug}`);
        }
        if (!rs) {
            continue;
        }
        const line = /^\*\*System:\*\* (.*)$/m.exec(rs.body);
        const want = systemText(s);
        if (!line || !line[1].startsWith(want)) {
            r.fails.push(`step ${s.n}: README System line "${line?.[1]?.slice(0, 60)}" does not start with "${want}"`);
        }
        if (/Screen\s*[18]\b|plugin simulator|clerk screen|\/provider|\/sim\b|\/integrations/i.test(rs.body)) {
            r.fails.push(`step ${s.n}: README text mentions Screen 1/8, the plugin simulator or the integrations page`);
        }
    }
    // README: every mention of Screen 1 / Screen 8 must be a "never used" statement
    for (const [i, line] of text(README).split('\n').entries()) {
        if (/Screen\s*[18]\b|plugin simulator/i.test(line)) {
            if (!/never|not used|debug|not performed|is a gap|Other Screen 8 features/i.test(line)) {
                r.fails.push(`README.md:${i + 1}: mentions Screen 1/8 without saying it is not used: ${line.slice(0, 80)}`);
            } else {
                r.notes.push(`README.md:${i + 1}: Screen 1/8 mentioned as excluded`);
            }
        }
    }
    // PNG names
    for (const f of readdirSync(SHOTS)) {
        if (/screen-?[18]\b|provider|simulator|sim-plugin|integrations/i.test(f)) {
            r.fails.push(`screenshot name suggests Screen 1/8 or integrations: ${f}`);
        }
    }
    // observed.json back-office screens
    for (const o of observedRecords().observed) {
        if (o.system === 'omnisyn-backoffice' && ![2, 3, 4, 6, 7].includes(o.screen)) {
            r.fails.push(`observed.json ${o.id}: screen ${o.screen}`);
        }
    }
    // capture scripts: no navigation to /provider, /sim, /integrations
    for (const f of walk(CAPTURE).filter((p) => p.endsWith('.mjs'))) {
        const src = text(f);
        for (const [i, line] of src.split('\n').entries()) {
            const nav = /(goto|navigate|waitForURL|href\s*=|open)\s*\(/.test(line);
            if (/['"`]\/(provider|sim|integrations)\b/.test(line) && (nav || !/\/\/|^\s*\*|^\s*\/\*/.test(line))) {
                r.fails.push(`${relative(REPO, f)}:${i + 1}: refers to a forbidden OmniSyn path: ${line.trim().slice(0, 90)}`);
            }
        }
        if (/\/provider\b|\/sim\/|\/sim\b|\/integrations/.test(src.replace(/^\s*(\*|\/\/).*$/gm, ''))) {
            r.fails.push(`${relative(REPO, f)}: string /provider, /sim or /integrations present in code`);
        }
    }
    const web = text(join(CAPTURE, 'omnisyn-web.mjs'));
    const allow = /ALLOWED_PATHS\s*=\s*\[([^\]]*)\]/.exec(web)?.[1].match(/'[^']+'/g)?.map((x) => x.slice(1, -1)) ?? [];
    if (allow.join(',') !== '/login,/registries,/audit,/queue,/elog,/claims') {
        r.fails.push(`omnisyn-web.mjs allow-list is [${allow}], expected /login,/registries,/audit,/queue,/elog,/claims`);
    }
    // every goto in omnisyn-web.mjs goes through the checked goto helper with an allow-listed literal path
    for (const [i, line] of web.split('\n').entries()) {
        const m = /this\.goto\('([^']+)'\)/.exec(line);
        if (m && !allow.includes(m[1])) {
            r.fails.push(`omnisyn-web.mjs:${i + 1}: goto ${m[1]} not in allow-list`);
        }
    }
    r.notes.push(`${scen.length} steps checked for system/screen`);
    return r;
}

// ---------------------------------------------------------------- criterion 4
function x_startsWith(v, prefix) {
    return typeof v === 'string' && v.startsWith(prefix);
}

export function c4_coverage() {
    const r = res();
    const parity = parityRows();
    const rows = tableByHeader(['Id', 'Patient', 'Class', 'Coverage']).map((x) => ({ id: x[0], patient: x[1], klass: x[2], cov: x[3] }));
    if (parity.length !== 57) {
        r.fails.push(`CLERK_PARITY.md has ${parity.length} rows, plan says 57`);
    }
    if (rows.length !== 57) {
        r.fails.push(`coverage table has ${rows.length} rows, plan says 57`);
    }
    const scen = scenarioSteps();
    const st = steps();
    const titleOf = new Map(st.map((s) => [s.n, s.title]));
    const belongs = (id, n) => {
        const step = scen[Number(n) - 1];
        if (!step) {
            return false;
        }
        const ids = new Set([id, ...(ALIASES[id] ?? [])]);
        if (ids.has(step.id) || ids.has(step.scenario)) {
            return true;
        }
        const title = titleOf.get(n) ?? '';
        return [...ids].some((i) => new RegExp(`(^|[^A-Z0-9-])${i}([^A-Z0-9-]|$)`).test(title));
    };
    // The "checked live, not screenshotted" phrase is allowed only while a coverage.json entry still uses it.
    const phraseInUse = Object.values(json(join(CAPTURE, 'coverage.json')).coverage ?? {}).some((v) => String(v).startsWith(DROPDOWN_PHRASE));
    const phrase = /^(Captured, step \d\d|Same mechanism as [A-Z0-9-]+ \(step \d\d\), not captured|Performed with the OmniSyn back-office, steps \d\d(?:-\d\d| and \d\d)|Partly performed, steps \d\d(?:-\d\d| and \d\d)|Not performed \(module has no such call\)|Gap by design, step 20)/;
    const seen = new Map();
    rows.forEach((x) => seen.set(x.id, (seen.get(x.id) ?? 0) + 1));
    const captured = new Map();
    for (const x of rows) {
        const m = /^Captured, step (\d\d)/.exec(x.cov);
        if (m) {
            captured.set(x.id, m[1]);
        }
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
        if (!phrase.test(x.cov) && !(phraseInUse && x_startsWith(x.cov, DROPDOWN_PHRASE))) {
            r.fails.push(`${p.id}: coverage text uses none of the allowed phrases: ${x.cov.slice(0, 60)}`);
        }
        if (/Outside OpenEMR/i.test(x.cov)) {
            r.fails.push(`${p.id}: says "Outside OpenEMR"`);
        }
        if (p.klass === 'G' && !/^Gap by design, step 20/.test(x.cov)) {
            r.fails.push(`${p.id}: G row is not "Gap by design, step 20"`);
        }
        if (p.klass === 'P' && /^Same mechanism/.test(x.cov)) {
            r.fails.push(`${p.id}: P row described as same mechanism`);
        }
        if (p.klass === 'P' && !/\bsteps? \d\d/.test(x.cov) && !x.cov.startsWith(NOT_PERFORMED)) {
            r.fails.push(`${p.id}: P row cites no step number and is not "${NOT_PERFORMED}"`);
        }
        // every cited step exists and belongs to this scenario
        const body = x.cov.replace(/\(step \d\d\)/g, (t) => t).split(':')[0];
        const cited = [];
        const rng = /steps? (\d\d)(?:-(\d\d)| and (\d\d))?/.exec(body);
        if (rng && !/^Same mechanism/.test(x.cov)) {
            cited.push(rng[1]);
            if (rng[2]) {
                for (let k = Number(rng[1]) + 1; k <= Number(rng[2]); k++) {
                    cited.push(String(k).padStart(2, '0'));
                }
            }
            if (rng[3]) {
                cited.push(rng[3]);
            }
        }
        for (const n of cited) {
            if (!belongs(p.id, n)) {
                r.fails.push(`${p.id}: cites step ${n} ("${titleOf.get(n) ?? 'no such step'}"), which is not a step of this scenario`);
            }
        }
        // "step NN" mentions in the rest of the text
        for (const mm of x.cov.matchAll(/\bsteps? (\d\d)\b/g)) {
            if (!scen[Number(mm[1]) - 1]) {
                r.fails.push(`${p.id}: cites step ${mm[1]}, which does not exist`);
            }
        }
    }
    for (const x of rows) {
        if (!parity.some((p) => p.id === x.id)) {
            r.fails.push(`${x.id}: in README table but not in CLERK_PARITY.md`);
        }
        const m = /^Same mechanism as ([A-Z0-9-]+) \(step (\d\d)\)/.exec(x.cov);
        if (m && captured.get(m[1]) !== m[2]) {
            r.fails.push(`${x.id}: refers to ${m[1]} at step ${m[2]}, but ${m[1]} is captured at ${captured.get(m[1])}`);
        }
        const c = /^Captured, step (\d\d)/.exec(x.cov);
        if (c && !belongs(x.id, c[1])) {
            r.fails.push(`${x.id}: says captured at step ${c[1]}, which is "${titleOf.get(c[1])}"`);
        }
        // a captured/same-mechanism row must point at a fee-sheet step
        const n2 = c?.[1] ?? m?.[2];
        if (n2 && scen[Number(n2) - 1] && !['fee', 'gap'].includes(scen[Number(n2) - 1].kind)) {
            r.fails.push(`${x.id}: step ${n2} is not a fee-sheet step`);
        }
    }
    // The 27 formerly uncaptured scenarios read "Captured, step NN", and NN is a step whose slug starts with the id.
    for (const id of NOW_CAPTURED) {
        const x = rows.find((y) => y.id === id);
        const c = /^Captured, step (\d\d)/.exec(x?.cov ?? '');
        if (!c) {
            r.fails.push(`${id}: coverage is "${(x?.cov ?? 'missing').slice(0, 60)}", expected "Captured, step NN"`);
            continue;
        }
        const step = scen[Number(c[1]) - 1];
        if (!step || !step.slug.toLowerCase().startsWith(id.toLowerCase())) {
            r.fails.push(`${id}: says captured at step ${c[1]}, whose slug is "${step?.slug}", not starting with ${id.toLowerCase()}`);
        }
    }
    // The 14 class P rows
    const pRows = parity.filter((p) => p.klass === 'P').map((p) => p.id).sort();
    if (pRows.join() !== [...CLASS_P].sort().join()) {
        r.fails.push(`CLERK_PARITY class P rows [${pRows}] differ from the plan's 14 [${[...CLASS_P].sort()}]`);
    }
    for (const id of ['S22', 'S26', 'REPLAY']) {
        const x = rows.find((y) => y.id === id);
        if (x && !x.cov.includes(NOT_PERFORMED)) {
            r.fails.push(`${id}: coverage text lacks "${NOT_PERFORMED}"`);
        }
    }
    // class counts claim
    const cnt = { R: 0, P: 0, G: 0 };
    parity.forEach((p) => cnt[p.klass]++);
    const claim = /has 57 scenario rows \((\d+) R reproducible, (\d+) P partial, (\d+) G gap\)/.exec(text(README));
    if (!claim || Number(claim[1]) !== cnt.R || Number(claim[2]) !== cnt.P || Number(claim[3]) !== cnt.G) {
        r.fails.push(`README class counts ${claim?.slice(1)} != computed ${JSON.stringify(cnt)}`);
    }
    // "Not performed (module has no such call)" exactly where planned: S22/S26 e-LOG, step 34, REPLAY / step 38
    const body = (n) => st.find((s) => s.n === n)?.body ?? '';
    if (!body('34').includes(NOT_PERFORMED)) {
        r.fails.push(`step 34 lacks "${NOT_PERFORMED}"`);
    }
    if (!body('38').includes(NOT_PERFORMED)) {
        r.fails.push(`step 38 lacks "${NOT_PERFORMED}" (same-key replay)`);
    }
    if (!/Partly performed, steps 37-39/.test(rows.find((y) => y.id === 'REPLAY')?.cov ?? '')) {
        r.fails.push('REPLAY coverage is not "Partly performed, steps 37-39, ..."');
    }
    if (/Outside OpenEMR/i.test(text(README))) {
        r.fails.push('README still contains the retired phrase "Outside OpenEMR"');
    }
    const np = [...text(README).matchAll(/Not performed \(module has no such call\)/g)].length;
    r.notes.push(`${rows.length} README rows vs ${parity.length} CLERK_PARITY rows; ${JSON.stringify(cnt)}; "${NOT_PERFORMED}" appears ${np} times in the README`);
    return r;
}

// ---------------------------------------------------------------- criterion 5
/** Message texts the panel prints for answers whose error codes it does not show. */
const PANEL_TEXT = {
    'ERR-25': ['Another payer has already settled this bill in full'],
    UNPRICED: ['no published TOSP cap', 'SITE-LOCAL-1'],
};

export function c5_observed_vs_readme() {
    const r = res();
    const obs = observedRecords();
    const scen = scenarioSteps();
    const st = steps();
    const div = divergenceTable();
    const { built, oracle } = evidenceOracle();
    const notes = section(/^## Divergence notes/);
    if (obs.version !== VERSION) {
        r.fails.push(`observed.json version "${obs.version}", expected ${VERSION}`);
    }
    if (json(join(CAPTURE, 'scenarios.json')).version !== VERSION) {
        r.fails.push(`scenarios.json version is not ${VERSION}`);
    }
    if (obs.observed.length !== scen.length) {
        r.fails.push(`observed.json has ${obs.observed.length} records, scenarios.json has ${scen.length} steps`);
    }
    const ids = new Map();
    obs.observed.forEach((o) => ids.set(o.id, (ids.get(o.id) ?? 0) + 1));
    for (const s of scen) {
        const n = ids.get(s.id) ?? 0;
        if (n !== 1) {
            r.fails.push(`step ${s.n} (${s.id}): ${n} records in observed.json (need exactly 1)`);
            continue;
        }
        const o = obs.observed.find((x) => x.id === s.id);
        if (o.step !== s.n || o.slug !== s.slug || o.system !== s.system || o.group !== s.group) {
            r.fails.push(`step ${s.n} (${s.id}): observed.json step/slug/system/group (${o.step}/${o.slug}/${o.system}/${o.group}) != scenarios.json (${s.n}/${s.slug}/${s.system}/${s.group})`);
        }
        if (o.version !== VERSION) {
            r.fails.push(`step ${s.n} (${s.id}): record version ${o.version}`);
        }
        if (s.expected) {
            // expected values equal scenarios.json and the recorded evidence (module_built holds the fixture expectation)
            if (JSON.stringify(o.expected?.status) !== JSON.stringify(s.expected.status)) {
                r.fails.push(`${s.id}: observed.json expected ${o.expected?.status} != scenarios.json ${s.expected.status}`);
            }
            // ERR-25 (evidence fixture says BLOCKED, the walkthrough expects REFERRED by design) and UNPRICED (evidence is for
            // code 7C) are deliberately not compared with the 2026-12-14 evidence.
            const b = s.klass && !['ERR-25', 'UNPRICED'].includes(s.id) ? built.get(s.id) : undefined;
            if (b?.expected?.s) {
                if (s.expected.status !== b.expected.s) {
                    r.fails.push(`${s.id}: scenarios.json expected ${s.expected.status}, evidence fixture ${b.expected.s}`);
                }
                const live = b.err_codes ?? [];
                const fx = b.expected.err;
                const mine = [...s.expected.errors].sort().join();
                if (fx ? mine !== [...fx].sort().join() : s.expected.errors.some((c) => !live.includes(c))) {
                    r.fails.push(`${s.id}: scenarios.json error codes [${s.expected.errors}] vs evidence fixture [${fx ?? 'none'}] / live [${live}]`);
                }
                for (const [k, ek] of [['corporate', 'corp'], ['cash', 'cash']]) {
                    if (s.expected.amounts?.[k] !== undefined && b.expected[ek] !== undefined && s.expected.amounts[k] !== b.expected[ek]) {
                        r.fails.push(`${s.id}: scenarios.json expected ${k} ${s.expected.amounts[k]} != evidence ${b.expected[ek]}`);
                    }
                }
            } else if (s.klass) {
                r.notes.push(`${s.id}: no fixture expectation in the evidence JSON (module_built), expected values not cross-checked`);
            }
        }
        // recordedLive: only on new steps, only when it equals the evidence's live answer and the evidence fixture equals expected
        if (s.recordedLive !== undefined) {
            const ev = oracle.get(s.id);
            if (Number(s.n) <= ORIGINAL_STEPS) {
                r.fails.push(`${s.id} (step ${s.n}): one of the original ${ORIGINAL_STEPS} steps must not carry recordedLive`);
            } else if (!ev) {
                r.fails.push(`${s.id}: recordedLive but the evidence file has no entry`);
            } else {
                if (s.recordedLive.status !== ev.plain) {
                    r.fails.push(`${s.id}: recordedLive status ${s.recordedLive.status} != evidence claim_status ${ev.plain}`);
                }
                if ([...(s.recordedLive.errors ?? [])].sort().join() !== [...(ev.plainErr ?? [])].sort().join()) {
                    r.fails.push(`${s.id}: recordedLive codes [${s.recordedLive.errors}] != evidence err_codes [${ev.plainErr}]`);
                }
                if (ev.fixture !== s.expected?.status) {
                    r.fails.push(`${s.id}: evidence fixture ${ev.fixture} != expected ${s.expected?.status}, so this is not a recorded-live-versus-fixture divergence`);
                }
                if (s.recordedLiveSource !== EVIDENCE_SOURCE) {
                    r.fails.push(`${s.id}: recordedLiveSource is ${JSON.stringify(s.recordedLiveSource)}, expected ${EVIDENCE_SOURCE}`);
                }
            }
        }
        // README observed text equals observed.json
        const rs = st.find((x) => x.n === s.n);
        if (s.kind === 'fee' || s.id === 'replay-late-1') {
            const m = /^Observed in the capture of [\d-]+: `([A-Za-z_]+)`/m.exec(rs?.body ?? '');
            if (!m || m[1] !== o.observedStatus) {
                r.fails.push(`step ${s.n} (${s.id}): README observed "${m?.[1]}" != observed.json observedStatus "${o.observedStatus}"`);
            }
            const d = div.get(s.n);
            if (s.kind === 'fee' && (!d || d.id !== s.id || !d.observed.startsWith(o.observedStatus))) {
                r.fails.push(`step ${s.n} (${s.id}): Divergence table row "${d?.id} ${d?.observed}" does not show observed ${o.observedStatus}`);
            }
            if (s.divergent) {
                r.fails.push(`${s.id} (step ${s.n}): scenarios.json carries divergent`);
            }
            if (s.expected && s.id !== 'replay-late-1') {
                if (o.matchesExpectation !== true) {
                    r.fails.push(`${s.id} (step ${s.n}): non-divergent step with matchesExpectation=${o.matchesExpectation}; expected ${JSON.stringify(s.expected)}, observed ${o.observedStatus} ${JSON.stringify(o.observedErrors)} ${JSON.stringify(o.observedAmounts)}`);
                }
                if (o.observedStatus !== s.expected.status) {
                    r.fails.push(`${s.id} (step ${s.n}): observed status ${o.observedStatus} != expected ${s.expected.status}; no step may diverge`);
                }
                // The panel prints error codes only for BLOCKED answers (and S36/S44); for ADVISORY/REFERRED/UNPRICED it prints the
                // engine's message text, so those steps are checked by status (above) plus a distinctive message text.
                if (['S36', 'S44'].includes(s.id) && [...s.expected.errors].sort().join() !== [...(o.observedErrors ?? [])].sort().join()) {
                    r.fails.push(`${s.id} (step ${s.n}): observed error codes [${o.observedErrors}] != expected [${s.expected.errors}]`);
                }
                if (o.observedStatus === 'BLOCKED' && [...s.expected.errors].sort().join() !== [...(o.observedErrors ?? [])].sort().join()) {
                    r.fails.push(`${s.id} (step ${s.n}): BLOCKED answer, observed error codes [${o.observedErrors}] != expected [${s.expected.errors}]`);
                }
                for (const t of PANEL_TEXT[s.id] ?? []) {
                    if (!String(o.observedText ?? '').includes(t)) {
                        r.fails.push(`${s.id} (step ${s.n}): observedText lacks the distinctive message text "${t}"`);
                    }
                }
                for (const k of Object.keys(s.expected.amounts ?? {})) {
                    if (o.observedAmounts?.[k] !== s.expected.amounts[k]) {
                        r.fails.push(`${s.id} (step ${s.n}): observed ${k} ${o.observedAmounts?.[k]} != expected ${s.expected.amounts[k]}`);
                    }
                }
                // README divergence table: fixture column, and "same as expected" in the recorded column
                if (s.kind === 'fee' && d) {
                    if (!d.expected.startsWith(s.expected.status)) {
                        r.fails.push(`${s.id}: table expected "${d.expected}" does not start with ${s.expected.status}`);
                    }
                    const ev = oracle.get(s.id);
                    let want;
                    if (Number(s.n) <= ORIGINAL_STEPS) {
                        want = 'same as expected';
                    } else if (s.recordedLive) {
                        const codes = (s.recordedLive.errors ?? []).length ? ` (${s.recordedLive.errors.join(', ')})` : '';
                        want = `${s.recordedLive.status}${codes} (fixture ${s.expected.status})`;
                    } else if (!ev) {
                        want = 'not recorded';
                    } else if (ev.plain === ev.fixture) {
                        want = 'same as expected';
                    } else {
                        r.fails.push(`${s.id}: evidence live ${ev.plain} differs from fixture ${ev.fixture} but scenarios.json has no recordedLive`);
                    }
                    if (want !== undefined && d.recorded !== want) {
                        r.fails.push(`${s.id}: table recorded "${d.recorded}", expected "${want}"`);
                    }
                }
            }
        }
    }
    // documented divergences: fixture, recorded and observed value in the README table and notes
    for (const id of DIVERGENT) {
        const s = scen.find((x) => x.id === id);
        const o = obs.observed.find((x) => x.id === id);
        const d = [...div.values()].find((x) => x.id === id);
        if (!s || !o || !d) {
            r.fails.push(`${id}: missing from scenarios.json, observed.json or the divergence table`);
            continue;
        }
        const fixture = s.expected.status;
        const b = built.get(id);
        const recorded = s.recordedLive?.status ?? b?.claim_status ?? fixture;
        if (d.expected !== fixture) {
            r.fails.push(`${id}: table expected ${d.expected} != ${fixture}`);
        }
        if (!(d.recorded.startsWith(recorded) || (recorded === fixture && d.recorded === 'same as expected'))) {
            r.fails.push(`${id}: table recorded "${d.recorded}" does not start with ${recorded}`);
        }
        if (!d.observed.startsWith(o.observedStatus)) {
            r.fails.push(`${id}: table observed "${d.observed}" != observed.json ${o.observedStatus}`);
        }
        const bullet = notes.split('\n').find((l) => l.startsWith(`- **${id}**`));
        if (!bullet) {
            r.fails.push(`${id}: no bullet in Divergence notes`);
        } else {
            if (!bullet.includes(`\`${fixture}\``) || !bullet.includes(`\`${o.observedStatus}\``) || !bullet.includes(recorded)) {
                r.fails.push(`${id}: bullet does not list fixture ${fixture}, recorded ${recorded} and observed ${o.observedStatus}`);
            }
        }
    }
    // any other observed/expected mismatch must be disclosed, with values
    for (const o of obs.observed) {
        if (o.matchesExpectation === false) {
            r.fails.push(`${o.id}: observed.json matchesExpectation=false; no divergence is allowed (observed ${o.observedStatus}, fixture ${o.expected?.status})`);
        }
    }
    r.notes.push(`${obs.observed.length} observed records vs ${scen.length} steps`);
    return r;
}

// ---------------------------------------------------------------- criteria 6 and 7
export function c6_c7_code_descriptions_and_payload() {
    const r = res();
    const cat = catalogue();
    const scen = scenarioSteps();
    const obs = new Map(observedRecords().observed.map((o) => [o.id, o]));
    const st = steps();
    const bands = new Set(cat.manifest.bands);
    const site = json(join(CAPTURE, 'scenarios.json')).siteLocalCode;
    let lineCount = 0;
    let ownFeeLines = 0;
    let noFeeSource = 0;
    const demo = new Map(json(join(MODULE, 'data', 'demo_scenarios.json')).scenarios.map((d) => [d.id, d]));
    const demoScenarioFee = (id, line) => {
        const c = (demo.get(id)?.codes ?? []).find((x) => x.type === line.type && x.code === line.code);
        return c && c.fee !== undefined && c.fee !== null && c.fee !== '' ? Number(c.fee) : null;
    };
    for (const s of scen) {
        if (!s.codes) {
            continue;
        }
        const types = s.codes.map((c) => c.type);
        const hasBand = s.codes.some((c) => c.band);
        const onlySiteLocal = s.codes.every((c) => c.siteLocal === true);
        const entryOf = (c) => (c.type === 'CPT4' ? cat.tosp.get(c.code) : c.type === 'HCPCS' ? cat.services.get(c.code) : c.type === 'ICD10' ? cat.icd.get(c.code) : null);
        // criterion 7: payload classes
        if (s.payload === 'bands') {
            if (!hasBand && !onlySiteLocal) {
                r.fails.push(`${s.id}: payload bands but no CPT4 line with a band`);
            }
        } else if (s.payload === 'services') {
            if (hasBand) {
                r.fails.push(`${s.id}: payload services but a band line is present`);
            }
            const os = s.codes.filter((c) => c.type === 'HCPCS' && /^OS-/.test(c.code));
            if (os.length === 0) {
                r.fails.push(`${s.id}: step without tosp_codes has no OS-* HCPCS line`);
            }
            for (const c of os) {
                const e = cat.services.get(c.code);
                if (!e || !e.text.trim()) {
                    r.fails.push(`${s.id}: ${c.code} is not in services.json or its text is empty`);
                }
            }
        } else if (s.id !== 'replay-late-1') {
            r.fails.push(`${s.id}: payload "${s.payload}" is not bands or services`);
        }
        for (const c of s.codes) {
            if (c.siteLocal === true) {
                if (c.type !== 'CPT4' || c.band || cat.tosp.has(c.code) || cat.services.has(c.code)) {
                    r.fails.push(`${s.id}: site-local ${c.type} ${c.code} must be CPT4, carry no band and be absent from tosp.json and services.json`);
                }
                continue;
            }
            const e = entryOf(c);
            if (!e) {
                r.fails.push(`${s.id}: ${c.type} ${c.code} is not in the catalogue`);
                continue;
            }
            if (c.type === 'CPT4') {
                if (!c.band) {
                    r.fails.push(`${s.id}: CPT4 ${c.code} has no band`);
                    continue;
                }
                if (/^\d[A-C]$|^MSP$/.test(c.code)) {
                    r.fails.push(`${s.id}: band-only code ${c.code}`);
                }
                if (e.short !== `TOSP ${c.band}`) {
                    r.fails.push(`${s.id}: ${c.code} short "${e.short}" != "TOSP ${c.band}"`);
                }
                if (!bands.has(c.band)) {
                    r.fails.push(`${s.id}: band ${c.band} not in manifest.json bands`);
                }
                if (s.payload !== 'bands' && s.id !== 'replay-late-1') {
                    r.fails.push(`${s.id}: CPT4 line in a step whose payload is ${s.payload}`);
                }
            }
        }
        if (s.id === 'S33') {
            const dx = s.codes.find((c) => c.type === 'ICD10');
            if (dx?.code !== 'K80.20') {
                r.fails.push(`S33: ICD10 is ${dx?.code}, plan says K80.20`);
            }
            if (!s.codes.some((c) => c.code === 'OS-POSTOP')) {
                r.fails.push('S33: no OS-POSTOP line');
            }
        }
        if (s.id === 'S35' && types.includes('ICD10')) {
            r.fails.push('S35: has an ICD10 line, plan says none');
        }
        // observed lines
        const o = obs.get(s.id);
        if (!o) {
            continue;
        }
        const lines = o.lines ?? [];
        const got = lines.map((l) => `${l.type}:${l.code}`).sort().join();
        const want = s.codes.map((c) => `${c.type}:${c.code}`).sort().join();
        if (got !== want) {
            r.fails.push(`${s.id}: observed lines [${got}] != scenarios.json codes [${want}]`);
        }
        if ((o.codesNotFound ?? []).length) {
            r.fails.push(`${s.id}: codesNotFound ${o.codesNotFound}`);
        }
        for (const l of lines) {
            lineCount++;
            const where = `${s.id} ${l.code}`;
            if (!l.description || !String(l.description).trim()) {
                // Core's code-adding path does not look diagnosis descriptions up: a blank is accepted only for an
                // ICD10 line explicitly marked descriptionBlank in a dropdown-filled record. Nothing else.
                if (l.type === 'ICD10' && l.descriptionBlank === true && o.filledBy === 'dropdown') {
                    continue;
                }
                r.fails.push(`${where}: empty description`);
                continue;
            }
            if (/OmniSyn demo code/.test(l.description)) {
                r.fails.push(`${where}: description is the old placeholder "${l.description}"`);
            }
            const isSite = s.codes.some((c) => c.siteLocal === true && c.code === l.code);
            if (isSite) {
                if (!site || l.description?.trim().slice(0, 30).toLowerCase() !== String(site.text).slice(0, 30).toLowerCase()) {
                    r.fails.push(`${where}: description "${l.description}" != siteLocalCode.text "${site?.text}"`);
                }
                if (site && Number(l.fee) !== Number(site.fee)) {
                    r.fails.push(`${where}: fee shown ${l.fee} != siteLocalCode.fee ${site.fee}`);
                }
                continue;
            }
            const e = entryOf(l);
            if (!e) {
                continue;
            }
            const accepted = l.type === 'ICD10' ? [e.short, e.long] : [e.text];
            if (!accepted.some((t) => norm30(t) === norm30(l.description))) {
                r.fails.push(`${where}: description "${l.description.slice(0, 50)}" != catalogue "${String(accepted[0]).slice(0, 50)}" (30-char prefix, case-insensitive)`);
            }
            if (l.type !== 'ICD10') {
                // The dropdown fills the scenario's own fee (demo_scenarios.json); only a line without one shows the catalogue price.
                const own = demoScenarioFee(s.id, l);
                const catFee = e.fee !== null && e.fee !== undefined && e.fee !== '' ? Number(e.fee) : null;
                if (own !== null) {
                    ownFeeLines++;
                    if (Number(l.fee) !== own) {
                        r.fails.push(`${where}: fee shown ${l.fee} != the scenario's own fee ${own} in demo_scenarios.json`);
                    }
                    if (catFee !== null && catFee !== own && Number(l.fee) === catFee) {
                        r.fails.push(`${where}: fee shown ${l.fee} is the catalogue price, demo_scenarios.json says the scenario's own fee is ${own}`);
                    }
                } else if (catFee !== null && Number(l.fee) !== catFee) {
                    r.fails.push(`${where}: fee shown ${l.fee} != catalogue ${catFee} (the scenario has no own fee in demo_scenarios.json)`);
                } else if (catFee === null) {
                    noFeeSource++;
                }
            }
        }
        // README table lists the same code and description
        const rs = st.find((x) => x.n === s.n);
        for (const l of lines) {
            if (rs && !rs.body.includes(`\`${l.code}\``)) {
                r.fails.push(`step ${s.n}: README does not show the code ${l.code}`);
            }
            if (rs && l.description && !rs.body.includes(l.description)) {
                r.fails.push(`step ${s.n}: README does not show the description of ${l.code}`);
            }
        }
        if (rs && /OmniSyn demo code/.test(rs.body)) {
            r.fails.push(`step ${s.n}: README shows the old placeholder "OmniSyn demo code"`);
        }
    }
    if (/Steps without a code line/i.test(text(README))) {
        r.fails.push('README still has the "Steps without a code line" note');
    }
    if (/OmniSyn demo code \d/.test(text(README)) || /OmniSyn demo code \d/.test(text(join(CAPTURE, 'observed.json')))) {
        r.fails.push('placeholder "OmniSyn demo code <band>" still present in README or observed.json');
    }
    r.notes.push(`${lineCount} observed fee-sheet lines checked against the catalogue; ${ownFeeLines} against the scenario's own fee; ${noFeeSource} lines have neither an own fee nor a catalogue fee (band codes), fee NOT asserted`);
    return r;
}

// ---------------------------------------------------------------- criterion 8
export function c8_backoffice_records() {
    const r = res();
    const all = scenarioSteps().filter((s) => s.system === 'omnisyn-backoffice');
    // steps 01 to 67: the six of the earlier plans; group K (68 to K_END) adds screen 4 (Claims), 6, 3 and nothing else (checks-k.mjs reads their values);
    // group L (after K_END) is also back-office on screens 4, 6, 3 (checks-l.mjs reads their values); the observed screen of both must equal scenarios.json
    const scen = all.filter((s) => Number(s.n) <= BASE_STEPS);
    const kOnly = kRows(all);
    const kBack = all.filter((s) => Number(s.n) > BASE_STEPS);
    const obs = new Map(observedRecords().observed.map((o) => [o.id, o]));
    const st = steps();
    if (scen.length !== 6) {
        r.fails.push(`${scen.length} back-office steps before group K, plan has 6 (22, 26, 29, 31, 34, 39)`);
    }
    if (scen.map((s) => s.n).join() !== '22,26,29,31,34,39') {
        r.fails.push(`back-office steps before group K are [${scen.map((s) => s.n)}], plan says 22,26,29,31,34,39`);
    }
    const kScreens = new Set(kOnly.map((s) => s.screen));
    for (const need of [4, 6, 3]) {
        if (!kScreens.has(need)) {
            r.fails.push(`group K has no back-office step on screen ${need}`);
        }
    }
    for (const s of kBack) {
        const o = obs.get(s.id);
        if (!o) {
            r.fails.push(`${s.id}: no observed record (the capture of group K has not run)`);
        } else if (o.screen !== s.screen || o.system !== 'omnisyn-backoffice') {
            r.fails.push(`${s.id}: observed screen ${o.screen} / system ${o.system} != ${s.screen} / omnisyn-backoffice`);
        }
    }
    for (const s of scen) {
        const o = obs.get(s.id);
        if (!o) {
            r.fails.push(`${s.id}: no observed record`);
            continue;
        }
        if (o.screen !== s.screen) {
            r.fails.push(`${s.id}: observed screen ${o.screen} != ${s.screen}`);
        }
        const body = st.find((x) => x.n === s.n)?.body ?? '';
        if (s.screen === 6) {
            if (!Array.isArray(o.tasks) || o.tasks.length !== s.tasks.length) {
                r.fails.push(`${s.id}: ${o.tasks?.length} task records, ${s.tasks.length} expected`);
                continue;
            }
            for (const [i, t] of o.tasks.entries()) {
                if (t.taskRef === 'no task found' || t.taskType === 'no task found' || t.decision === 'no task found') {
                    if (!/no task found/.test(body)) {
                        r.fails.push(`${s.id}: observed "no task found" but README step ${s.n} does not say so`);
                    }
                    continue;
                }
                if (t.accidentRef !== s.tasks[i].accidentRef) {
                    r.fails.push(`${s.id}: task ${i} accident ${t.accidentRef} != ${s.tasks[i].accidentRef}`);
                }
                if (!TASK_TYPES.has(t.taskType)) {
                    r.fails.push(`${s.id}: ${t.accidentRef} taskType "${t.taskType}" not one of ${[...TASK_TYPES]}`);
                }
                if (!/^HITL-\d{8}-\d{4}$/.test(t.taskRef ?? '')) {
                    r.fails.push(`${s.id}: ${t.accidentRef} taskRef "${t.taskRef}"`);
                }
                if (!t.decision) {
                    r.fails.push(`${s.id}: ${t.accidentRef} no decision`);
                }
                if (t.notice && t.taskRef && !t.notice.includes(t.taskRef)) {
                    r.fails.push(`${s.id}: ${t.accidentRef} notice names a different task than ${t.taskRef}: "${t.notice.slice(0, 60)}"`);
                }
                if (!body.includes(t.taskRef) || !body.includes(t.taskType) || !body.includes(t.accidentRef)) {
                    r.fails.push(`step ${s.n}: README lacks the task ref, type or accident ref of ${t.accidentRef}`);
                }
            }
        }
        if (s.screen === 2) {
            const refs = (o.accidentRecords ?? []).map((x) => x.ref);
            for (const want of s.expectRefs) {
                if (!refs.includes(want)) {
                    r.fails.push(`${s.id}: registry does not list ${want}`);
                }
            }
        }
        if (s.screen === 7 && (typeof o.episodeRows !== 'number' || o.pendingRequests === undefined)) {
            r.fails.push(`${s.id}: no episode/pending counts recorded`);
        }
        if (s.screen === 3 && (o.chain === undefined || o.notCheckedListed === undefined)) {
            r.fails.push(`${s.id}: no chain / not-checked record`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 9
export function c9_secrets() {
    const r = res();
    const names = ['OMNISYN_INTEGRATION_KEY', 'OMNISYN_INTEGRATION_ID', 'OMNISYN_BASE_URL', 'OMNISYN_WEB_PASSWORD', 'OPENEMR_ADMIN_PASSWORD'];
    const secrets = [];
    for (const n of names) {
        const v = process.env[n];
        if (v && v.length >= 4) {
            // Under 8 characters the value is a common word (the default admin password is "pass"): whole words only.
            const esc = v.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            secrets.push({ label: `env:${n}`, value: v, re: v.length >= 8 ? null : new RegExp(`(?<![\\w])${esc}(?![\\w])`) });
        } else {
            r.notes.push(`env ${n} not set: value NOT scanned, pattern scan only`);
        }
    }
    const files = walk(WALK);
    const textExt = /\.(md|json|mjs|js|txt|html)$/;
    for (const f of files) {
        const buf = readFileSync(f);
        const body = buf.toString('latin1');
        const rel = relative(REPO, f);
        for (const s of secrets) {
            if (s.re ? s.re.test(body) : body.includes(Buffer.from(s.value, 'utf8').toString('latin1'))) {
                r.fails.push(`${rel}: contains the value of ${s.label} (value not shown)`);
            }
        }
        if (/(^|\/)\.env/.test(rel) || /\.env$/.test(rel)) {
            r.fails.push(`${rel}: an env file is in the walkthrough folder`);
        }
        if (!textExt.test(f)) {
            continue;
        }
        const lines = body.split('\n');
        lines.forEach((line, i) => {
            if (/eyJ[A-Za-z0-9_-]/.test(line)) {
                r.fails.push(`${rel}:${i + 1}: contains "eyJ" (JWT-shaped)`);
            }
            if (/Bearer /.test(line)) {
                r.fails.push(`${rel}:${i + 1}: contains "Bearer "`);
            }
            if (/x-omnisyn[\w-]*\s*[:=]\s*\S/i.test(line)) {
                r.fails.push(`${rel}:${i + 1}: x-omnisyn header value`);
            }
            for (const t of line.match(/(?<![A-Za-z0-9_-])[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-])/g) ?? []) {
                if (/[A-Z]/.test(t) && /[a-z]/.test(t) && /\d/.test(t)) {
                    r.fails.push(`${rel}:${i + 1}: 43-character base64url-shaped token`);
                }
            }
        });
        if (/x-omnisyn/i.test(body)) {
            r.notes.push(`${rel}: mentions x-omnisyn without a value (informational)`);
        }
    }
    r.notes.push(`${files.length} files scanned; ${secrets.length} secret values compared from the environment (${secrets.map((s) => s.label).join(', ') || 'none'})`);
    return r;
}

// ---------------------------------------------------------------- criterion 10
export function c10_fresh_volume_text() {
    const r = res();
    const src = text(README);
    const man = catalogue().manifest.counts;
    const first = section(/Prerequisites/) + '\n' + src.split(/^### First start$/m)[1]?.split(/^### Every re-run/m)[0];
    if (!/^### First start$/m.test(src)) {
        r.fails.push('no "### First start" heading');
    }
    if (!/^### Every re-run/m.test(src)) {
        r.fails.push('no "### Every re-run" heading');
    }
    const firstStart = src.split(/^### First start$/m)[1]?.split(/^### /m)[0] ?? '';
    const rerun = src.split(/^### Every re-run.*$/m)[1]?.split(/^## /m)[0] ?? '';
    for (const [name, body] of [['First start', firstStart], ['Every re-run', rerun]]) {
        if (!/OMNISYN_SEED_DEMO=1/.test(body)) {
            r.fails.push(`${name}: no OMNISYN_SEED_DEMO=1`);
        }
        if (/\b(mysql|mariadb)\b.*<|\.sql\b|\bdump\b|source\s+\S+\.sql|OmniSyn_OpenEMR_Codes/i.test(body.replace(/manifest\.json/g, ''))) {
            r.fails.push(`${name}: mentions an SQL dump or a manual load`);
        }
        if (!/(nothing to load by hand|no manual load|No code list is loaded by hand)/i.test(body)) {
            r.fails.push(`${name}: does not say that nothing is loaded by hand`);
        }
    }
    if (!/seeds[^.]*code lists/i.test(firstStart)) {
        r.fails.push('First start: does not say OMNISYN_SEED_DEMO=1 seeds the code lists');
    }
    const counts = new RegExp(`${man.tosp} TOSP[^.]*?${man.services}[^.]*?OS-?[^.]*?${man.icd10} ICD10[^.]*?${man.prices} prices`);
    for (const [name, body] of [['credentials table', section(/Credentials review/)], ['First start', firstStart]]) {
        if (!counts.test(body)) {
            r.fails.push(`${name}: counts do not equal manifest.json (tosp ${man.tosp}, services ${man.services}, icd10 ${man.icd10}, prices ${man.prices})`);
        }
    }
    const readmeNoManifest = src.replace(/OmniSyn_OpenEMR_Codes/g, '');
    if (/load(ing)? (the )?(sql )?dump|OmniSyn_OpenEMR_Codes\.sql|<\s*\S+\.sql/i.test(src)) {
        r.fails.push('README contains an instruction to load an SQL dump');
    }
    void readmeNoManifest;
    // order: OmniSyn fresh -> OpenEMR fresh -> bridge recreate
    const fresh = section(/Which OmniSyn API/) + src.split(/^### Fresh start with a local OmniSyn stack$/m)[1]?.split(/^## /m)[0];
    const iO = fresh.indexOf('# 1. OmniSyn');
    const iE = fresh.indexOf('# 3. OpenEMR');
    const iB = fresh.indexOf('# 4. the bridge');
    if (!(iO >= 0 && iE > iO && iB > iE)) {
        r.fails.push(`fresh-start order is not OmniSyn fresh (${iO}) < OpenEMR fresh (${iE}) < bridge (${iB})`);
    }
    // credentials table lists the three web variables by name only
    const cred = section(/Credentials review/);
    for (const v of ['OMNISYN_WEB_URL', 'OMNISYN_WEB_USER', 'OMNISYN_WEB_PASSWORD']) {
        const row = cred.split('\n').find((l) => l.startsWith('|') && l.includes(`\`${v}\``));
        if (!row) {
            r.fails.push(`credentials table does not list ${v}`);
        } else if (/=\s*\S/.test(row.split('|')[1] ?? '')) {
            r.fails.push(`credentials table gives a value for ${v}`);
        }
    }
    // the stale "CPT4 codes" wording is retired
    if (/seeds the 16 demo patients, the demo users and the CPT4 codes/.test(src) || /seeds[^|]*the CPT4 codes\b/.test(cred)) {
        r.fails.push('credentials table still says the seed only adds "the CPT4 codes"');
    }
    void first;
    if (!/--group|CAPTURE_GROUPS/.test(section(/Regenerate/)) || /CAPTURE_ONLY/.test(src)) {
        r.fails.push('Regenerate section does not use CAPTURE_GROUPS, or CAPTURE_ONLY is still mentioned');
    }
    return r;
}

// ---------------------------------------------------------------- criterion 11 (static only: the capture is never run here)
export function c11_capture_script_static() {
    const r = res();
    const src = text(join(CAPTURE, 'capture.mjs'));
    const code = src.replace(/^\s*(\*|\/\/|\/\*).*$/gm, '');
    const exit2 = code.indexOf('process.exit(2)');
    const firstNet = Math.min(...['chromium.launch', '.goto(', 'fetch(', 'new OmniSynWeb'].map((s) => {
        const i = code.indexOf(s);
        return i < 0 ? Infinity : i;
    }));
    if (exit2 < 0 || exit2 > firstNet) {
        r.fails.push('usage exit(2) does not precede the first browser/network call in capture.mjs');
    }
    if (!/OPENEMR_BASE_URL/.test(code) || !/baseUrl\s*===\s*''|!baseUrl/.test(code)) {
        r.fails.push('capture.mjs does not test the unset OPENEMR_BASE_URL');
    }
    if (!/CAPTURE_GROUPS/.test(code) || /CAPTURE_ONLY/.test(code)) {
        r.fails.push('capture.mjs does not read CAPTURE_GROUPS, or still reads CAPTURE_ONLY');
    }
    if (!/OMNISYN_WEB_URL/.test(code)) {
        r.fails.push('capture.mjs does not read OMNISYN_WEB_URL');
    }
    // unknown group => exit 2: find parseGroups and require an exit(2) (or a throw handled as 2) for letters outside A-G
    const pg = /function parseGroups[\s\S]*?\n}\n/.exec(code)?.[0] ?? '';
    if (!pg || !/GROUP_ORDER\.includes\(/.test(pg) || !/fail2\(|exit\(2\)/.test(pg) || !/function fail2[\s\S]*?process\.exit\(2\)/.test(code)) {
        r.fails.push('parseGroups does not visibly reject unknown groups with exit 2');
    }
    if (!/needsBackoffice[\s\S]{0,200}OMNISYN_WEB_URL|webUrl\s*===\s*''[\s\S]{0,200}exit\(2\)|needsBackoffice\s*&&[\s\S]{0,300}exit\(2\)/.test(code)) {
        r.fails.push('capture.mjs does not exit 2 for a back-office group without OMNISYN_WEB_URL');
    }
    // env reads are by static name; no secret printed
    if (/process\.env\[|\{[^}]*\}\s*=\s*process\.env|Object\.(keys|entries|values)\(process\.env|\.\.\.process\.env/.test(code)) {
        r.fails.push('process.env accessed dynamically in capture.mjs');
    }
    for (const f of walk(CAPTURE).filter((p) => p.endsWith('.mjs'))) {
        const s = text(f);
        for (const [i, line] of s.split('\n').entries()) {
            if (/(console\.|stdout\.write|stderr\.write|\blog\()/.test(line) && /(demoPassword|adminPassword|OMNISYN_WEB_PASSWORD|OMNISYN_INTEGRATION_KEY|\.password\b|webPassword)/.test(line)) {
                r.fails.push(`${relative(REPO, f)}:${i + 1}: secret-holding identifier in an output call`);
            }
            if (/\.fill\([^)]*(integration_key|integration-key)/i.test(line)) {
                r.fails.push(`${relative(REPO, f)}:${i + 1}: script types into the key field`);
            }
        }
    }
    r.notes.push('static checks only; capture.mjs was not run (no network, no docker)');
    return r;
}

// ---------------------------------------------------------------- criterion 12
export function c12_license_spelling_scope() {
    const r = res();
    const mjs = [...walk(CAPTURE).filter((f) => f.endsWith('.mjs')), ...walk(OWN_DIR).filter((f) => f.endsWith('.mjs'))];
    for (const f of mjs) {
        const m = /@license\s+(.*)/.exec(text(f).slice(0, 1500));
        if (!m || m[1].trim() !== STANDARD_LICENSE) {
            r.fails.push(`${relative(REPO, f)}: @license missing or not the standard value`);
        }
    }
    r.notes.push(`${mjs.length} .mjs files with license header checked`);
    let cs = null;
    try {
        execFileSync('codespell', ['--version'], { stdio: 'pipe' });
        cs = 'codespell';
    } catch {
        cs = null;
    }
    if (!cs) {
        r.notes.push('codespell not installed on this host: run it in the container (orchestrator command); spelling NOT checked here');
    } else {
        try {
            execFileSync(cs, ['--config', join(REPO, '.codespellrc'), WALK, OWN_DIR], { stdio: 'pipe' });
        } catch (e) {
            r.fails.push(`codespell: ${String(e.stdout ?? e.message).slice(0, 500)}`);
        }
    }
    const out = execFileSync('git', ['-C', REPO, 'status', '--porcelain', '-uall'], { encoding: 'utf8' });
    const allowed = [
        'docs/omnisyn/walkthrough/',
        'docs/work/omnisyn-walkthrough-redo/',
        'docs/work/omnisyn-walkthrough-divergences/',
        'docs/work/omnisyn-walkthrough-refresh/',
        'docs/work/omnisyn-walkthrough-claims-decisions/',
        'docs/work/omnisyn-walkthrough-claim-lifecycle/',
        'docs/work/omnisyn-walkthrough-clean-db/',
        '.claude/skills/omnisyn-walkthrough/SKILL.md',
        'interface/modules/custom_modules/oe-module-omnisyn/README.md',
        'interface/modules/custom_modules/oe-module-omnisyn/docs/CLERK_PARITY.md',
        'interface/modules/custom_modules/oe-module-omnisyn/docs/MAPPING.md',
        'tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/',
        'tests/Tests/Isolated/Modules/OmniSyn/ComposeImagePinTest.php',
    ];
    const lines = out.split('\n').filter(Boolean);
    for (const l of lines) {
        const p = l.slice(3).replace(/^"|"$/g, '').replace(/^.* -> /, '');
        if (!allowed.some((a) => p.startsWith(a))) {
            r.fails.push(`path outside the plan's section 5: ${l}`);
        }
        if (p.includes('/node_modules/')) {
            r.fails.push(`node_modules is not ignored: ${p}`);
        }
        if (/(^|\/)\.env/.test(p)) {
            r.fails.push(`.env file added: ${p}`);
        }
    }
    r.notes.push(`${lines.length} git status lines checked`);
    return r;
}

// ---------------------------------------------------------------- divergence-closing plan, criteria 1 to 4, 6 to 11
const MODULE_DIR = join(REPO, 'interface', 'modules', 'custom_modules', 'oe-module-omnisyn');

/** Text files of docs/omnisyn and the module docs that must not keep the old "unproven" wording (history evidence excluded). */
function wordingFiles() {
    const files = walk(join(REPO, 'docs', 'omnisyn')).filter((f) => /\.(md|json|mjs)$/.test(f) && !/(^|\/)(package-lock\.json|observed\.json)$/.test(f));
    files.push(join(MODULE_DIR, 'README.md'));
    files.push(...walk(join(MODULE_DIR, 'docs')).filter((f) => f.endsWith('.md')));
    return files;
}

export function c13_divergences_closed() {
    const r = res();
    const sc = json(join(CAPTURE, 'scenarios.json'));
    const steps_ = scenarioSteps();
    const st = steps();
    const readme = text(README);
    const notes = section(/^## Divergence notes/);
    const byId = (id) => steps_.find((x) => x.id === id);
    const body = (id) => st.find((x) => x.n === byId(id)?.n)?.body ?? '';
    const parityLine = (id) => text(join(MODULE_DIR, 'docs', 'CLERK_PARITY.md')).split('\n').find((l) => l.startsWith(`| ${id} |`)) ?? '';
    const covRows = tableByHeader(['Id', 'Patient', 'Class', 'Coverage']);
    const covRow = (id) => covRows.find((c) => c[0] === id)?.[3] ?? '';

    // criterion 1: no scenario is divergent
    // The original steps never diverge; a new step (after step 40) may carry recordedLive, and then needs its note in the README.
    const divergent = steps_.filter((x, i) => 'divergent' in x || (i < ORIGINAL_STEPS && 'recordedLive' in x)).map((x) => x.id);
    if (divergent.length) {
        r.fails.push(`steps with a divergent marker, or a recordedLive marker among the original ${ORIGINAL_STEPS}, are [${divergent}], plan says none`);
    }
    for (const x of steps_.slice(ORIGINAL_STEPS)) {
        if ('recordedLive' in x && !notes.split('\n').some((l) => l.includes(x.id))) {
            r.fails.push(`${x.id}: carries recordedLive but the Divergence notes do not mention it`);
        }
    }
    for (const x of steps_) {
        if ('localDivergence' in x || 'rerunSensitive' in x) {
            r.fails.push(`${x.id}: still carries localDivergence or rerunSensitive`);
        }
    }
    const s33 = byId('S33');
    if (s33?.expected?.status !== 'CLEARED' || JSON.stringify(s33?.expected?.errors) !== '[]') {
        r.fails.push(`S33: expected is ${JSON.stringify(s33?.expected)}, plan keeps CLEARED with no errors`);
    }

    // criterion 2: encounter dates
    if (sc.omnisynAsOfDate !== AS_OF) {
        r.fails.push(`scenarios.json omnisynAsOfDate is ${JSON.stringify(sc.omnisynAsOfDate)}, expected ${AS_OF}`);
    }
    for (const x of steps_) {
        const want = ALL_DATED.has(x.id) ? AS_OF : undefined;
        if (x.encounterDate !== want) {
            r.fails.push(`${x.id}: encounterDate is ${JSON.stringify(x.encounterDate)}, expected ${JSON.stringify(want)}`);
        }
    }

    // criterion 3: ERR-25
    const e25 = byId('ERR-25');
    if (e25?.expected?.status !== 'REFERRED' || JSON.stringify(e25?.expected?.errors) !== '["ERR-25"]' || e25?.expected?.saveBlocked !== false) {
        r.fails.push(`ERR-25 expected is ${JSON.stringify(e25?.expected)}, plan says {"status":"REFERRED","errors":["ERR-25"],"saveBlocked":false}`);
    }
    if (e25 && ('recordedLive' in e25 || 'divergent' in e25)) {
        r.fails.push('ERR-25 still has recordedLive or divergent');
    }
    if (e25?.slug !== 'err25-cob-referred' || e25?.title !== 'ERR-25: other payer paid in full') {
        r.fails.push(`ERR-25 slug/title are "${e25?.slug}" / "${e25?.title}", plan says err25-cob-referred / "ERR-25: other payer paid in full"`);
    }
    const b25 = body('ERR-25');
    if (!/Save is not blocked/i.test(b25) || !/REFERRED/.test(b25) || !/ERR-25/.test(b25)) {
        r.fails.push('README ERR-25 step text does not say "Save is not blocked" with REFERRED and ERR-25');
    }
    if (/Expected[^\n]*BLOCKED/.test(b25.replace(/Do not submit/g, '')) && !/not blocked|stale/i.test(b25)) {
        r.fails.push('README ERR-25 step still expects BLOCKED');
    }
    if (/recorded (live )?divergence/i.test(b25) || /\(recorded divergence\)/i.test(st.find((x) => x.n === e25?.n)?.title ?? '')) {
        r.fails.push('README ERR-25 step still calls itself a recorded divergence');
    }
    if (!/REFERRED/.test(covRow('ERR-25'))) {
        r.fails.push(`README coverage row for ERR-25 does not say REFERRED: "${covRow('ERR-25')}"`);
    }
    if (!/REFERRED/.test(parityLine('ERR-25')) || !/ERR-25/.test(parityLine('ERR-25'))) {
        r.fails.push('CLERK_PARITY.md ERR-25 row does not say REFERRED with ERR-25');
    }
    if (/Save is not blocked|not block/i.test(parityLine('ERR-25')) === false) {
        r.fails.push('CLERK_PARITY.md ERR-25 row does not say the module does not block on REFERRED');
    }

    // criterion 4 and 11: UNPRICED with a site-local code
    const un = byId('UNPRICED');
    const cat = catalogue();
    if (!un) {
        r.fails.push('UNPRICED step missing');
    } else {
        if (un.slug !== 'unpriced-site-local' || un.patient !== 'SYN-P01' || un.payload !== 'bands') {
            r.fails.push(`UNPRICED slug/patient/payload are ${un.slug}/${un.patient}/${un.payload}, plan says unpriced-site-local/SYN-P01/bands`);
        }
        if (un.title !== 'UNPRICED: a site-local code with no published cap') {
            r.fails.push(`UNPRICED title is "${un.title}"`);
        }
        if (JSON.stringify(un.codes) !== JSON.stringify([{ type: 'CPT4', code: SITE_LOCAL, siteLocal: true }])) {
            r.fails.push(`UNPRICED codes are ${JSON.stringify(un.codes)}, plan says one CPT4 ${SITE_LOCAL} siteLocal without band`);
        }
        if (un.expected?.status !== 'UNPRICED' || JSON.stringify(un.expected?.errors) !== '["ERR-05"]') {
            r.fails.push(`UNPRICED expected is ${JSON.stringify(un.expected)}, plan says UNPRICED + ERR-05`);
        }
        if ('divergent' in un || 'recordedLive' in un) {
            r.fails.push('UNPRICED still has divergent or recordedLive');
        }
        const usesOld = JSON.stringify(un.codes).match(/"(7C|SA724S)"/);
        if (usesOld) {
            r.fails.push(`UNPRICED still uses ${usesOld[1]}`);
        }
    }
    for (const x of steps_) {
        for (const c of x.codes ?? []) {
            if (c.code === 'SA724S' && x.id === 'UNPRICED') {
                r.fails.push('UNPRICED uses SA724S');
            }
        }
    }
    const sl = sc.siteLocalCode;
    if (!sl || sl.type !== 'CPT4' || sl.code !== SITE_LOCAL || sl.text !== SITE_LOCAL_TEXT || String(sl.fee) !== String(un?.panel?.gross)) {
        r.fails.push(`siteLocalCode is ${JSON.stringify(sl)}, plan says CPT4 ${SITE_LOCAL} "${SITE_LOCAL_TEXT}" with fee equal to the step's panel.gross (${un?.panel?.gross})`);
    }
    if (cat.tosp.has(SITE_LOCAL) || cat.services.has(SITE_LOCAL)) {
        r.fails.push(`${SITE_LOCAL} is in tosp.json or services.json`);
    }
    const bu = body('UNPRICED');
    if (!bu.includes(SITE_LOCAL) || !bu.includes('Administration > Practice > Codes') || !bu.includes(SITE_LOCAL_TEXT)) {
        r.fails.push(`README UNPRICED step lacks ${SITE_LOCAL}, "Administration > Practice > Codes" or "${SITE_LOCAL_TEXT}"`);
    }
    if (!bu.includes('ERR-05')) {
        r.fails.push('README UNPRICED step does not mention ERR-05');
    }
    if (!/^Captured, step 19/.test(covRow('UNPRICED'))) {
        r.fails.push(`README coverage row for UNPRICED is "${covRow('UNPRICED')}", expected "Captured, step 19"`);
    }
    if (!/ERR-05/.test(parityLine('UNPRICED')) || !/site-local/i.test(parityLine('UNPRICED'))) {
        r.fails.push('CLERK_PARITY.md UNPRICED row does not mention ERR-05 and a site-local code');
    }

    // criterion 6 (file part): observed records of the five ids
    const obs = new Map(observedRecords().observed.map((o) => [o.id, o]));
    // the dated steps carry the date of the module's own demo_scenarios.json
    const demoDates = new Map(json(join(MODULE_DIR, 'data', 'demo_scenarios.json')).scenarios.map((d) => [d.id, d.encounterDate]));
    for (const id of ALL_DATED) {
        if (demoDates.get(id) !== AS_OF) {
            r.fails.push(`demo_scenarios.json ${id}: encounterDate is ${JSON.stringify(demoDates.get(id))}, expected ${AS_OF}`);
        }
    }
    for (const id of DATED_NEW_STEPS) {
        if (!body(id).includes(AS_OF)) {
            r.fails.push(`README ${id} step text does not mention the visit date ${AS_OF}`);
        }
    }
    for (const id of ALL_DATED) {
        if (obs.get(id)?.encounterDate !== AS_OF) {
            r.fails.push(`observed.json ${id}: encounterDate is ${JSON.stringify(obs.get(id)?.encounterDate)}, expected ${AS_OF} (waiting for the recapture if the record is old)`);
        }
    }
    const want6 = { S44: 'CLEARED', S36: 'ADVISORY', 'ERR-25': 'REFERRED', UNPRICED: 'UNPRICED', S33: 'CLEARED' };
    for (const [id, status] of Object.entries(want6)) {
        const o = obs.get(id);
        if (o?.observedStatus !== status) {
            r.fails.push(`observed.json ${id}: observedStatus ${o?.observedStatus}, expected ${status}`);
        }
        if (o?.matchesExpectation !== true) {
            r.fails.push(`observed.json ${id}: matchesExpectation ${o?.matchesExpectation}, expected true`);
        }
    }
    const o33 = obs.get('S33');
    if (o33?.expected?.status !== 'CLEARED') {
        r.fails.push('observed.json S33: fixture is not CLEARED');
    }
    if (JSON.stringify(o33?.observedErrors ?? []) !== JSON.stringify(o33?.expected?.errors ?? [])) {
        r.fails.push(`observed.json S33: observed errors ${JSON.stringify(o33?.observedErrors)} != fixture ${JSON.stringify(o33?.expected?.errors)}`);
    }
    for (const k of Object.keys(byId('S33')?.expected?.amounts ?? {})) {
        if (o33?.observedAmounts?.[k] !== byId('S33').expected.amounts[k]) {
            r.fails.push(`observed.json S33: observed ${k} ${o33?.observedAmounts?.[k]} != fixture ${byId('S33').expected.amounts[k]}`);
        }
    }
    if (obs.get('UNPRICED')?.siteLocalCode !== 'created') {
        r.fails.push(`observed.json UNPRICED: siteLocalCode is ${JSON.stringify(obs.get('UNPRICED')?.siteLocalCode)}, expected "created"`);
    }
    for (const [id, texts] of Object.entries(PANEL_TEXT)) {
        for (const t of texts) {
            if (!String(obs.get(id)?.observedText ?? '').includes(t)) {
                r.fails.push(`observed.json ${id}: observedText lacks the message text "${t}" (the panel prints no error code for this status)`);
            }
        }
    }
    const feeIds = new Set(steps_.filter((x) => x.kind === 'fee' && x.expected).map((x) => x.id));
    const notMatching = [...obs.values()].filter((o) => feeIds.has(o.id) && o.matchesExpectation !== true).map((o) => o.id);
    if (notMatching.length) {
        r.fails.push(`observed.json: matchesExpectation is not true for [${notMatching}]; no step may differ`);
    }

    // criterion 7: divergence table and notes
    const div = divergenceTable();
    const fee = steps_.filter((x) => x.kind === 'fee');
    for (const x of fee) {
        const d = div.get(x.n);
        if (!d || d.id !== x.id) {
            r.fails.push(`divergence table has no row for step ${x.n} ${x.id}`);
        } else if (Number(x.n) <= ORIGINAL_STEPS && d.recorded !== 'same as expected') {
            r.fails.push(`divergence table row ${x.id}: recorded "${d.recorded}"`);
        }
    }
    const s33row = div.get(byId('S33')?.n);
    if (!s33row || s33row.recorded !== 'same as expected' || !s33row.observed.startsWith('CLEARED')) {
        r.fails.push(`divergence table row S33 is ${JSON.stringify(s33row)}, expected recorded "same as expected" and observed CLEARED`);
    }
    const bullets = notes.split('\n').filter((l) => l.startsWith('- **'));
    for (const id of ['S36', 'S44', 'ERR-25', 'UNPRICED']) {
        if (bullets.some((l) => l.startsWith(`- **${id}**`))) {
            r.fails.push(`Divergence notes still has a bullet for ${id}`);
        }
    }
    // no divergence remains: the README says so and names the upstream fix
    if (!/Recorded divergences reproduced: none\./.test(readme)) {
        r.fails.push('README lacks "Recorded divergences reproduced: none."');
    }
    if (/Recorded divergences that answered differently: S33/.test(readme) || /\bremaining divergence\b.*S33/i.test(readme)) {
        r.fails.push('README still lists S33 as a divergence that answered differently');
    }
    if (!/Recorded divergences that answered differently: none\./.test(readme) || !/no open divergence/i.test(readme)) {
        r.fails.push('README does not state that no recorded divergence remains');
    }
    if (!/of which (0|none) (is|are) (a )?recorded divergences?/i.test(readme) && /of which [1-9] (is|are) (a )?recorded divergences?/.test(readme)) {
        r.fails.push('README fee-sheet summary still counts a recorded divergence');
    }
    if (/^## D\. Edge statuses and the recorded divergence$/m.test(readme)) {
        r.fails.push('README group D heading still names "the recorded divergence"');
    }
    if (!/PR #27|pull\/27/.test(readme) || !/issue #26|issues\/26|omnisyn-poc#26/.test(readme)) {
        r.fails.push('README does not name OmniSyn PR #27 and issue #26 as the reason S33 now matches');
    }
    if (!/27c1043/.test(readme)) {
        r.fails.push('README does not pin the OmniSyn commit 27c1043');
    }
    {
        const prov = JSON.parse(readFileSync(join(CAPTURE, 'scenarios.json'), 'utf8')).lifecycleProvenance ?? {};
        const sentences = (t) => t.split(/(?<=[.!?])\s+|\n+/);
        const firstOk = (t) => sentences(t).some((x) => /27c1043/.test(x) && /\bfirst\b/i.test(x) && /observed|matched|matches/i.test(x));
        if (!firstOk(readme)) {
            r.fails.push('README does not say 27c1043 is where S33 was first observed to match');
        }
        if (!firstOk(parityLine('S33'))) {
            r.fails.push('CLERK_PARITY.md S33 row does not say 27c1043 is where S33 was first observed to match');
        }
        const pc = typeof prov.omnisynCommit === 'string' ? prov.omnisynCommit : '';
        if (pc === '' || !readme.includes(pc.slice(0, 7))) {
            r.fails.push(`README does not name the ${prov.capturedOn} capture's provenance commit ${pc.slice(0, 7)}`);
        }
    }
    if (!/Observed here: `CLEARED`/.test(notes) || !/matches the fixture/.test(body('S33'))) {
        r.fails.push('README S33 does not say it now observes CLEARED and matches the fixture');
    }
    if (!/Closed: matches since OmniSyn PR #27/.test(parityLine('S33')) || !/27c1043/.test(parityLine('S33')) || !/issues\/26/.test(parityLine('S33'))) {
        r.fails.push('CLERK_PARITY.md S33 row does not say closed since PR #27 with issue #26 and commit 27c1043');
    }
    if (!/S33 \(closed\)/.test(text(join(MODULE_DIR, 'docs', 'CLERK_PARITY.md'))) || !/No divergence is open/.test(text(join(MODULE_DIR, 'docs', 'CLERK_PARITY.md')))) {
        r.fails.push('CLERK_PARITY.md status section lacks "S33 (closed)" or "No divergence is open"');
    }
    {
        const b = body('S33');
        if (!/PR #27|pull\/27/.test(b + notes) || !/CLEARED/.test(b)) {
            r.fails.push('README S33 step text or Divergence notes lacks PR #27 and CLEARED');
        }
        if (/recorded divergence\)/i.test(st.find((x) => x.n === byId('S33')?.n)?.title ?? '')) {
            r.fails.push('README S33 step title still says recorded divergence');
        }
    }

    // criterion 8: dated steps explained in the README
    for (const id of DATED_STEPS) {
        const b = body(id);
        if (!b.includes(AS_OF) || !/service_date/.test(b) || !/as-of date/i.test(b)) {
            r.fails.push(`README ${id} step text lacks ${AS_OF}, service_date or "as-of date"`);
        }
        if (!/Visit date|Date of Service/i.test(b)) {
            r.fails.push(`README ${id} step text does not say the visit date / Date of Service`);
        }
    }

    // criterion 9: the old wording is gone, the S33 cause is stated
    for (const f of wordingFiles()) {
        const t = text(f);
        for (const [i, line] of t.split('\n').entries()) {
            if (/probable cause|not proven|probably fixture grading|accepted as recorded, not fixed/i.test(line)) {
                r.fails.push(`${relative(REPO, f)}:${i + 1}: old wording "${line.trim().slice(0, 80)}"`);
            }
        }
    }
    // S33 history: the S33 step text plus the S33 history bullet in "Divergence notes" (not the whole README)
    const s33Bullet = notes.split('\n').find((l) => /^- \*\*S33\*\*/.test(l)) ?? '';
    if (s33Bullet === '') {
        r.fails.push('README "Divergence notes" has no S33 history bullet');
    }
    const b33 = `${body('S33')}\n${s33Bullet}`;
    const probes = [
        [/K80\.2 gallstones`?[^;.\n]{0,40}CLEARED/, '`K80.2 gallstones` CLEARED'],
        [/before OmniSyn PR #27[^\n]{0,400}`ADVISORY` ERR-21 for `K80\.2` and `K80\.20`/i, '`K80.2` ADVISORY ERR-21 (before PR #27)'],
        [/ADVISORY` ERR-21 for `K80\.2` and `K80\.20`/, '`K80.20` ADVISORY ERR-21 (history)'],
        [/(no diagnosis|none|without a diagnosis)[^;.\n]{0,40}CLEARED/i, 'no diagnosis CLEARED'],
    ];
    for (const [re, label] of probes) {
        if (!re.test(b33)) {
            r.fails.push(`S33 bullet lacks the probe result ${label}`);
        }
    }
    for (const [re, label] of [[/exact string/, 'exact string'], [/(verified on|probes of|read through the OmniSyn debug simulator on|earlier on) 2026-12-15/, '2026-12-15 probe date'], [/debug simulator/, 'debug simulator'], [/upstream/i, 'upstream']]) {
        if (!re.test(b33)) {
            r.fails.push(`S33 bullet lacks "${label}"`);
        }
        if (!re.test(text(join(CAPTURE, 'readme-text.json')))) {
            r.fails.push(`readme-text.json lacks "${label}" for S33`);
        }
        if (!re.test(parityLine('S33')) && !re.test(text(join(MODULE_DIR, 'docs', 'CLERK_PARITY.md')))) {
            r.fails.push(`CLERK_PARITY.md lacks "${label}" for S33`);
        }
    }
    if (!/exact string/.test(parityLine('S33')) || !/upstream/i.test(parityLine('S33'))) {
        r.fails.push('CLERK_PARITY.md S33 row lacks "exact string" or "upstream"');
    }

    // criterion 10: S36 and S44 rows carry the date
    for (const id of DATED_STEPS) {
        if (!parityLine(id).includes(AS_OF)) {
            r.fails.push(`CLERK_PARITY.md ${id} row does not mention ${AS_OF}`);
        }
    }
    const rows = parityRows();
    if (rows.length !== 57) {
        r.fails.push(`CLERK_PARITY.md has ${rows.length} rows, expected 57`);
    }
    if (!/Status after the 2026-12-15 walkthrough/.test(text(join(MODULE_DIR, 'docs', 'CLERK_PARITY.md')))) {
        r.fails.push('CLERK_PARITY.md has no "Status after the 2026-12-15 walkthrough" bullet');
    }

    // criterion 12 and 13: render is idempotent over the committed files; scripts parse
    for (const f of ['capture.mjs', 'render-readme.mjs']) {
        try {
            execFileSync(process.execPath, ['--check', join(CAPTURE, f)], { stdio: 'pipe' });
        } catch (e) {
            r.fails.push(`node --check ${f}: ${String(e.stderr ?? e.message).slice(0, 300)}`);
        }
    }
    try {
        execFileSync(process.execPath, [join(CAPTURE, 'render-readme.mjs'), '--check'], { stdio: 'pipe', cwd: CAPTURE });
    } catch (e) {
        r.fails.push(`render-readme.mjs --check: ${String(e.stderr ?? e.message).slice(0, 500)}`);
    }
    r.notes.push('docs/evidence (a recorded run kept as history) is excluded from the old-wording scan');
    return r;
}

/** Hand-written outbox/audit narrative of steps 37-39 must be backed by observed.json. */
export function c14_outbox_audit_prose_backed() {
    const r = res();
    const obs = json(join(CAPTURE, 'observed.json')).observed;
    const raw = text(join(CAPTURE, 'observed.json'));
    const st = steps();
    const stepOf = (id) => {
        const o = obs.find((x) => x.id === id);
        return st.find((x) => x.n === o?.step)?.body ?? '';
    };
    const audit = obs.find((x) => x.id === 'replay-audit');
    const auditText = String(audit?.notCheckedText ?? '');
    const encIds = [...auditText.matchAll(/ENC-([0-9a-f]+)/g)].map((m) => m[1]);
    const times = new Set();
    for (const m of auditText.matchAll(/T(\d\d:\d\d:\d\d)/g)) {
        times.add(m[1]);
    }
    for (const id of ['replay-late-1', 'replay-late-2', 'replay-audit']) {
        const b = stepOf(id);
        if (b === '') {
            r.fails.push(`README step for ${id} not found`);
            continue;
        }
        for (const m of b.matchAll(/ENC-([0-9a-f]+)/g)) {
            const pre = m[1];
            if (!encIds.some((e) => e.startsWith(pre))) {
                r.fails.push(`README ${id} states ENC-${pre}, not backed by observed.json notCheckedText (${encIds.map((e) => `ENC-${e.slice(0, 4)}...`)})`);
            }
        }
        for (const m of b.matchAll(/\b(\d\d:\d\d:\d\d)\b/g)) {
            if (!times.has(m[1])) {
                r.fails.push(`README ${id} states time ${m[1]}, not an audit entry time in observed.json notCheckedText (audit times ${[...times]})`);
            }
        }
        for (const m of b.matchAll(/(\d+) entries/g)) {
            if (Number(m[1]) !== audit?.notCheckedItems) {
                r.fails.push(`README ${id} states "${m[0]}", observed.json notCheckedItems is ${audit?.notCheckedItems}`);
            }
        }
    }
    if (times.size === 0) {
        r.fails.push(`observed.json replay-audit notCheckedText has no audit entry time to back the README times (record: notCheckedListed ${audit?.notCheckedListed}, notCheckedItems ${audit?.notCheckedItems}, notCheckedText ${JSON.stringify(audit?.notCheckedText)}, capturedOn ${audit?.capturedOn})`);
    }

    // step 40 (reset-demo): README numbers equal the observed result-page record
    const reset = obs.find((x) => x.id === 'reset-demo');
    const resetText = String(reset?.text ?? '');
    const resetBody = stepOf('reset-demo');
    if (resetBody === '' || resetText === '') {
        r.fails.push('README step or observed.json record for reset-demo not found');
    } else {
        const seen = (label) => {
            const m = resetText.match(new RegExp(`${label}\\s+(\\d+)`));
            return m === null ? null : Number(m[1]);
        };
        const observedCounts = {
            patients: seen('Demo patients deleted'),
            rows: seen('Rows deleted'),
            events: seen('Queued events removed'),
            billing: seen('billing'),
        };
        for (const [k, v] of Object.entries(observedCounts)) {
            if (v === null) {
                r.fails.push(`observed.json reset-demo text has no number for ${k}`);
            }
        }
        const stated = [
            ['patients', /demo patients deleted (\d+)/],
            ['rows', /rows deleted (\d+)/],
            ['events', /queued events removed (\d+)/],
            ['billing', /with (\d+) billing rows?/],
        ];
        for (const [k, re] of stated) {
            const m = resetBody.match(re);
            if (m === null) {
                r.fails.push(`README step 40 does not state the ${k} count in the expected phrasing ${re}`);
            } else if (Number(m[1]) !== observedCounts[k]) {
                r.fails.push(`README step 40 states ${k} ${m[1]}, observed.json reset-demo shows ${observedCounts[k]}`);
            }
        }
    }

    // every HITL task id in the README must appear in observed.json
    for (const id of new Set(text(README).match(/HITL-\d+(?:-\d+)*/g) ?? [])) {
        if (!raw.includes(id)) {
            r.fails.push(`README names ${id}, which does not appear in observed.json`);
        }
    }
    return r;
}

/** The README column that prints each scenario's expectation must not claim to be the OmniSyn fixture. */
export function c15_expectation_column_label() {
    const r = res();
    const src = text(README);
    if (/\|\s*Expected \(fixture\)\s*\|/.test(src)) {
        r.fails.push('README still has a column labelled "Expected (fixture)"; ERR-25 and UNPRICED expectations are not the OmniSyn fixture');
    }
    if (!/\|\s*Expected \(walkthrough\)\s*\|/.test(src)) {
        r.fails.push('README has no column labelled "Expected (walkthrough)"');
    }
    return r;
}

// ---------------------------------------------------------------- dropdown recapture (plan walkthrough-dropdown-recapture)
const DEMO_SCENARIOS = join(REPO, 'interface', 'modules', 'custom_modules', 'oe-module-omnisyn', 'data', 'demo_scenarios.json');
const MANUAL_ALLOWED = new Set(['S41', 'replay-late-1']);

export function c16_dropdown_fill() {
    const r = res();
    const listed = new Set(json(DEMO_SCENARIOS).scenarios.map((s) => s.id));
    const stepIds = new Set(scenarioSteps().map((s) => s.id));
    const obs = observedRecords().observed;
    let nDropdown = 0;
    for (const o of obs) {
        if (o.filledBy === 'dropdown') {
            nDropdown++;
            if (o.dropdownFillMatches !== true) {
                r.fails.push(`${o.id}: filledBy dropdown but dropdownFillMatches is ${JSON.stringify(o.dropdownFillMatches)}`);
            }
            // a group K record has its own id (trail-...); its scenario is the scenario field or the id at the end of its slug
            const sid = o.group === 'K' ? (o.scenario ?? /-(s\d\d)$/.exec(o.slug ?? '')?.[1]?.toUpperCase())
                : o.group === 'L' ? (listed.has(o.scenario) ? o.scenario : [...listed].find((x) => x.toLowerCase() === String(o.scenario ?? o.id).replace(/^claim-/, '').toLowerCase()))
                    : o.id;
            if (!listed.has(sid)) {
                r.fails.push(`${o.id}: filledBy dropdown but the scenario ${sid} is not in demo_scenarios.json`);
            }
        } else if (o.filledBy === 'manual') {
            if (!MANUAL_ALLOWED.has(o.id) && listed.has(o.id)) {
                r.fails.push(`${o.id}: filledBy manual but the id is listed in demo_scenarios.json (only S41, replay-late-1 or an unlisted id may be manual)`);
            }
        } else if (o.filledBy !== undefined) {
            r.fails.push(`${o.id}: filledBy is ${JSON.stringify(o.filledBy)}, expected dropdown or manual`);
        }
        const hasBlank = (o.lines ?? []).some((l) => l.descriptionBlank === true);
        if (hasBlank && o.filledBy !== 'dropdown') {
            r.fails.push(`${o.id}: a line is marked descriptionBlank but the record is not filledBy dropdown`);
        }
    }
    // every listed id that has a step is dropdown-filled, except the allowed manual ones
    const byId = new Map(obs.map((o) => [o.id, o]));
    for (const id of listed) {
        if (!stepIds.has(id) || MANUAL_ALLOWED.has(id)) {
            continue;
        }
        const o = byId.get(id);
        if (!o) {
            r.fails.push(`${id}: listed in demo_scenarios.json and has a step, but there is no observed record`);
        } else if (o.filledBy !== 'dropdown') {
            r.fails.push(`${id}: listed in demo_scenarios.json and has a step, but filledBy is ${JSON.stringify(o.filledBy)}`);
        }
    }
    for (const id of MANUAL_ALLOWED) {
        const o = byId.get(id);
        if (o && o.filledBy !== 'manual') {
            r.fails.push(`${id}: expected filledBy manual, got ${JSON.stringify(o.filledBy)}`);
        }
    }
    if (nDropdown === 0) {
        r.fails.push('no record has filledBy dropdown');
    }
    r.notes.push(`${nDropdown} dropdown-filled records; ${listed.size} scenarios listed in demo_scenarios.json`);
    return r;
}

export function c17_dropdown_shots() {
    const r = res();
    const sc = json(join(CAPTURE, 'scenarios.json')).dropdownDemo;
    const ob = observedRecords().dropdownDemo ?? json(join(CAPTURE, 'observed.json')).dropdownDemo;
    if (!sc || !ob) {
        r.fails.push('scenarios.json or observed.json has no dropdownDemo');
        return r;
    }
    const src = text(README);
    const files = existsSync(DROPDOWN_SHOTS) ? readdirSync(DROPDOWN_SHOTS) : [];
    const obsById = new Map((ob.shots ?? []).map((x) => [x.id, x]));
    const known = new Set();
    for (const sh of sc.shots) {
        known.add(sh.file);
        const o = obsById.get(sh.id);
        if (!o) {
            r.fails.push(`${sh.id}: in scenarios.json dropdownDemo but not in observed.json dropdownDemo`);
            continue;
        }
        if (o.file !== sh.file) {
            r.fails.push(`${sh.id}: observed file ${o.file} != scenarios.json file ${sh.file}`);
        }
        const refs = src.split(`screenshots-dropdown/${sh.file}`).length - 1;
        if (o.captured === true) {
            const path = join(DROPDOWN_SHOTS, sh.file);
            if (!existsSync(path)) {
                r.fails.push(`${sh.id}: captured true but ${sh.file} does not exist`);
            } else {
                const info = pngInfo(path);
                if (!info || !info.ok) {
                    r.fails.push(`${sh.id}: ${sh.file} is not a valid PNG`);
                }
            }
            if (refs !== 1) {
                r.fails.push(`${sh.id}: captured true, README references ${sh.file} ${refs} times, expected 1`);
            }
        } else if (o.captured === false) {
            if (files.includes(sh.file)) {
                r.fails.push(`${sh.id}: captured false but ${sh.file} exists`);
            }
            if (refs !== 0) {
                r.fails.push(`${sh.id}: captured false but the README references ${sh.file}`);
            }
        } else {
            r.fails.push(`${sh.id}: captured is ${JSON.stringify(o.captured)}, expected true or false`);
        }
    }
    for (const f of files) {
        if (!known.has(f)) {
            r.fails.push(`screenshots-dropdown/${f} is not a file of any scenarios.json dropdownDemo shot`);
        }
    }
    for (const id of obsById.keys()) {
        if (!sc.shots.some((x) => x.id === id)) {
            r.fails.push(`${id}: in observed.json dropdownDemo but not in scenarios.json dropdownDemo`);
        }
    }
    // the second scenario replaces the first
    const d4 = obsById.get('D4');
    if (d4?.captured === true) {
        if (d4.replacedLineGone !== true) {
            r.fails.push('D4: replacedLineGone is not true');
        }
        if (d4.selectValueAfter !== '') {
            r.fails.push(`D4: select value after is ${JSON.stringify(d4.selectValueAfter)}, expected the placeholder`);
        }
        const before = new Set((d4.linesBefore ?? []).map((l) => l.code));
        const after = new Set((d4.linesAfter ?? []).filter((l) => !l.deleted).map((l) => l.code));
        for (const c of before) {
            if (after.has(c)) {
                r.fails.push(`D4: line ${c} of the replaced scenario is still on the page`);
            }
        }
    }
    r.notes.push(`${sc.shots.length} dropdown shots in scenarios.json, ${files.length} files`);
    return r;
}

export function c18_bootstrap_styling() {
    const r = res();
    const st = json(join(CAPTURE, 'observed.json')).styling;
    if (!st) {
        r.fails.push('observed.json has no styling');
        return r;
    }
    const has = (classes, c) => String(classes ?? '').split(/\s+/).includes(c);
    if (!has(st.toolbar?.checkButton?.classes, 'btn') || st.toolbar?.checkButtonHasBtnClass !== true) {
        r.fails.push(`Check button classes "${st.toolbar?.checkButton?.classes}" lack btn`);
    }
    if (!has(st.toolbar?.demoSelect?.classes, 'form-control') || st.toolbar?.demoSelectHasFormControlClass !== true) {
        r.fails.push(`dropdown classes "${st.toolbar?.demoSelect?.classes}" lack form-control`);
    }
    // The status badge of the current panel is a pill: class omnisyn-pill plus omnisyn-pill--<STATUS> (result_panel.html.twig, omnisyn.css).
    const twig = text(join(MODULE, 'templates', 'omnisyn', 'result_panel.html.twig'));
    const css = text(join(MODULE, 'public', 'css', 'omnisyn.css'));
    if (!/class="omnisyn-pill omnisyn-pill--\{\{ view\.status\|attr \}\}"/.test(twig)) {
        r.fails.push('result_panel.html.twig does not render the status as class="omnisyn-pill omnisyn-pill--{{ view.status|attr }}"');
    }
    const statusClasses = ['CLEARED', 'ADVISORY', 'BLOCKED', 'REFERRED', 'STATUTORY_OVERRIDE', 'UNPRICED'];
    for (const status of statusClasses) {
        if (!new RegExp(`^\\.omnisyn-pill--${status} \\{`, 'm').test(css)) {
            r.fails.push(`omnisyn.css has no .omnisyn-pill--${status} rule`);
        }
    }
    if (!/^\.omnisyn-pill \{/m.test(css)) {
        r.fails.push('omnisyn.css has no .omnisyn-pill rule');
    }
    // The "not checked" state of a skipped check is a Bootstrap badge, not a pill (badge.html.twig, omnisyn-fee-sheet.js renderNotChecked).
    const badgeTwig = text(join(MODULE, 'templates', 'omnisyn', 'badge.html.twig'));
    const feeJs = text(join(MODULE, 'public', 'js', 'omnisyn-fee-sheet.js'));
    if (!/state == 'skipped' %\}\s*<span class="badge badge-warning">\{\{ 'OmniSyn: not checked'\|xlt \}\}<\/span>/.test(badgeTwig)) {
        r.fails.push(`badge.html.twig no longer renders the skipped state as <span class="badge badge-warning">OmniSyn: not checked</span>`);
    }
    if (!/label\.className = 'badge badge-warning';/.test(feeJs) || !/NOT_CHECKED_TEXT = 'OmniSyn: not checked'/.test(feeJs)) {
        r.fails.push('omnisyn-fee-sheet.js no longer renders the not-checked state as a "badge badge-warning" with the text "OmniSyn: not checked"');
    }
    const bClasses = String(st.badge?.classes ?? '');
    if (st.badge?.text === 'OmniSyn: not checked') {
        // the recorded badge is the not-checked state: a warning badge, and the step it was read on is a skipped one
        if (!has(bClasses, 'badge') || !has(bClasses, 'badge-warning') || st.badge?.hasBadgeClass !== true || st.badge?.hasPillClass !== false) {
            r.fails.push(`not-checked badge classes "${bClasses}" are not "badge badge-warning" (hasBadgeClass ${st.badge?.hasBadgeClass}, hasPillClass ${st.badge?.hasPillClass})`);
        }
        const shown = observedRecords().observed.find((o) => o.id === st.badge?.step);
        if (!shown || shown.observedStatus !== 'skipped') {
            r.fails.push(`styling badge is the not-checked state but observed.json step ${st.badge?.step} says ${shown?.observedStatus}`);
        }
    } else {
        if (!has(bClasses, 'omnisyn-pill') || st.badge?.hasPillClass !== true) {
            r.fails.push(`badge classes "${bClasses}" lack omnisyn-pill`);
        }
        const wantClass = `omnisyn-pill--${st.badge?.text}`;
        if (!statusClasses.includes(String(st.badge?.text)) || !has(bClasses, wantClass)) {
            r.fails.push(`badge classes "${bClasses}" lack ${wantClass} for its text "${st.badge?.text}"`);
        }
        const shown = observedRecords().observed.find((o) => o.id === st.badge?.step);
        if (shown && shown.observedStatus !== st.badge?.text) {
            r.fails.push(`styling badge says ${st.badge?.text}, observed.json step ${st.badge?.step} says ${shown.observedStatus}`);
        }
    }
    // step 37 (skipped) shows the not-checked badge text on its panel
    const late = observedRecords().observed.find((o) => o.id === 'replay-late-1');
    if (late && !/^OmniSyn: not checked\b/.test(String(late.observedText ?? ''))) {
        r.fails.push(`replay-late-1 observedText does not start with "OmniSyn: not checked": "${String(late.observedText).slice(0, 60)}"`);
    }
    for (const status of new Set(observedRecords().observed.map((o) => o.observedStatus).filter((x) => typeof x === 'string' && x === x.toUpperCase()))) {
        if (!statusClasses.includes(status)) {
            r.fails.push(`observed status ${status} has no .omnisyn-pill--${status} class in the check list`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- round 2 (plan walkthrough-dropdown-recapture, section 7)
/** D5 busy shot: recorded as inside the viewport, tall enough, and not the top-of-page default (D1). */
export function c19_d5_busy_shot() {
    const r = res();
    const ob = observedRecords().dropdownDemo;
    const shots = new Map((ob?.shots ?? []).map((x) => [x.id, x]));
    const d1 = shots.get('D1');
    const d5 = shots.get('D5');
    const src = text(README);
    if (!d1 || !d5) {
        r.fails.push('observed.json dropdownDemo has no D1 or no D5 record');
        return r;
    }
    const captured = d5.captured === true || d5.busyShot === true || ob.busyShot === true;
    if (!captured) {
        // not captured: the README must say why, and the record must carry a reason
        const reason = d5.reason ?? d5.skipReason ?? d5.notCapturedReason ?? ob.busyShotReason;
        if (typeof reason !== 'string' || reason.trim() === '') {
            r.fails.push('D5 not captured and observed.json records no reason (reason/skipReason)');
        }
        if (!/\b(busy|D5)\b[^\n.]{0,200}\b(not captured|left out|could not|was not|not photograph)/i.test(src)) {
            r.fails.push('D5 not captured and the README does not state the reason');
        }
        r.notes.push('D5 busy shot not captured; reason checked only');
        return r;
    }
    if (d5.captured !== true || (d5.busyShot !== undefined && d5.busyShot !== true)) {
        r.fails.push(`D5: captured ${JSON.stringify(d5.captured)}, busyShot ${JSON.stringify(d5.busyShot)}; both must be true for a busy shot`);
    }
    if (d5.busyTextInViewport !== true) {
        r.fails.push(`D5: busyTextInViewport is ${JSON.stringify(d5.busyTextInViewport)}, expected true`);
    }
    if (typeof d5.busyText !== 'string' || d5.busyText.trim() === '') {
        r.fails.push('D5: no busyText recorded');
    }
    const f1 = join(DROPDOWN_SHOTS, d1.file);
    const f5 = join(DROPDOWN_SHOTS, d5.file);
    if (!existsSync(f1) || !existsSync(f5)) {
        r.fails.push(`D1 or D5 file missing (${d1.file}, ${d5.file})`);
        return r;
    }
    const i1 = pngInfo(f1);
    const i5 = pngInfo(f5);
    if (!i1.ok || !i5.ok) {
        r.fails.push(`D1 or D5 is not a valid PNG (${i1.why ?? 'ok'}, ${i5.why ?? 'ok'})`);
        return r;
    }
    if (i5.height < i1.height) {
        r.fails.push(`D5 height ${i5.height} is below D1 height ${i1.height}: D5 may be the top-of-page default`);
    }
    if (readFileSync(f1).equals(readFileSync(f5))) {
        r.fails.push('D5 bytes equal D1 bytes');
    }
    r.notes.push(`D1 ${i1.width}x${i1.height}, D5 ${i5.width}x${i5.height}`);
    return r;
}

/** New steps (after step 40): dropdown-filled unless manual; reportOnly rows carry no expectation; others match it. */
export function c20_new_steps_expectations() {
    const r = res();
    const scen = scenarioSteps();
    const obs = new Map(observedRecords().observed.map((o) => [o.id, o]));
    const readme = text(README);
    const handIds = new Set(MANUAL_ALLOWED);
    for (const line of readme.split('\n')) {
        if (/filled by hand|manual/i.test(line)) {
            for (const m of line.matchAll(/\b(S\d\d|ERR-\d\d|replay-late-\d)\b/g)) {
                handIds.add(m[1]);
            }
        }
    }
    const st = steps();
    const notes = section(/^## Divergence notes/);
    let nNew = 0;
    for (const s of scen.slice(ORIGINAL_STEPS)) {
        nNew++;
        const o = obs.get(s.id);
        if (!o) {
            r.fails.push(`step ${s.n} (${s.id}): no observed record`);
            continue;
        }
        if (s.kind === 'fee' && o.filledBy !== 'dropdown' && !handIds.has(s.id)) {
            r.fails.push(`step ${s.n} (${s.id}): filledBy is ${JSON.stringify(o.filledBy)}; expected dropdown (or a manual step named in the README)`);
        }
        const body = st.find((x) => x.n === s.n)?.body ?? '';
        // expected error codes equal the observed ones, or the README names the step as a fixture gap
        if (s.kind === 'fee' && s.expected && !s.reportOnly) {
            const want = [...(s.expected.errors ?? [])].sort().join();
            const got = [...(o.observedErrors ?? [])].sort().join();
            if (want !== got) {
                const gap = /(?:fixture|evidence)[^\n]{0,120}\b(?:lists? no|no)\b[^\n]{0,40}code/i.test(body + notes)
                    && (o.observedErrors ?? []).every((c) => (body + notes).includes(c))
                    && (body + notes).includes(s.id);
                if (!gap) {
                    r.fails.push(`step ${s.n} (${s.id}): expected error codes [${want}] != observed [${got}] and the README names no fixture gap`);
                }
            }
        }
        if (['S21', 'S28'].includes(s.id) && (s.expected?.errors ?? []).join() !== 'ERR-17') {
            r.fails.push(`${s.id}: expected error codes are [${s.expected?.errors}], must be [ERR-17]`);
        }
        if (s.reportOnly === true) {
            if (s.expected !== null) {
                r.fails.push(`step ${s.n} (${s.id}): reportOnly but expected is ${JSON.stringify(s.expected)}, must be null`);
            }
            if (!/no (?:recorded )?expectation(?: was recorded)?/i.test(body)) {
                r.fails.push(`step ${s.n} (${s.id}): reportOnly but its README section does not say no expectation was recorded`);
            }
        } else if (s.expected !== null && s.expected !== undefined) {
            if (o.matchesExpectation !== true) {
                const named = notes.split('\n').some((l) => l.includes(s.id) && l.includes(String(o.observedStatus)));
                if (!named) {
                    r.fails.push(`step ${s.n} (${s.id}): matchesExpectation is ${JSON.stringify(o.matchesExpectation)} and the divergence notes do not name ${s.id} with observed ${o.observedStatus}`);
                }
            }
        } else if (s.kind === 'fee') {
            r.fails.push(`step ${s.n} (${s.id}): fee step with no expected and no reportOnly: true`);
        }
    }
    r.notes.push(`${nNew} steps after step ${ORIGINAL_STEPS} checked`);
    return r;
}

export const CHECKS = [
    ['1', 'checks.mjs:c1_links', c1_links],
    ['2', 'checks.mjs:c2_steps_and_screenshots', c2_steps_and_screenshots],
    ['3', 'checks.mjs:c3_systems_no_screen_1_or_8', c3_systems_no_screen_1_or_8],
    ['4', 'checks.mjs:c4_coverage', c4_coverage],
    ['5', 'checks.mjs:c5_observed_vs_readme', c5_observed_vs_readme],
    ['6, 7', 'checks.mjs:c6_c7_code_descriptions_and_payload', c6_c7_code_descriptions_and_payload],
    ['8', 'checks.mjs:c8_backoffice_records', c8_backoffice_records],
    ['9', 'checks.mjs:c9_secrets', c9_secrets],
    ['10', 'checks.mjs:c10_fresh_volume_text', c10_fresh_volume_text],
    ['11 (static)', 'checks.mjs:c11_capture_script_static', c11_capture_script_static],
    ['12', 'checks.mjs:c12_license_spelling_scope', c12_license_spelling_scope],
    ['div 1-4, 6-13', 'checks.mjs:c13_divergences_closed', c13_divergences_closed],
    ['div review 2', 'checks.mjs:c14_outbox_audit_prose_backed', c14_outbox_audit_prose_backed],
    ['div review 3', 'checks.mjs:c15_expectation_column_label', c15_expectation_column_label],
    ['dropdown 7', 'checks.mjs:c16_dropdown_fill', c16_dropdown_fill],
    ['dropdown 5, 8', 'checks.mjs:c17_dropdown_shots', c17_dropdown_shots],
    ['dropdown 9', 'checks.mjs:c18_bootstrap_styling', c18_bootstrap_styling],
    ['round 2: 17-21', 'checks.mjs:c19_d5_busy_shot', c19_d5_busy_shot],
    ['round 2: 19-20', 'checks.mjs:c20_new_steps_expectations', c20_new_steps_expectations],
    ...K_CHECKS,
];

void basename;
