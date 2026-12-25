/**
 * Acceptance checks of the clean-database walkthrough (docs/work/omnisyn-walkthrough-clean-db/plan.md, section 5 (a), criteria 1 to 15).
 * They read scenarios.json, observed.json, the README and the capture scripts as data and are derived from the plan's rules, not from
 * what the capture code happens to say. Checks labelled "(post-run)" read files that a live run alone on an OmniSyn stack started with
 * SEED_DEMO_HISTORY=off produces (observed.json, screenshots-start/, the generated README blocks, the PDF): they are expected to fail
 * until the orchestrator commits that run, like the "(live)" checks of checks-l.mjs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { readdirSync, existsSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { join } from 'node:path';
import process from 'node:process';
import {
    README, CAPTURE, MODULE, START_SHOTS, REPO, text, json, steps, scenarioSteps, observedRecords, pngInfo,
} from './lib.mjs';

/** The commit the branch forked from; scenarios.json at this commit is the reference for criterion 4. */
const BASE_COMMIT = '2a2236464441d89603036b552120f8e5dd1edb52';
const OLD_OMNISYN_COMMIT = 'e078e7f63bdb23b589c176e2ffd7ad87f6b16bd5';
const SCENARIOS_REL = 'docs/omnisyn/walkthrough/capture/scenarios.json';

/**
 * Criterion 2. Source: tmp/clean-db-run/cap-L.log lines 16, 22, 23, 41, 46, 50 (live run on an OmniSyn database with
 * SEED_DEMO_HISTORY=off, OmniSyn commit 7f5de8eb71f3f8770f66480a77d165c64b015fc0): the six claims routed REFERRED by status or
 * limit, not by the demo history. Second approvals: declines always, approvals above the limit as observed on that run.
 */
const REFERRED_IDS = ['ERR-25', 'S23', 'S30', 'S38', 'S39', 'S45'];
const SECOND_APPROVAL_IDS = ['ERR-25', 'S23', 'S30', 'S38', 'S39'];
const DECISIONS = ['APPROVED', 'DECLINED', 'HELD'];

const START_MESSAGES = {
    claims: 'No claims have been checked yet.',
    queue: 'Nothing is waiting on a person.',
    elogRequests: 'No request is waiting for the payer.',
    elogEpisodes: 'No episode has an e-LOG yet.',
};

function res() {
    return { fails: [], notes: [] };
}

function scenariosFile() {
    return json(join(CAPTURE, 'scenarios.json'));
}

function feeRows() {
    return scenarioSteps().filter((s) => s.kind === 'fee');
}

function observedBy(step) {
    return observedRecords().observed.find((o) => o.step === step);
}

function observedById(id) {
    return observedRecords().observed.find((o) => o.id === id);
}

function git(args) {
    try {
        return execFileSync('git', args, { encoding: 'utf8', cwd: REPO, maxBuffer: 64 * 1024 * 1024, stdio: ['ignore', 'pipe', 'pipe'] });
    } catch {
        return null;
    }
}

/** Text of a README block between `<!-- BEGIN name -->` and `<!-- END name -->`, or null. */
function block(name) {
    const m = new RegExp(`<!-- BEGIN ${name} -->([\\s\\S]*?)<!-- END ${name} -->`).exec(text(README));
    return m ? m[1] : null;
}

/** Lines of the README from the heading matching re up to the next heading of the same or a higher level. */
function readmeSection(re) {
    const lines = text(README).split('\n');
    // Heading lines are the ones outside fenced code blocks: a "# comment" inside a fence is not a heading.
    const isHeading = [];
    let inFence = false;
    for (const l of lines) {
        if (/^\s*(```|~~~)/.test(l)) {
            inFence = !inFence;
            isHeading.push(false);
            continue;
        }
        isHeading.push(!inFence && /^#{1,6} /.test(l));
    }
    const start = lines.findIndex((l, i) => isHeading[i] && re.test(l));
    if (start === -1) {
        return null;
    }
    const level = /^(#+) /.exec(lines[start])[1].length;
    const out = [];
    for (let i = start + 1; i < lines.length; i++) {
        if (isHeading[i] && /^(#+) /.exec(lines[i])[1].length <= level) {
            break;
        }
        out.push(lines[i]);
    }
    return out.join('\n');
}

function sentencesOf(src) {
    return src.split(/\n\s*\n/).flatMap((para) => para.replace(/\n/g, ' ').split(/(?<=[.!?])\s+(?=[A-Z`])/));
}

// ---------------------------------------------------------------- criterion 1
export function cd1_s35_s40_straight_through() {
    const r = res();
    const rows = feeRows();
    for (const [id, accident] of [['S35', 'WICA-P06-WRIST'], ['S40', 'WICA-P06-LATE']]) {
        const f = rows.find((x) => x.id === id);
        if (!f) {
            r.fails.push(`${id}: no fee row in scenarios.json`);
            continue;
        }
        const lc = f.lifecycle ?? {};
        if (lc.route !== 'STRAIGHT_THROUGH') {
            r.fails.push(`${id}: lifecycle.route is ${JSON.stringify(lc.route)}, expected "STRAIGHT_THROUGH"`);
        }
        if (lc.finalise !== true) {
            r.fails.push(`${id}: lifecycle.finalise is ${JSON.stringify(lc.finalise)}, expected true`);
        }
        if (lc.endState !== 'SETTLEMENT_INSTRUCTED') {
            r.fails.push(`${id}: lifecycle.endState is ${JSON.stringify(lc.endState)}, expected "SETTLEMENT_INSTRUCTED"`);
        }
        if ('claimDecision' in f) {
            r.fails.push(`${id}: the row still has a claimDecision ${JSON.stringify(f.claimDecision)}`);
        }
        if ('secondApproval' in f) {
            r.fails.push(`${id}: the row still has a secondApproval`);
        }
        if ('secondApprovalExpected' in lc) {
            r.fails.push(`${id}: lifecycle.secondApprovalExpected is still present (${JSON.stringify(lc.secondApprovalExpected)})`);
        }
        const basis = String(lc.basis ?? '');
        if (!basis.startsWith('rule-based')) {
            r.fails.push(`${id}: lifecycle.basis does not start with "rule-based": ${JSON.stringify(basis.slice(0, 60))}`);
        }
        if (!basis.includes(accident)) {
            r.fails.push(`${id}: lifecycle.basis does not name the accident ${accident}`);
        }
        if (!/no demo history/i.test(basis)) {
            r.fails.push(`${id}: lifecycle.basis does not say the first live run had no demo history`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 2
export function cd2_referred_set_and_decisions() {
    const r = res();
    const rows = feeRows();
    const referred = rows.filter((f) => f.lifecycle?.route === 'REFERRED').map((f) => f.id).sort();
    const want = [...REFERRED_IDS].sort();
    if (JSON.stringify(referred) !== JSON.stringify(want)) {
        r.fails.push(`rows with route REFERRED are ${referred.join(', ')}, expected ${want.join(', ')} (cap-L.log lines 16, 22, 23, 41, 46, 50, OmniSyn 7f5de8eb)`);
    }
    for (const f of rows) {
        const isReferred = f.lifecycle?.route === 'REFERRED';
        const decided = f.claimDecision !== undefined && f.claimDecision !== null;
        if (decided !== isReferred) {
            r.fails.push(`${f.id}: claimDecision is ${decided ? 'present' : 'absent'}, route is ${JSON.stringify(f.lifecycle?.route)} (a decision exactly when REFERRED)`);
        }
        if (decided && !DECISIONS.includes(f.claimDecision.decision)) {
            r.fails.push(`${f.id}: claimDecision.decision is ${JSON.stringify(f.claimDecision.decision)}, expected one of ${DECISIONS.join(', ')}`);
        }
        const hasSecond = f.secondApproval !== undefined && f.secondApproval !== null;
        const wantSecond = SECOND_APPROVAL_IDS.includes(f.id);
        if (hasSecond !== wantSecond) {
            r.fails.push(`${f.id}: secondApproval is ${hasSecond ? 'present' : 'absent'}, expected ${wantSecond ? 'present' : 'absent'}`);
        }
        if (decided && f.claimDecision.decision === 'DECLINED' && !hasSecond) {
            r.fails.push(`${f.id}: a DECLINED claim needs a second approval`);
        }
        if (decided && f.claimDecision.decision === 'HELD' && hasSecond) {
            r.fails.push(`${f.id}: a HELD claim has no second approval`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 3
export function cd3_claimview_titles() {
    const r = res();
    const all = scenarioSteps();
    const route = new Map(all.filter((s) => s.kind === 'fee').map((f) => [f.id, f.lifecycle?.route]));
    let n = 0;
    for (const s of all.filter((x) => x.kind === 'claimview')) {
        n++;
        const mentions = /referred/i.test(s.title);
        const isReferred = route.get(s.scenario) === 'REFERRED';
        if (mentions !== isReferred) {
            r.fails.push(`step ${s.n} (${s.id}): title ${JSON.stringify(s.title)} ${mentions ? 'says' : 'does not say'} "referred", route of ${s.scenario} is ${JSON.stringify(route.get(s.scenario))}`);
        }
    }
    if (n === 0) {
        r.fails.push('no claimview step in scenarios.json');
    }
    return r;
}

// ---------------------------------------------------------------- criterion 4
export function cd4_ids_and_expected_unchanged() {
    const r = res();
    const raw = git(['show', `${BASE_COMMIT}:${SCENARIOS_REL}`]);
    if (raw === null) {
        r.fails.push(`git cannot read ${BASE_COMMIT}:${SCENARIOS_REL}: the base is not verified (run on a host with the repository's git history)`);
        return r;
    }
    const base = JSON.parse(raw).steps;
    const now = scenariosFile().steps;
    if (base.length !== now.length) {
        r.fails.push(`scenarios.json has ${now.length} steps, the base has ${base.length}`);
    }
    const baseIds = base.map((s) => s.id);
    const nowIds = now.map((s) => s.id);
    if (JSON.stringify(baseIds) !== JSON.stringify(nowIds)) {
        const i = baseIds.findIndex((id, k) => id !== nowIds[k]);
        r.fails.push(`step ids or their order differ from the base, first difference at position ${i + 1}: base ${baseIds[i]}, now ${nowIds[i]}`);
    }
    const baseFee = new Map(base.filter((s) => s.kind === 'fee').map((s) => [s.id, JSON.stringify(s.expected)]));
    let checked = 0;
    for (const s of now.filter((x) => x.kind === 'fee')) {
        checked++;
        if (baseFee.get(s.id) !== JSON.stringify(s.expected)) {
            r.fails.push(`${s.id}: expected block differs from the base: now ${JSON.stringify(s.expected)}, base ${baseFee.get(s.id)}`);
        }
    }
    if (checked !== baseFee.size) {
        r.fails.push(`${checked} fee rows now, ${baseFee.size} at the base`);
    }
    r.notes.push(`${now.length} steps and ${checked} expected blocks compared with ${BASE_COMMIT.slice(0, 10)}`);
    return r;
}

// ---------------------------------------------------------------- criterion 5
export function cd5_start_state_shots_declared() {
    const r = res();
    const ss = scenariosFile().startState;
    if (ss === undefined || ss === null || !Array.isArray(ss.shots)) {
        r.fails.push('scenarios.json has no top-level startState with a shots array');
        return r;
    }
    if (ss.shots.length !== 3) {
        r.fails.push(`startState.shots has ${ss.shots.length} entries, expected exactly 3`);
    }
    const screens = ss.shots.map((s) => s.screen).sort();
    if (JSON.stringify(screens) !== JSON.stringify([4, 6, 7])) {
        r.fails.push(`startState.shots screens are ${JSON.stringify(screens)}, expected exactly one shot each for 4, 6 and 7`);
    }
    const files = ss.shots.map((s) => s.file);
    if (new Set(files).size !== files.length) {
        r.fails.push(`startState.shots file names are not unique: ${files.join(', ')}`);
    }
    for (const f of files) {
        if (typeof f !== 'string' || !f.endsWith('.png')) {
            r.fails.push(`startState.shots file ${JSON.stringify(f)} does not end in .png`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 6
const OLD_WORDING = [
    /seeded (demo )?tasks?/i,
    /seeded siblings?/i,
    /older seeded/i,
    /demo seed (holds|adds|wrote)/i,
    /e-LOG history seeded/i,
    /seeded on the OmniSyn side/i,
    /database seeded with synthetic history/i,
    /\b33 (claims|decisions|of them)\b/,
    /\b12\s+Approve/,
];

export function cd6_no_old_history_wording() {
    const r = res();
    const files = [
        join(CAPTURE, 'readme-text.json'),
        join(CAPTURE, 'render-readme.mjs'),
        join(CAPTURE, 'scenarios.json'),
        README,
        join(MODULE, 'README.md'),
        join(MODULE, 'docs', 'CLERK_PARITY.md'),
    ];
    for (const f of files) {
        if (!existsSync(f)) {
            r.fails.push(`${f} does not exist`);
            continue;
        }
        const lines = text(f).split('\n');
        lines.forEach((line, i) => {
            for (const re of OLD_WORDING) {
                const m = re.exec(line);
                if (m) {
                    r.fails.push(`${f.slice(REPO.length + 1)}:${i + 1} matches ${re}: ${JSON.stringify(m[0])}`);
                }
            }
        });
    }
    return r;
}

// ---------------------------------------------------------------- criterion 7
export function cd7_readme_recipe() {
    const r = res();
    const VAR = 'SEED_DEMO_HISTORY=off';
    const fresh = readmeSection(/Fresh start with a local OmniSyn stack/);
    if (fresh === null) {
        r.fails.push('README has no heading "Fresh start with a local OmniSyn stack"');
    } else {
        const code = [...fresh.matchAll(/```[^\n]*\n([\s\S]*?)```/g)].map((m) => m[1]).join('\n');
        if (!code.includes(VAR)) {
            r.fails.push(`the code block of "Fresh start with a local OmniSyn stack" does not contain ${VAR}`);
        }
    }
    const why = readmeSection(/Why a fresh volume for every full run/);
    if (why === null) {
        r.fails.push('README has no heading "Why a fresh volume for every full run"');
    } else if (!why.includes(VAR)) {
        r.fails.push(`"Why a fresh volume for every full run" does not contain ${VAR}`);
    }
    const which = readmeSection(/Which OmniSyn API to point at/);
    const opt2 = which === null ? null : /^2\. \*\*[\s\S]*?(?=^3\. |\n#{1,6} |$(?![\s\S]))/m.exec(which)?.[0] ?? null;
    if (opt2 === null) {
        r.fails.push('README "Which OmniSyn API to point at" has no option 2');
    } else if (!opt2.includes(VAR)) {
        r.fails.push(`option 2 of "Which OmniSyn API to point at" does not contain ${VAR}`);
    }
    const sentences = sentencesOf(text(README));
    const both = sentences.filter((s) => s.includes('OMNISYN_SEED_DEMO') && s.includes('SEED_DEMO_HISTORY'));
    if (!both.some((s) => /OpenEMR/.test(s) && /OmniSyn side|OmniSyn's|OmniSyn database|OmniSyn stack|OmniSyn API/.test(s))) {
        r.fails.push('no sentence names OMNISYN_SEED_DEMO and SEED_DEMO_HISTORY together with the side (OpenEMR / OmniSyn) each belongs to');
    }
    if (!sentences.some((s) => /Demo reset/.test(s) && /\b(never|not|must not|do not|don't)\b/i.test(s) && /OmniSyn/.test(s))) {
        r.fails.push('no sentence warns against pressing OmniSyn\'s "Demo reset"');
    }
    if (!sentences.some((s) => /SEED_DEMO_HISTORY/.test(s) && /\bwithout\b/i.test(s) && /\bup\b/.test(s))) {
        r.fails.push('no sentence warns against a compose `up` without SEED_DEMO_HISTORY=off');
    }
    return r;
}

// ---------------------------------------------------------------- criterion 8
export function cd8_commit_and_date() {
    const r = res();
    const prov = scenariosFile().lifecycleProvenance ?? {};
    const commit = prov.omnisynCommit;
    if (!/^[0-9a-f]{40}$/.test(String(commit))) {
        r.fails.push(`lifecycleProvenance.omnisynCommit is ${JSON.stringify(commit)}, expected 40 hex characters`);
    }
    if (commit === OLD_OMNISYN_COMMIT) {
        r.fails.push(`lifecycleProvenance.omnisynCommit is still the old commit ${OLD_OMNISYN_COMMIT}`);
    }
    const src = text(README);
    const hashes = new Set(src.match(/\b[0-9a-f]{40}\b/g) ?? []);
    if (!hashes.has(commit)) {
        r.fails.push(`the README does not name the commit of lifecycleProvenance (${commit})`);
    }
    if (hashes.has(OLD_OMNISYN_COMMIT)) {
        r.fails.push(`the README still names the old OmniSyn commit ${OLD_OMNISYN_COMMIT}`);
    }
    const obs = observedRecords();
    const dates = new Set([obs.captured_on, ...obs.observed.map((o) => o.capturedOn)].filter((d) => typeof d === 'string'));
    for (const name of ['capture-date', 'capture-date-2']) {
        const b = block(name);
        if (b === null) {
            r.fails.push(`README has no ${name} block`);
        } else if (!dates.has(b.trim())) {
            r.fails.push(`README ${name} is ${JSON.stringify(b.trim())}, not among the capture dates of observed.json (${[...dates].join(', ')})`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 9
export function cd9_capture_cli() {
    const r = res();
    const env = { ...process.env };
    for (const k of Object.keys(env)) {
        if (/^OMNISYN_|^OPENEMR_|^CAPTURE_/.test(k)) {
            delete env[k];
        }
    }
    const run = (args, extra = {}) => {
        try {
            const out = execFileSync(process.execPath, [join(CAPTURE, 'capture.mjs'), ...args], { encoding: 'utf8', cwd: CAPTURE, env: { ...env, ...extra }, stdio: ['ignore', 'pipe', 'pipe'] });
            return { code: 0, out };
        } catch (e) {
            return { code: e.status ?? 1, out: `${e.stdout ?? ''}${e.stderr ?? ''}` };
        }
    };
    const check = run(['--check']);
    if (check.code !== 0) {
        r.fails.push(`capture.mjs --check exits ${check.code}: ${check.out.trim().split('\n').slice(0, 3).join(' | ')}`);
    }
    // the base URL is set so that the group list is validated before any run starts (it is never contacted)
    const bad = run(['--group', 'Z'], { OPENEMR_BASE_URL: 'http://localhost:1' });
    if (bad.code === 0) {
        r.fails.push('capture.mjs --group Z exits 0, expected non-zero');
    }
    const list = /Groups are ([A-Z, ]+)\./.exec(bad.out)?.[1];
    if (list === undefined) {
        r.fails.push(`capture.mjs --group Z: no "Groups are ..." list in the output: ${bad.out.trim().split('\n')[0]}`);
    } else {
        const groups = list.split(',').map((g) => g.trim());
        if (!groups.includes('S')) {
            r.fails.push(`the valid groups ${groups.join(', ')} do not include S`);
        } else if (groups.indexOf('S') > groups.indexOf('H')) {
            r.fails.push(`group S is not listed before H: ${groups.join(', ')}`);
        }
    }
    if (!/\bS\b[^\n]{0,24}start state/i.test(bad.out)) {
        r.fails.push('the usage text does not describe group S as the start state');
    }
    return r;
}

// ---------------------------------------------------------------- criterion 10
export function cd10_start_state_markers() {
    const r = res();
    const src = text(README);
    const begin = src.split('<!-- BEGIN start-state -->').length - 1;
    const end = src.split('<!-- END start-state -->').length - 1;
    if (begin !== 1 || end !== 1) {
        r.fails.push(`README has ${begin} BEGIN and ${end} END start-state markers, expected one each`);
        return r;
    }
    const at = src.indexOf('<!-- BEGIN start-state -->');
    const endAt = src.indexOf('<!-- END start-state -->');
    const setup = src.search(/^## A\. Setup/m);
    if (setup === -1) {
        r.fails.push('README has no "## A. Setup" heading');
    } else if (!(at < endAt && endAt < setup)) {
        r.fails.push('the start-state markers are not placed before "## A. Setup"');
    }
    return r;
}

function runNode(script, args) {
    try {
        const out = execFileSync(process.execPath, [join(CAPTURE, script), ...args], { encoding: 'utf8', cwd: CAPTURE, stdio: ['ignore', 'pipe', 'pipe'] });
        return { code: 0, out };
    } catch (e) {
        return { code: e.status ?? 1, out: `${e.stdout ?? ''}${e.stderr ?? ''}` };
    }
}

export function cd10_render_and_pdf_check_post_run() {
    const r = res();
    for (const script of ['render-readme.mjs', 'make-pdf.mjs']) {
        const x = runNode(script, ['--check']);
        if (x.code !== 0) {
            r.fails.push(`(post-run) ${script} --check exits ${x.code}: ${x.out.trim().split('\n')[0].slice(0, 300)}`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 12 (post-run)
export function cd12_start_state_files_and_record_post_run() {
    const r = res();
    const shots = scenariosFile().startState?.shots ?? [];
    const want = shots.map((s) => s.file).sort();
    const have = existsSync(START_SHOTS) ? readdirSync(START_SHOTS).sort() : [];
    if (JSON.stringify(have) !== JSON.stringify(want)) {
        r.fails.push(`(post-run) screenshots-start/ holds [${have.join(', ')}], startState.shots names [${want.join(', ')}]`);
    }
    const src = text(README);
    for (const f of want) {
        if (existsSync(join(START_SHOTS, f))) {
            const info = pngInfo(join(START_SHOTS, f));
            if (!info.ok) {
                r.fails.push(`(post-run) screenshots-start/${f} is not a valid PNG: ${info.why}`);
            }
        }
        const n = src.split(`](screenshots-start/${f})`).length - 1;
        if (n !== 1) {
            r.fails.push(`(post-run) the README references screenshots-start/${f} ${n} times, expected once`);
        }
    }
    const rec = observedRecords().startState;
    if (rec === undefined || rec === null) {
        r.fails.push('(post-run) observed.json has no startState');
        return r;
    }
    const eq = (label, got, expected) => {
        if (JSON.stringify(got) !== JSON.stringify(expected)) {
            r.fails.push(`(post-run) startState.${label} is ${JSON.stringify(got)}, expected ${JSON.stringify(expected)}`);
        }
    };
    eq('claims.rows', rec.claims?.rows, 0);
    eq('queue.pendingTasks', rec.queue?.pendingTasks, 0);
    eq('queue.pendingDecisionsTile', rec.queue?.pendingDecisionsTile, '0');
    eq('queue.decidedTile', rec.queue?.decidedTile, '0');
    eq('elog.pendingRequests', rec.elog?.pendingRequests, '0');
    eq('elog.episodeRows', rec.elog?.episodeRows, 0);
    eq('claims.emptyMessage', rec.claims?.emptyMessage, START_MESSAGES.claims);
    eq('queue.emptyMessage', rec.queue?.emptyMessage, START_MESSAGES.queue);
    const elogMessages = JSON.stringify(rec.elog?.emptyMessages ?? null);
    for (const m of [START_MESSAGES.elogRequests, START_MESSAGES.elogEpisodes]) {
        if (!elogMessages.includes(JSON.stringify(m).slice(1, -1))) {
            r.fails.push(`(post-run) startState.elog.emptyMessages ${elogMessages} lacks ${JSON.stringify(m)}`);
        }
    }
    eq('shots (ids and files, as declared in scenarios.json)', (rec.shots ?? []).map((s) => [s.id, s.file]), shots.map((s) => [s.id, s.file]));
    return r;
}

// ---------------------------------------------------------------- criterion 13 (post-run)
export function cd13_observed_records_post_run() {
    const r = res();
    const obs = observedRecords();
    if (/seededSiblings/.test(JSON.stringify(obs.observed))) {
        r.fails.push('(post-run) observed.json still carries a seededSiblings* field');
    }
    const o34 = observedBy('34');
    if (!o34) {
        r.fails.push('(post-run) no record of step 34');
    } else {
        if (o34.pendingRequests !== '0') {
            r.fails.push(`(post-run) step 34 pendingRequests is ${JSON.stringify(o34.pendingRequests)}, expected "0"`);
        }
        if (o34.episodeRows !== 0) {
            r.fails.push(`(post-run) step 34 episodeRows is ${JSON.stringify(o34.episodeRows)}, expected 0`);
        }
    }
    for (const n of ['22', '29', '31']) {
        const o = observedBy(n);
        const tasks = o?.tasks ?? [];
        if (tasks.length === 0) {
            r.fails.push(`(post-run) step ${n} has no task records`);
        }
        for (const t of tasks) {
            if (!Array.isArray(t.otherPendingTasksOfAccident)) {
                r.fails.push(`(post-run) step ${n} ${t.scenario}: otherPendingTasksOfAccident is ${JSON.stringify(t.otherPendingTasksOfAccident)}, expected an array`);
            } else if (t.otherPendingTasksOfAccident.length !== 0) {
                r.fails.push(`(post-run) step ${n} ${t.scenario}: otherPendingTasksOfAccident is ${JSON.stringify(t.otherPendingTasksOfAccident)}, expected [] with no demo history`);
            }
            if (typeof t.otherPendingTasksOfAccidentAfter !== 'number') {
                r.fails.push(`(post-run) step ${n} ${t.scenario}: otherPendingTasksOfAccidentAfter is ${JSON.stringify(t.otherPendingTasksOfAccidentAfter)}, expected a number`);
            }
        }
    }
    const o130 = observedBy('130');
    if (!o130) {
        r.fails.push('(post-run) no record of step 130');
    } else {
        if (!Array.isArray(o130.decidedStillPending) || o130.decidedStillPending.length !== 0) {
            r.fails.push(`(post-run) step 130 decidedStillPending is ${JSON.stringify(o130.decidedStillPending)}, expected []`);
        }
        if (o130.pendingTasks !== 0) {
            r.fails.push(`(post-run) step 130 pendingTasks is ${JSON.stringify(o130.pendingTasks)}, expected 0`);
        }
        if (!Array.isArray(o130.pendingTaskRefs) || o130.pendingTaskRefs.length !== 0) {
            r.fails.push(`(post-run) step 130 pendingTaskRefs is ${JSON.stringify(o130.pendingTaskRefs)}, expected []`);
        }
        const nDecided = Array.isArray(o130.decidedTasks) ? o130.decidedTasks.length : -1;
        if (typeof o130.kpis?.decidedInWindow !== 'number' || o130.kpis.decidedInWindow !== nDecided || nDecided < 1) {
            r.fails.push(`(post-run) step 130 kpis.decidedInWindow is ${JSON.stringify(o130.kpis?.decidedInWindow)}, expected the number ${nDecided} (the entries of decidedTasks)`);
        }
    }
    for (const id of ['claim-s35', 'claim-s40']) {
        const o = observedById(id);
        if (!o) {
            r.fails.push(`(post-run) no record ${id}`);
            continue;
        }
        if (o.finalise?.route !== 'STRAIGHT_THROUGH') {
            r.fails.push(`(post-run) ${id}: finalise.route is ${JSON.stringify(o.finalise?.route)}, expected "STRAIGHT_THROUGH"`);
        }
        if (o.finalise?.state !== 'SETTLEMENT_INSTRUCTED') {
            r.fails.push(`(post-run) ${id}: finalise.state is ${JSON.stringify(o.finalise?.state)}, expected "SETTLEMENT_INSTRUCTED"`);
        }
        if (o.decisionsPosted !== 0) {
            r.fails.push(`(post-run) ${id}: decisionsPosted is ${JSON.stringify(o.decisionsPosted)}, expected 0`);
        }
        if (o.secondApprovalsPosted !== 0) {
            r.fails.push(`(post-run) ${id}: secondApprovalsPosted is ${JSON.stringify(o.secondApprovalsPosted)}, expected 0`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 14 (post-run)
export function cd14_k_and_audit_records_post_run() {
    const r = res();
    const o75 = observedBy('75');
    const o76 = observedBy('76');
    const o77 = observedBy('77');
    const o131 = observedBy('131');
    if (!o76) {
        r.fails.push('(post-run) no record of step 76');
    } else {
        const pending = (o76.tasks ?? []).filter((t) => t.taskType === 'CONFIRM_ACCIDENT' && t.state === 'PENDING');
        if (pending.length !== 1) {
            r.fails.push(`(post-run) step 76 lists ${pending.length} pending CONFIRM_ACCIDENT tasks on the held claim, expected exactly 1`);
        } else if (pending[0].taskRef !== o76.createdTask?.taskRef) {
            r.fails.push(`(post-run) step 76: the pending task ${pending[0].taskRef} is not createdTask ${o76.createdTask?.taskRef}`);
        }
        if (!Array.isArray(o76.olderPendingTasks) || o76.olderPendingTasks.length !== 0) {
            r.fails.push(`(post-run) step 76 olderPendingTasks is ${JSON.stringify(o76.olderPendingTasks)}, expected []`);
        }
    }
    // plan 2.2 row 10: K runs on its own fresh pair, SYN-P06 has the one task of step 74 and SYN-P01 none
    if (!o77) {
        r.fails.push('(post-run) no record of step 77');
    } else if (JSON.stringify(o77.pendingTasksByPatient) !== JSON.stringify({ 'SYN-P01': 0, 'SYN-P06': 1 })) {
        r.fails.push(`(post-run) step 77 pendingTasksByPatient is ${JSON.stringify(o77.pendingTasksByPatient)}, expected {"SYN-P01":0,"SYN-P06":1}`);
    }
    if (!o75) {
        r.fails.push('(post-run) no record of step 75');
    } else {
        const distinct = new Set((o75.claims ?? []).map((c) => c.claimRef)).size;
        if (o75.rowsOnPage !== distinct || distinct < 1) {
            r.fails.push(`(post-run) step 75 rowsOnPage is ${JSON.stringify(o75.rowsOnPage)}, the trail has ${distinct} distinct claims (the Source=OPENEMR list holds the trail's claims and no other row)`);
        }
    }
    if (!o131) {
        r.fails.push('(post-run) no record of step 131');
    } else {
        const groups = [['lifecycle', o131.lifecycle], ['hitl', o131.hitl]];
        for (const [label, g] of groups) {
            const entries = Object.entries(g ?? {});
            if (entries.length === 0) {
                r.fails.push(`(post-run) step 131 ${label} has no action entries`);
            }
            for (const [action, v] of entries) {
                if (typeof v.rowsNotFromThisRun !== 'number') {
                    r.fails.push(`(post-run) step 131 ${label}.${action}: rowsNotFromThisRun is ${JSON.stringify(v.rowsNotFromThisRun)}, expected a number`);
                }
                if ('seedRowsBefore' in v) {
                    r.fails.push(`(post-run) step 131 ${label}.${action}: still carries seedRowsBefore`);
                }
            }
        }
        for (const action of ['HITL_APPROVED', 'HITL_DECLINED']) {
            const v = o131.hitl?.[action];
            if (!v || v.rows !== v.wanted || typeof v.wanted !== 'number') {
                r.fails.push(`(post-run) step 131 hitl.${action}: rows ${JSON.stringify(v?.rows)} is not equal to wanted ${JSON.stringify(v?.wanted)}`);
            }
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 15
export function cd15_readme_step_text() {
    const r = res();
    const body = (n) => steps().find((s) => s.n === n)?.body ?? null;
    const need = (n, re, why) => {
        const b = body(n);
        if (b === null) {
            r.fails.push(`README has no step ${n}`);
        } else if (!re.test(b)) {
            r.fails.push(`README step ${n}: ${why} (${re})`);
        }
    };
    for (const n of ['22', '29', '31']) {
        need(n, /no other task[^.\n]*pending/i, 'does not say that no other task of the accident was pending');
    }
    need('34', /no e-LOG request/i, 'does not say the desk is empty because the module sends no e-LOG request');
    need('34', /\bmodule\b/i, 'does not name the module as the sender that sends none');
    const b34 = body('34') ?? '';
    if (/history/i.test(b34)) {
        r.fails.push('README step 34 still speaks of a history on the OmniSyn side');
    }
    need('76', /\b(exactly one|a single|one pending)\b/i, 'does not say there is exactly one pending CONFIRM_ACCIDENT task on the held claim');
    const b76 = body('76') ?? '';
    if (/older (seeded|pending)/i.test(b76)) {
        r.fails.push('README step 76 still describes an older pending task');
    }
    need('130', /queue is empty|nothing is waiting on a person|no pending task|empty queue/i, 'does not say the queue is empty');
    need('130', /decided/i, 'does not say why: the tasks of the run are decided');
    need('130', /\bobserved\b/i, 'does not say that the Decided figure was observed');
    const b130 = body('130') ?? '';
    if (/siblings?|stays? pending/i.test(b130)) {
        r.fails.push('README step 130 still speaks of siblings or tasks that stay pending');
    }
    const o130 = (() => {
        try {
            return observedBy('130');
        } catch {
            return undefined;
        }
    })();
    if (o130?.kpis?.decidedInWindow !== undefined && !b130.includes(String(o130.kpis.decidedInWindow))) {
        r.fails.push(`README step 130 does not print the recorded Decided figure ${o130.kpis.decidedInWindow}`);
    }
    // values marked U in plan 2.2 (step 75 row count, step 77, step 131) are printed with "observed"
    for (const n of ['75', '77', '131']) {
        need(n, /\bobserved\b/i, 'does not say the recorded figure was observed');
    }
    return r;
}

export const CLEAN_CHECKS = [
    ['clean 1', 'checks-clean.mjs:cd1_s35_s40_straight_through', cd1_s35_s40_straight_through],
    ['clean 2', 'checks-clean.mjs:cd2_referred_set_and_decisions', cd2_referred_set_and_decisions],
    ['clean 3', 'checks-clean.mjs:cd3_claimview_titles', cd3_claimview_titles],
    ['clean 4', 'checks-clean.mjs:cd4_ids_and_expected_unchanged', cd4_ids_and_expected_unchanged],
    ['clean 5', 'checks-clean.mjs:cd5_start_state_shots_declared', cd5_start_state_shots_declared],
    ['clean 6', 'checks-clean.mjs:cd6_no_old_history_wording', cd6_no_old_history_wording],
    ['clean 7', 'checks-clean.mjs:cd7_readme_recipe', cd7_readme_recipe],
    ['clean 8', 'checks-clean.mjs:cd8_commit_and_date', cd8_commit_and_date],
    ['clean 9', 'checks-clean.mjs:cd9_capture_cli', cd9_capture_cli],
    ['clean 10', 'checks-clean.mjs:cd10_start_state_markers', cd10_start_state_markers],
    ['clean 10 (post-run)', 'checks-clean.mjs:cd10_render_and_pdf_check_post_run', cd10_render_and_pdf_check_post_run],
    ['clean 12 (post-run)', 'checks-clean.mjs:cd12_start_state_files_and_record_post_run', cd12_start_state_files_and_record_post_run],
    ['clean 13 (post-run)', 'checks-clean.mjs:cd13_observed_records_post_run', cd13_observed_records_post_run],
    ['clean 14 (post-run)', 'checks-clean.mjs:cd14_k_and_audit_records_post_run', cd14_k_and_audit_records_post_run],
    ['clean 15', 'checks-clean.mjs:cd15_readme_step_text', cd15_readme_step_text],
];
