/**
 * Acceptance checks of group L, "The insurer in OmniSyn" (steps after group K), and of the four work-queue task decisions
 * of steps 22, 29 and 31. They read scenarios.json, observed.json, the PNG folders and README.md as data and know nothing
 * of the capture code beyond the field names the plan lists (docs/work/omnisyn-walkthrough-claims-decisions/plan.md, section 3).
 * Before the recapture exists they fail on purpose, with a message that names the missing piece.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { readFileSync, readdirSync, existsSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { join } from 'node:path';
import process from 'node:process';
import {
    README, SHOTS, DROPDOWN_SHOTS, CAPTURE, text, steps, cells,
    scenarioSteps, observedRecords, K_END, L_GROUP, lRows, pngInfo, printoutPlan, skipReasonOf, REPO, OWN_DIR,
} from './lib.mjs';
import { pairOrder, pairBlocks } from './pair-model.mjs';

const REPO_ROOT = REPO;
const MAX_PNG_BYTES = 400 * 1024;
const SYNTHETIC = '(synthetic data)';

/**
 * The users of the lifecycle (plan section 2.3). The configured names come from the same variables the capture reads.
 */
const FINALISER = process.env.OMNISYN_WEB_FINALISE_USER ?? 'clerk.tan';
const FIRST_DECIDER = process.env.OMNISYN_WEB_USER ?? 'superuser.sg';
const SECOND_APPROVER = process.env.OMNISYN_WEB_SECOND_USER ?? 'senior.lee';
const ROUTES = ['STRAIGHT_THROUGH', 'REFERRED'];
const NOT_FINALISABLE = ['BLOCKED', 'UNPRICED'];
const OLD_COUNT_WORDING = [
    [/\b12\s+Approve/i, '"12 Approve" as a count of decisions'],
    [/\b10\s+Hold\b/i, '"10 Hold" as a count of decisions'],
    [/\b11\s+Decline/i, '"11 Decline" as a count of decisions'],
    [/\b12\s*\/\s*10\s*\/\s*11\b/, '"12/10/11"'],
    [/\b33\s+(?:claims?|decisions?|claim decisions?|decided)/i, '"33 claims" as a count of decisions'],
];

/** The four work-queue tasks the walkthrough decides (plan section 2.1): the one the check created, never the seeded sibling. */
const TASKS = [
    { step: '22', scenario: 'S34', accidentRef: 'WICA-P06-WRIST', type: 'CONFIRM_ACCIDENT', answer: 'Yes - work accident', state: 'APPROVED', accident: 'CONFIRMED',
        reason: 'Walkthrough: the accident is a work accident (synthetic data)' },
    { step: '29', scenario: 'S38', accidentRef: 'WICA-P06-DISPUTED', type: 'MOM_RULING', answer: 'Decline', state: 'DECLINED', accident: 'DISMISSED',
        reason: 'Walkthrough: MOM ruled the injury not work-related (synthetic data)' },
    { step: '29', scenario: 'S39', accidentRef: 'WICA-P06-CHRONIC', type: 'MEDICAL_OFFICER', answer: 'Decline', state: 'DECLINED', accident: 'DISMISSED',
        reason: 'Walkthrough: work causation not established, degenerative condition (synthetic data)' },
    { step: '31', scenario: 'S40', accidentRef: 'WICA-P06-LATE', type: 'ADJUSTER_REVIEW', answer: 'Approve', state: 'APPROVED', accident: 'CONFIRMED',
        reason: 'Walkthrough: incident report verified (synthetic data)' },
];

/** Accident status the claim must have when the insurer decides it (plan section 2.4). */
const ACCIDENT_BEFORE = { S34: 'CONFIRMED', S36: 'CONFIRMED', S40: 'CONFIRMED', S38: 'DISMISSED', S39: 'DISMISSED' };

function res() {
    return { fails: [], notes: [] };
}

function obsMap() {
    return new Map(observedRecords().observed.map((o) => [o.id, o]));
}

function feeRows(all = scenarioSteps()) {
    return all.filter((s) => s.kind === 'fee');
}

function claimId(fee) {
    return `claim-${fee.id.toLowerCase()}`;
}

function claimSlug(fee) {
    return `omnisyn-claim-${fee.slug}`;
}

/** True when the row carries a first claim decision (the lifecycle sends only REFERRED claims to an assessor). */
function isDecided(fee) {
    return fee.claimDecision !== undefined && fee.claimDecision !== null;
}

function lifecycleOf(fee) {
    return fee.lifecycle !== null && typeof fee.lifecycle === 'object' ? fee.lifecycle : null;
}

/** Whether the row says a second approval is expected (plan 2.2/2.3: Decline always, Approve above the limit); undefined when not stated. */
function secondExpectedOf(fee) {
    for (const v of [fee.lifecycle?.secondApprovalExpected, fee.secondApprovalExpected, fee.claimDecision?.secondApprovalExpected]) {
        if (typeof v === 'boolean') {
            return v;
        }
    }
    return undefined;
}

function hasSecond(fee) {
    return fee.secondApproval !== undefined && fee.secondApproval !== null;
}

/** Row sets of plan section 3: F finalisable, R referred, S with a second approval. */
function sets(all = scenarioSteps()) {
    const fee = feeRows(all);
    return {
        fee,
        F: fee.filter((f) => lifecycleOf(f)?.finalise === true),
        R: fee.filter((f) => lifecycleOf(f)?.route === 'REFERRED'),
        S: fee.filter(hasSecond),
        D: fee.filter(isDecided),
    };
}

/** A check that needs the live capture: a message that names the missing piece (the existing checks fail the same way before a recapture). */
function afterLive(label, why) {
    return `${label}: ${why} (runs on the data of the live recapture of group L)`;
}

function nonEmpty(v) {
    return typeof v === 'string' && v.trim() !== '';
}

/** The L rows in plan order: one claimview row per fee row, the queue row, the audit row; with the fee row each belongs to. */
function layout(all = scenarioSteps()) {
    const fee = feeRows(all);
    const l = lRows(all);
    return {
        fee,
        l,
        claim: fee.map((f, i) => ({ fee: f, row: l[i] })),
        queue: l[fee.length],
        audit: l[fee.length + 1],
    };
}

function totalWanted(all = scenarioSteps()) {
    return K_END + feeRows(all).length + 2;
}

/** The token the insurer reads on the bill: the printout's when the step has a printout picture, else the panel's. */
function tokenOf(feeRec) {
    return nonEmpty(feeRec?.printoutShot) ? feeRec.printoutToken : feeRec?.patientToken;
}

function envWithout(names) {
    const e = { ...process.env };
    names.forEach((n) => delete e[n]);
    return e;
}

// ---------------------------------------------------------------- criterion 1: capture.mjs --check (the two new variables absent: criterion 5)
export function l1_capture_check() {
    const r = res();
    const all = scenarioSteps();
    try {
        const out = execFileSync(process.execPath, [join(CAPTURE, 'capture.mjs'), '--check'], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], cwd: CAPTURE, env: envWithout(['OMNISYN_WEB_FINALISE_USER', 'OMNISYN_WEB_SECOND_USER']) });
        const want = totalWanted(all);
        const m = /\((\d+) steps\)/.exec(out);
        if (!m || Number(m[1]) !== want) {
            r.fails.push(`capture.mjs --check printed "${out.trim().slice(0, 120)}", expected "(${want} steps)" (${K_END} + ${feeRows(all).length} fee rows + 2)`);
        }
    } catch (e) {
        r.fails.push(`node capture.mjs --check exited ${e.status ?? 'abnormally'}: ${String(e.stderr ?? e.message).split('\n').slice(0, 4).join(' | ').slice(0, 400)}`);
    }
    return r;
}

// ---------------------------------------------------------------- criterion 2: rows of scenarios.json
export function l2_rows() {
    const r = res();
    const all = scenarioSteps();
    const lay = layout(all);
    const n = lay.fee.length;
    if (n === 0) {
        r.fails.push('scenarios.json has no fee rows');
        return r;
    }
    if (all.length !== totalWanted(all)) {
        r.fails.push(`scenarios.json has ${all.length} steps, expected ${K_END} + N + 2 = ${totalWanted(all)} (N = ${n} fee rows)`);
    }
    if (lay.l.length === 0) {
        r.fails.push(`scenarios.json has no rows after step ${K_END}: group L (${n} claimview rows, queue-after-decisions, audit-after-decisions) is missing`);
        return r;
    }
    for (const s of lay.l) {
        if (s.group !== L_GROUP) {
            r.fails.push(`step ${s.n} (${s.id}): group ${s.group}, rows after step ${K_END} must be group ${L_GROUP}`);
        }
        if (s.system !== 'omnisyn-backoffice') {
            r.fails.push(`step ${s.n} (${s.id}): system ${s.system}, group L is omnisyn-backoffice`);
        }
        if ('expected' in s) {
            r.fails.push(`step ${s.n} (${s.id}): a group L row carries an expected key`);
        }
    }
    for (const { fee, row } of lay.claim) {
        if (!row) {
            r.fails.push(`no claimview row for fee row ${fee.id}`);
            continue;
        }
        const where = `step ${row.n} (${row.id}) for ${fee.id}`;
        if (row.kind !== 'claimview') {
            r.fails.push(`${where}: kind ${row.kind}, expected claimview`);
        }
        if (row.id !== claimId(fee)) {
            r.fails.push(`${where}: id ${row.id}, expected ${claimId(fee)}`);
        }
        if (row.slug !== claimSlug(fee)) {
            r.fails.push(`${where}: slug ${row.slug}, expected ${claimSlug(fee)}`);
        }
        if (row.screen !== 4) {
            r.fails.push(`${where}: screen ${row.screen}, expected 4 (Claims)`);
        }
    }
    if (lay.queue?.id !== 'queue-after-decisions' || lay.queue?.screen !== 6) {
        r.fails.push(`step ${K_END + n + 1}: expected queue-after-decisions on screen 6, found ${lay.queue?.id} on screen ${lay.queue?.screen}`);
    }
    if (lay.audit?.id !== 'audit-after-decisions' || lay.audit?.screen !== 3) {
        r.fails.push(`step ${K_END + n + 2}: expected audit-after-decisions on screen 3, found ${lay.audit?.id} on screen ${lay.audit?.screen}`);
    }
    if (lay.l.length !== n + 2) {
        r.fails.push(`${lay.l.length} group L rows, expected ${n + 2}`);
    }
    const ids = new Set(all.map((s) => s.id));
    if (ids.size !== all.length) {
        r.fails.push('scenarios.json ids are not unique');
    }
    // criteria 2 and 3: the lifecycle of every fee row, the decision exactly on the referred rows
    const counts = { APPROVED: 0, HELD: 0, DECLINED: 0 };
    let nonFinalisable = 0;
    for (const f of lay.fee) {
        const lc = lifecycleOf(f);
        const status = f.expected?.status;
        if (!lc) {
            r.fails.push(`${f.id}: no lifecycle object (finalise, route, endState, basis)`);
            continue;
        }
        if (typeof lc.finalise !== 'boolean') {
            r.fails.push(`${f.id}: lifecycle.finalise is ${JSON.stringify(lc.finalise)}, expected a boolean`);
        }
        if (!nonEmpty(lc.basis)) {
            r.fails.push(`${f.id}: lifecycle.basis is ${JSON.stringify(lc.basis)}, expected a non-empty text naming the source`);
        }
        if (!nonEmpty(lc.endState)) {
            r.fails.push(`${f.id}: lifecycle.endState is ${JSON.stringify(lc.endState)}`);
        }
        if (NOT_FINALISABLE.includes(status)) {
            nonFinalisable++;
            if (lc.finalise !== false) {
                r.fails.push(`${f.id} (expected ${status}): lifecycle.finalise is ${JSON.stringify(lc.finalise)}, a ${status} claim cannot be finalised (false)`);
            }
        }
        if (status === 'REFERRED' && lc.route !== 'REFERRED') {
            r.fails.push(`${f.id} (expected REFERRED): lifecycle.route is ${JSON.stringify(lc.route)}, a REFERRED claim routes to the assessor`);
        }
        if (lc.finalise === false) {
            if (lc.route !== null) {
                r.fails.push(`${f.id}: finalise is false so route must be null, it is ${JSON.stringify(lc.route)}`);
            }
            if (lc.endState !== 'CHECKED') {
                r.fails.push(`${f.id}: a claim that cannot be finalised stays CHECKED, endState is ${JSON.stringify(lc.endState)}`);
            }
        } else if (lc.finalise === true) {
            if (!ROUTES.includes(lc.route)) {
                r.fails.push(`${f.id}: finalise is true so route must be STRAIGHT_THROUGH or REFERRED, it is ${JSON.stringify(lc.route)}`);
            }
            if (lc.route === 'STRAIGHT_THROUGH' && lc.endState !== 'SETTLEMENT_INSTRUCTED') {
                r.fails.push(`${f.id}: a straight-through claim ends SETTLEMENT_INSTRUCTED, endState is ${JSON.stringify(lc.endState)}`);
            }
        }
        // criterion 3: claimDecision iff REFERRED
        const cd = f.claimDecision;
        const has = cd !== undefined && cd !== null;
        if (has !== (lc.route === 'REFERRED')) {
            r.fails.push(`${f.id}: claimDecision ${has ? 'present' : 'absent'} but lifecycle.route is ${JSON.stringify(lc.route)} (a decision exactly when REFERRED)`);
        }
        if (has) {
            if (!['APPROVED', 'HELD', 'DECLINED'].includes(cd.decision)) {
                r.fails.push(`${f.id}: claimDecision.decision ${JSON.stringify(cd.decision)} is not APPROVED, HELD or DECLINED`);
            } else {
                counts[cd.decision]++;
            }
            if (!nonEmpty(cd.reason) || !cd.reason.trim().endsWith(SYNTHETIC) || cd.reason.length > 500) {
                r.fails.push(`${f.id}: claimDecision.reason must be 1 to 500 characters and end with "${SYNTHETIC}": ${JSON.stringify(cd.reason)}`);
            }
        }
        // secondApproval: only after a DECLINED or APPROVED decision; Decline always; Approve when the row says so; never on HELD
        const sa = f.secondApproval;
        if (hasSecond(f)) {
            if (!has) {
                r.fails.push(`${f.id}: secondApproval without a claimDecision`);
            } else if (!['DECLINED', 'APPROVED'].includes(cd.decision)) {
                r.fails.push(`${f.id}: secondApproval after a ${cd.decision} decision (only DECLINED or APPROVED)`);
            }
            if (sa.decision !== 'CONFIRMED') {
                r.fails.push(`${f.id}: secondApproval.decision ${JSON.stringify(sa.decision)}, expected CONFIRMED`);
            }
            if (!nonEmpty(sa.reason) || !sa.reason.trim().endsWith(SYNTHETIC) || sa.reason.length > 500) {
                r.fails.push(`${f.id}: secondApproval.reason must be 1 to 500 characters and end with "${SYNTHETIC}": ${JSON.stringify(sa.reason)}`);
            }
        }
        if (has && cd.decision === 'DECLINED' && !hasSecond(f)) {
            r.fails.push(`${f.id}: a DECLINED first decision always needs a second approval (plan 2.2)`);
        }
        if (has && cd.decision === 'APPROVED') {
            const want = secondExpectedOf(f);
            if (want === undefined) {
                r.fails.push(`${f.id}: an APPROVED row must state secondApprovalExpected (true or false), the file does not`);
            } else if (want !== hasSecond(f)) {
                r.fails.push(`${f.id}: secondApprovalExpected is ${want} but secondApproval is ${hasSecond(f) ? 'present' : 'absent'}`);
            }
        }
        // the end state follows from the rows (plan 2.1)
        if (has) {
            const end = cd.decision === 'HELD' ? 'AWAITING_ASSESSOR' : cd.decision === 'DECLINED' ? 'REJECTED' : 'SETTLEMENT_INSTRUCTED';
            if (lc.endState !== end) {
                r.fails.push(`${f.id}: first decision ${cd.decision}${hasSecond(f) ? ' with second approval' : ''} ends ${end}, lifecycle.endState is ${JSON.stringify(lc.endState)}`);
            }
        }
    }
    if (nonFinalisable === 0) {
        r.fails.push('scenarios.json has no BLOCKED or UNPRICED fee row, the plan expects 6');
    }
    const sx = sets(all);
    r.notes.push(`${lay.l.length} group L rows for ${n} fee rows; F=${sx.F.length} finalisable, R=${sx.R.length} referred, S=${sx.S.length} second approvals; ${sx.D.length} decisions ${counts.APPROVED}/${counts.HELD}/${counts.DECLINED}`);
    return r;
}


// ---------------------------------------------------------------- criterion 1: rows 1 to 78 keep their identity
export function l1_first_rows_unchanged() {
    const r = res();
    let base;
    try {
        const out = execFileSync('git', ['show', 'HEAD:docs/omnisyn/walkthrough/capture/scenarios.json'], { encoding: 'utf8', cwd: REPO_ROOT, maxBuffer: 64 * 1024 * 1024, stdio: ['ignore', 'pipe', 'pipe'] });
        base = JSON.parse(out).steps;
    } catch (e) {
        r.fails.push(`cannot read scenarios.json at HEAD: ${String(e.message).slice(0, 200)}`);
        return r;
    }
    const now = scenarioSteps();
    for (let i = 0; i < K_END; i++) {
        const a = base[i];
        const b = now[i];
        if (!a || !b) {
            r.fails.push(`row ${i + 1}: missing (HEAD ${a?.id}, now ${b?.id})`);
            continue;
        }
        for (const k of ['id', 'slug', 'group', 'kind', 'system', 'expected']) {
            if (JSON.stringify(a[k]) !== JSON.stringify(b[k])) {
                r.fails.push(`row ${i + 1} (${a.id}): ${k} changed from ${JSON.stringify(a[k])} to ${JSON.stringify(b[k])}`);
            }
        }
    }
    const rest = now.slice(K_END);
    const nFee = feeRows(now).length;
    const kinds = rest.map((x) => x.kind);
    const want = [...Array(nFee).fill('claimview')];
    if (JSON.stringify(kinds.slice(0, nFee)) !== JSON.stringify(want)) {
        r.fails.push(`rows after ${K_END}: the first ${nFee} must be claimview rows, kinds are ${JSON.stringify(kinds.slice(0, nFee))}`);
    }
    if (rest.length !== nFee + 2 || rest[nFee]?.id !== 'queue-after-decisions' || rest[nFee + 1]?.id !== 'audit-after-decisions') {
        r.fails.push(`rows after ${K_END} end with ${JSON.stringify(rest.slice(nFee).map((x) => x.id))}, expected queue-after-decisions, audit-after-decisions`);
    }
    return r;
}

// ---------------------------------------------------------------- criterion 4: the old counts are gone
export function l4_old_counts_gone() {
    const r = res();
    const files = [
        join(CAPTURE, 'scenarios.json'), join(CAPTURE, 'readme-text.json'), join(CAPTURE, 'capture.mjs'),
        join(CAPTURE, 'render-readme.mjs'), join(CAPTURE, 'omnisyn-web.mjs'), README,
    ].filter((f) => existsSync(f));
    for (const f of files) {
        const src = text(f);
        for (const [re, what] of OLD_COUNT_WORDING) {
            const m = re.exec(src);
            if (m) {
                r.fails.push(`${f.slice(f.indexOf('docs/'))} still states ${what}: "${src.slice(Math.max(0, m.index - 30), m.index + 60).replace(/\s+/g, ' ')}"`);
            }
        }
    }
    // the checks themselves no longer pin the old table
    for (const f of readdirSync(OWN_DIR).filter((x) => /^(checks|checks-k|lib|run-all)\.mjs$/.test(x))) {
        const src = text(join(OWN_DIR, f));
        if (/'12\/10\/11'|PLANNED\b|CLEARED_PLANNED/.test(src)) {
            r.fails.push(`${f} still pins the old decision table (12/10/11, PLANNED)`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 5: USAGE names the new variables and says finalise has no Screen 4 control
export function l5_usage_text() {
    const r = res();
    const src = text(join(CAPTURE, 'capture.mjs')).replace(/\s+/g, ' ');
    for (const v of ['OMNISYN_WEB_FINALISE_USER', 'OMNISYN_WEB_SECOND_USER']) {
        if (!src.includes(v)) {
            r.fails.push(`capture.mjs does not name ${v} (USAGE text)`);
        }
    }
    if (!/Screen 4[^]{0,200}?\b(?:no|without|not)\b[^]{0,80}?finalis|finalis[^]{0,200}?\b(?:no|without|not)\b[^]{0,80}?Screen 4/i.test(src)) {
        r.fails.push('capture.mjs does not state that finalise has no Screen 4 control');
    }
    return r;
}

// ---------------------------------------------------------------- criterion 15 (README text only; the other gates are not run here)
export function l15_readme_lifecycle_text() {
    const r = res();
    const src = text(README);
    const lsec = (() => {
        const lines = src.split('\n');
        const a = lines.findIndex((l) => /^## L\. /.test(l));
        const b = lines.findIndex((l, i) => i > a && /^## /.test(l));
        return a < 0 ? '' : lines.slice(a, b < 0 ? undefined : b).join('\n');
    })();
    if (lsec === '') {
        r.fails.push('README has no "## L." section');
        return r;
    }
    const flat = lsec.replace(/\s+/g, ' ');
    if (!/Screen 4[^]{0,160}?\b(?:no|without|has no|does not have)\b[^]{0,60}?finalis|finalis[^]{0,160}?\b(?:no|without)\b[^]{0,60}?Screen 4/i.test(flat)) {
        r.fails.push('README group L text does not state that Screen 4 has no finalise control');
    }
    for (const u of [FINALISER, FIRST_DECIDER, SECOND_APPROVER]) {
        if (!flat.includes(u)) {
            r.fails.push(`README group L text does not name the demo user ${u}`);
        }
    }
    for (const [re, what] of [
        [/role (?:must|needs to|has to) hold `?s4\.adjudicate/i, 'the role must hold s4.adjudicate as the reason for a missing form'],
        [/lacks? `?s4\.adjudicate/i, 'a role that lacks s4.adjudicate as the reason for a missing form'],
        [/every non-CLEARED (?:claim|fee)/i, 'that every non-CLEARED claim is decided'],
    ]) {
        if (re.test(src)) {
            r.fails.push(`README still says ${what}`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 3: task decisions in scenarios.json
export function l3_task_decisions_in_scenarios() {
    const r = res();
    const all = scenarioSteps();
    for (const t of TASKS) {
        const row = all.find((s) => s.n === t.step);
        const entry = (row?.tasks ?? []).find((x) => x.accidentRef === t.accidentRef);
        const where = `step ${t.step} task ${t.accidentRef} (${t.scenario})`;
        if (!entry) {
            r.fails.push(`${where}: scenarios.json row ${t.step} (${row?.id}) has no task entry for ${t.accidentRef}`);
            continue;
        }
        if (entry.answer !== t.answer) {
            r.fails.push(`${where}: answer ${JSON.stringify(entry.answer)}, expected ${JSON.stringify(t.answer)}`);
        }
        if (entry.reason !== t.reason) {
            r.fails.push(`${where}: reason ${JSON.stringify(entry.reason)}, expected ${JSON.stringify(t.reason)}`);
        }
        if (entry.scenario !== t.scenario) {
            r.fails.push(`${where}: scenario ${JSON.stringify(entry.scenario)}, expected ${t.scenario}`);
        }
        const after = JSON.stringify(entry.expectAfter ?? null);
        if (entry.expectAfter === undefined || entry.expectAfter === null || !after.includes(t.state) || !after.includes(t.accident)) {
            r.fails.push(`${where}: expectAfter ${after} must state the task state ${t.state} and the accident status ${t.accident}`);
        }
        if (!nonEmpty(entry.reason) || entry.reason.length > 500) {
            r.fails.push(`${where}: the reason must be 1 to 500 characters (the OmniSyn form requires it)`);
        }
    }
    // rows 22, 29, 31 keep their ids and positions
    for (const [n, id] of [['22', 'S34-answer'], ['29', 'S38-rulings'], ['31', 'S40-review']]) {
        if (all.find((s) => s.n === n)?.id !== id) {
            r.fails.push(`step ${n} is ${all.find((s) => s.n === n)?.id}, expected ${id}`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- criterion 5: task records in observed.json
export function l5_task_records() {
    const r = res();
    const obs = obsMap();
    const seen = new Set();
    for (const t of TASKS) {
        const step = scenarioSteps().find((s) => s.n === t.step);
        const rec = step ? obs.get(step.id) : undefined;
        const where = `step ${t.step} task ${t.accidentRef} (${t.scenario})`;
        const tk = (rec?.tasks ?? []).find((x) => x.accidentRef === t.accidentRef);
        if (!tk) {
            r.fails.push(`${where}: observed.json has no task record for ${t.accidentRef}`);
            continue;
        }
        if (tk.taskType !== t.type) {
            r.fails.push(`${where}: taskType ${tk.taskType}, expected ${t.type}`);
        }
        if (!/^HITL-\d{8}-\d{4}$/.test(tk.taskRef ?? '')) {
            r.fails.push(`${where}: taskRef ${JSON.stringify(tk.taskRef)}`);
        }
        if (tk.answer !== t.answer) {
            r.fails.push(`${where}: recorded answer ${JSON.stringify(tk.answer)}, expected ${JSON.stringify(t.answer)}`);
        }
        if (tk.decision !== t.state) {
            r.fails.push(`${where}: decision ${JSON.stringify(tk.decision)}, expected ${t.state}`);
        }
        if (typeof tk.notice !== 'string' || !tk.notice.includes(tk.taskRef ?? '\u0000')) {
            r.fails.push(`${where}: the notice does not name the task ${tk.taskRef}: ${JSON.stringify(String(tk.notice).slice(0, 80))}`);
        }
        // the task of the check: its claim is the claim of the fee step of the same scenario
        const feeRec = obs.get(t.scenario);
        if (!/^CLM-\d+$/.test(tk.claimRef ?? '')) {
            r.fails.push(`${where}: task record has no claimRef (the task is resolved from the claim of the check): ${JSON.stringify(tk.claimRef)}`);
        } else if (feeRec?.claimRef !== tk.claimRef) {
            r.fails.push(`${where}: task claimRef ${tk.claimRef} is not the claim of the ${t.scenario} fee step (${JSON.stringify(feeRec?.claimRef)})`);
        }
        // Clean-database plan 2.2 row 6: no task is pending on the accident besides the one the Check created, so the
        // record carries the list of the other pending tasks of the accident (replaces seededSiblingsPending) and their number after the decision.
        const others = tk.otherPendingTasksOfAccident;
        if (!Array.isArray(others)) {
            r.fails.push(`${where}: otherPendingTasksOfAccident is not recorded as an array (an empty array is allowed)`);
        } else if (others.some((x) => (typeof x === 'string' ? x : x?.taskRef) === tk.taskRef)) {
            r.fails.push(`${where}: the decided task ${tk.taskRef} is listed among the other pending tasks of its accident`);
        }
        if (typeof tk.otherPendingTasksOfAccidentAfter !== 'number') {
            r.fails.push(`${where}: otherPendingTasksOfAccidentAfter is ${JSON.stringify(tk.otherPendingTasksOfAccidentAfter)}, expected a number`);
        } else if (Array.isArray(others) && tk.otherPendingTasksOfAccidentAfter !== others.length) {
            r.fails.push(`${where}: otherPendingTasksOfAccidentAfter is ${tk.otherPendingTasksOfAccidentAfter}, the decision removed no other task, expected ${others.length}`);
        }
        for (const old of ['seededSiblingsPending', 'seededSiblingsPendingAfter']) {
            if (old in tk) {
                r.fails.push(`${where}: the record still carries the old field ${old} (renamed, plan section 4)`);
            }
        }
        if (seen.has(tk.taskRef)) {
            r.fails.push(`${where}: task ${tk.taskRef} is decided twice`);
        }
        seen.add(tk.taskRef);
    }
    return r;
}

// ---------------------------------------------------------------- criterion 7: the token on the bill
export function l7_token_on_printout() {
    const r = res();
    const obs = obsMap();
    const all = scenarioSteps();
    const plan = printoutPlan(observedRecords(), all);
    const withPrintout = new Set(plan.need.map((x) => x.id));
    let a = 0;
    let b = 0;
    for (const f of feeRows(all)) {
        const rec = obs.get(f.id);
        const where = `step ${f.n} (${f.id})`;
        if (!rec) {
            r.fails.push(`${where}: no observed record`);
            continue;
        }
        if (!nonEmpty(rec.patientToken)) {
            r.fails.push(`${where}: no patientToken (the token of the result panel) in the record`);
        }
        if (withPrintout.has(f.id) || nonEmpty(rec.printoutShot)) {
            a++;
            if (rec.tokenOnPrintout !== true) {
                r.fails.push(`${where}: has a printout picture, tokenOnPrintout is ${JSON.stringify(rec.tokenOnPrintout)}, expected true`);
            }
            if (!nonEmpty(rec.printoutToken)) {
                r.fails.push(`${where}: has a printout picture but no printoutToken`);
            } else if (rec.printoutToken !== rec.patientToken) {
                r.fails.push(`${where}: printoutToken ${JSON.stringify(rec.printoutToken)} differs from the panel patientToken ${JSON.stringify(rec.patientToken)}`);
            }
            if (rec.tokenSource === 'panel') {
                r.fails.push(`${where}: has a printout but tokenSource is "panel"`);
            }
        } else {
            b++;
            if (rec.tokenOnPrintout !== null) {
                r.fails.push(`${where}: no printout, tokenOnPrintout is ${JSON.stringify(rec.tokenOnPrintout)}, expected null`);
            }
            if (rec.tokenSource !== 'panel') {
                r.fails.push(`${where}: no printout, tokenSource is ${JSON.stringify(rec.tokenSource)}, expected "panel"`);
            }
            if (skipReasonOf(rec) === '') {
                r.fails.push(`${where}: no printout and no skip reason recorded`);
            }
        }
    }
    r.notes.push(`${a} fee steps with a printout (token read from the printout), ${b} without (token of the panel)`);
    return r;
}

// ---------------------------------------------------------------- criteria 8 and 9: one record per claimview row
function pngOk(r, f, label) {
    const p = join(SHOTS, f);
    if (!existsSync(p)) {
        r.fails.push(`${label}: screenshots/${f} is missing`);
        return null;
    }
    const info = pngInfo(p);
    if (!info.ok) {
        r.fails.push(`${label}: screenshots/${f} is not a valid PNG (${info.why})`);
        return null;
    }
    if (info.size > MAX_PNG_BYTES) {
        r.fails.push(`${label}: screenshots/${f} is ${info.size} bytes, over 400 KiB`);
    }
    return readFileSync(p);
}

export function l8_claim_views() {
    const r = res();
    const obs = obsMap();
    const lay = layout();
    if (lay.l.length === 0) {
        r.fails.push(`no group L rows in scenarios.json (steps after ${K_END})`);
        return r;
    }
    for (const { fee, row } of lay.claim) {
        if (!row) {
            continue;
        }
        const label = `step ${row.n} (${row.id})`;
        const shots = ['input', 'output'].map((k) => pngOk(r, `${row.n}-${row.slug}-${k}.png`, label));
        if (shots[0] && shots[1] && shots[0].equals(shots[1])) {
            r.fails.push(`${label}: input and output picture are byte-identical`);
        }
        const rec = obs.get(row.id);
        const feeRec = obs.get(fee.id);
        if (!rec) {
            r.fails.push(`${label}: no observed record`);
            continue;
        }
        if (rec.step !== row.n || rec.group !== L_GROUP || rec.screen !== 4) {
            r.fails.push(`${label}: record step/group/screen ${rec.step}/${rec.group}/${rec.screen}, expected ${row.n}/${L_GROUP}/4`);
        }
        const token = tokenOf(feeRec);
        if (!nonEmpty(token)) {
            r.fails.push(`${label}: the fee step ${fee.id} records no printoutToken or patientToken, so the search token is unknown`);
        }
        if (rec.searchedBy !== token) {
            r.fails.push(`${label}: searchedBy ${JSON.stringify(rec.searchedBy)}, expected the token read from the ${nonEmpty(feeRec?.printoutShot) ? 'printout' : 'panel'} of ${fee.id}: ${JSON.stringify(token)}`);
        }
        if (!/^CLM-\d+$/.test(rec.claimRef ?? '')) {
            r.fails.push(`${label}: claimRef ${JSON.stringify(rec.claimRef)}`);
        } else if (rec.claimRef !== feeRec?.claimRef) {
            r.fails.push(`${label}: claimRef ${rec.claimRef} differs from the claim of the fee step ${fee.id} (${JSON.stringify(feeRec?.claimRef)})`);
        }
        if (rec.memberToken !== rec.searchedBy) {
            r.fails.push(`${label}: memberToken ${JSON.stringify(rec.memberToken)} differs from searchedBy ${JSON.stringify(rec.searchedBy)}`);
        }
        if (rec.source !== 'OPENEMR') {
            r.fails.push(`${label}: source ${JSON.stringify(rec.source)}, expected OPENEMR`);
        }
        if (rec.matchesPanel !== true) {
            r.fails.push(`${label}: matchesPanel is ${JSON.stringify(rec.matchesPanel)} (status, claimable total and known total of the claim page must equal the panel)`);
        }
        if (!('adjudicationBefore' in rec) || rec.adjudicationBefore !== null) {
            r.fails.push(`${label}: adjudicationBefore is ${JSON.stringify(rec.adjudicationBefore)}, expected null (one decision per claim)`);
        }
    }
    return r;
}

const STATE_NAMES = ['CHECKED', 'AWAITING_ASSESSOR', 'AWAITING_SECOND_APPROVAL', 'SETTLEMENT_INSTRUCTED', 'REJECTED', 'CLOSED'];

/** Each fee row with its claim record (observed.json) and fee record; skips rows that miss the group L row. */
function claimRecords(r) {
    const obs = obsMap();
    const out = [];
    for (const { fee, row } of layout().claim) {
        if (!row) {
            continue;
        }
        const rec = obs.get(row.id);
        const label = `step ${row.n} (${row.id})`;
        if (!rec) {
            r.fails.push(`${label}: no observed record`);
            continue;
        }
        out.push({ fee, row, rec, feeRec: obs.get(fee.id), label, lc: lifecycleOf(fee) });
    }
    return out;
}

function eventTypes(rec) {
    return Array.isArray(rec.lifecycleAfter?.events) ? rec.lifecycleAfter.events.map((e) => e?.type) : null;
}

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

// criterion 7: rows that cannot be finalised
export function lc7_not_finalisable_records() {
    const r = res();
    let n = 0;
    for (const { fee, rec, label, lc } of claimRecords(r)) {
        if (lc?.finalise !== false) {
            continue;
        }
        n++;
        if (!('finalise' in rec) || rec.finalise !== null) {
            r.fails.push(afterLive(label, `finalise is ${JSON.stringify(rec.finalise)}, expected null for ${fee.id} (not finalisable)`));
        }
        if (rec.lifecycleBefore?.state !== 'CHECKED') {
            r.fails.push(afterLive(label, `lifecycleBefore.state is ${JSON.stringify(rec.lifecycleBefore?.state)}, expected CHECKED`));
        }
        if (rec.lifecycleAfter?.state !== 'CHECKED') {
            r.fails.push(afterLive(label, `lifecycleAfter.state is ${JSON.stringify(rec.lifecycleAfter?.state)}, expected CHECKED`));
        }
        if (rec.lifecycleBefore?.finaliseAllowed !== false) {
            r.fails.push(afterLive(label, `lifecycleBefore.finaliseAllowed is ${JSON.stringify(rec.lifecycleBefore?.finaliseAllowed)}, expected false`));
        }
        if (!nonEmpty(rec.lifecycleBefore?.finaliseReason)) {
            r.fails.push(afterLive(label, `lifecycleBefore.finaliseReason is ${JSON.stringify(rec.lifecycleBefore?.finaliseReason)}, expected the server's refusal text`));
        }
        for (const k of ['finalisesPosted', 'decisionsPosted', 'secondApprovalsPosted', 'otherWrites']) {
            if (rec[k] !== 0) {
                r.fails.push(afterLive(label, `${k} is ${JSON.stringify(rec[k])}, expected 0`));
            }
        }
        if (rec.claimDecision !== undefined && rec.claimDecision !== null) {
            r.fails.push(afterLive(label, `claimDecision ${JSON.stringify(rec.claimDecision)} on a claim that cannot be finalised`));
        }
    }
    if (n === 0) {
        r.fails.push('no fee row with lifecycle.finalise false (scenarios.json has no lifecycle yet)');
    }
    r.notes.push(`${n} rows that cannot be finalised`);
    return r;
}

// criteria 8 and 9: finalised rows, straight-through rows
export function lc8_finalised_records() {
    const r = res();
    let n = 0;
    for (const { fee, rec, label, lc } of claimRecords(r)) {
        if (lc?.finalise !== true) {
            continue;
        }
        n++;
        const fin = rec.finalise;
        if (!fin || typeof fin !== 'object') {
            r.fails.push(afterLive(label, `finalise is ${JSON.stringify(fin)}, expected the answer of the finalise call`));
            continue;
        }
        if (fin.user !== FINALISER) {
            r.fails.push(afterLive(label, `finalise.user ${JSON.stringify(fin.user)}, expected the configured finaliser ${FINALISER}`));
        }
        if (FINALISER === 'clerk.tan' && fin.role !== 'CLINIC_CLERK') {
            r.fails.push(afterLive(label, `finalise.role ${JSON.stringify(fin.role)}, expected CLINIC_CLERK for clerk.tan`));
        }
        if (fin.route !== lc.route) {
            r.fails.push(afterLive(label, `finalise.route ${JSON.stringify(fin.route)}, scenarios.json expects ${lc.route}`));
        }
        const wantState = lc.route === 'REFERRED' ? 'AWAITING_ASSESSOR' : 'SETTLEMENT_INSTRUCTED';
        if (fin.state !== wantState) {
            r.fails.push(afterLive(label, `finalise.state ${JSON.stringify(fin.state)}, expected ${wantState} for route ${lc.route}`));
        }
        if (!nonEmpty(fin.stampAuditRef)) {
            r.fails.push(afterLive(label, `finalise.stampAuditRef is ${JSON.stringify(fin.stampAuditRef)}, expected a non-empty audit ref`));
        }
        if (rec.finalisesPosted !== 1) {
            r.fails.push(afterLive(label, `finalisesPosted is ${JSON.stringify(rec.finalisesPosted)}, expected 1`));
        }
        if (rec.lifecycleBefore?.state !== 'CHECKED' || rec.lifecycleBefore?.finaliseAllowed !== true) {
            r.fails.push(afterLive(label, `lifecycleBefore is ${JSON.stringify(rec.lifecycleBefore)}, expected state CHECKED and finaliseAllowed true`));
        }
        const types = eventTypes(rec);
        if (!types || types[0] !== 'FINALISED' || types[1] !== 'PROPOSED') {
            r.fails.push(afterLive(label, `lifecycleAfter.events are ${JSON.stringify(types)}, expected FINALISED then PROPOSED first`));
        } else if (rec.lifecycleAfter.events[0].actor !== fin.user) {
            r.fails.push(afterLive(label, `the FINALISED event's actor ${JSON.stringify(rec.lifecycleAfter.events[0].actor)} differs from finalise.user ${JSON.stringify(fin.user)}`));
        }
        if (lc.route === 'STRAIGHT_THROUGH') {
            if (!same(types, ['FINALISED', 'PROPOSED', 'SETTLEMENT_INSTRUCTED'])) {
                r.fails.push(afterLive(label, `straight-through events are ${JSON.stringify(types)}, expected exactly FINALISED, PROPOSED, SETTLEMENT_INSTRUCTED`));
            } else if (rec.lifecycleAfter.events[2].role !== 'SYSTEM') {
                r.fails.push(afterLive(label, `the SETTLEMENT_INSTRUCTED event's role is ${JSON.stringify(rec.lifecycleAfter.events[2].role)}, expected SYSTEM`));
            }
            if (rec.lifecycleAfter?.state !== 'SETTLEMENT_INSTRUCTED') {
                r.fails.push(afterLive(label, `lifecycleAfter.state ${JSON.stringify(rec.lifecycleAfter?.state)}, expected SETTLEMENT_INSTRUCTED`));
            }
            if (typeof fin.instructed?.instructedAmountSgd !== 'number') {
                r.fails.push(afterLive(label, `finalise.instructed.instructedAmountSgd is ${JSON.stringify(fin.instructed?.instructedAmountSgd)}, expected a number`));
            }
            for (const k of ['decisionsPosted', 'secondApprovalsPosted']) {
                if (rec[k] !== 0) {
                    r.fails.push(afterLive(label, `${k} is ${JSON.stringify(rec[k])}, expected 0 on a straight-through claim`));
                }
            }
            if (rec.claimDecision !== undefined && rec.claimDecision !== null) {
                r.fails.push(afterLive(label, `a straight-through claim carries claimDecision ${JSON.stringify(rec.claimDecision)}`));
            }
        }
        if (lc.endState !== undefined && rec.lifecycleAfter?.state !== lc.endState) {
            r.fails.push(afterLive(label, `lifecycleAfter.state ${JSON.stringify(rec.lifecycleAfter?.state)} differs from lifecycle.endState ${lc.endState} of ${fee.id}`));
        }
    }
    if (n === 0) {
        r.fails.push('no fee row with lifecycle.finalise true (scenarios.json has no lifecycle yet)');
    }
    r.notes.push(`${n} finalised rows`);
    return r;
}

// criteria 10 and 11: first decisions and second approvals
export function lc10_decisions_and_second_approvals() {
    const r = res();
    const audit = obsMap().get('audit-after-decisions');
    let nd = 0;
    let ns = 0;
    for (const { fee, rec, label } of claimRecords(r)) {
        if (!isDecided(fee)) {
            if (rec.decisionsPosted !== 0) {
                r.fails.push(afterLive(label, `${fee.id} has no claimDecision, decisionsPosted is ${JSON.stringify(rec.decisionsPosted)}, expected 0`));
            }
            if (hasSecond(fee) === false && rec.secondApprovalsPosted !== 0) {
                r.fails.push(afterLive(label, `${fee.id} has no secondApproval, secondApprovalsPosted is ${JSON.stringify(rec.secondApprovalsPosted)}, expected 0`));
            }
            continue;
        }
        nd++;
        const want = fee.claimDecision;
        const got = rec.claimDecision;
        if (!got || got.decision !== want.decision || got.reason !== want.reason) {
            r.fails.push(afterLive(label, `claimDecision ${JSON.stringify(got)}, scenarios.json says ${JSON.stringify(want)}`));
        }
        if (rec.decisionsPosted !== 1) {
            r.fails.push(afterLive(label, `decisionsPosted is ${JSON.stringify(rec.decisionsPosted)}, expected exactly 1`));
        }
        const adj = (audit?.adjudications ?? []).find((x) => x.stepId === rec.id);
        if (!adj || adj.actorUser !== FIRST_DECIDER) {
            r.fails.push(afterLive(label, `the decision's actor (audit-after-decisions adjudications actorUser) is ${JSON.stringify(adj?.actorUser)}, expected the first decider ${FIRST_DECIDER}`));
        }
        const needed = hasSecond(fee);
        if (rec.secondApprovalNeeded !== needed) {
            r.fails.push(afterLive(label, `secondApprovalNeeded is ${JSON.stringify(rec.secondApprovalNeeded)}, the row ${needed ? 'has' : 'has no'} secondApproval`));
        }
        const firstState = want.decision === 'HELD' ? 'AWAITING_ASSESSOR' : needed ? 'AWAITING_SECOND_APPROVAL' : 'SETTLEMENT_INSTRUCTED';
        if (rec.stateAfterFirst !== firstState) {
            r.fails.push(afterLive(label, `stateAfterFirst ${JSON.stringify(rec.stateAfterFirst)}, expected ${firstState} for ${want.decision}${needed ? ' with second approval' : ''}`));
        }
        if (want.decision === 'HELD' && rec.lifecycleAfter?.state !== 'AWAITING_ASSESSOR') {
            r.fails.push(afterLive(label, `a held claim stays AWAITING_ASSESSOR, lifecycleAfter.state is ${JSON.stringify(rec.lifecycleAfter?.state)}`));
        }
        if (!nonEmpty(rec.statusBefore) || rec.statusBefore !== rec.statusAfter) {
            r.fails.push(afterLive(label, `stored status before ${JSON.stringify(rec.statusBefore)} and after ${JSON.stringify(rec.statusAfter)} must be equal (a decision is audit only)`));
        }
        if (!('accidentStatusBefore' in rec) || rec.accidentStatusBefore !== rec.accidentStatusAfter) {
            r.fails.push(afterLive(label, `accident status before ${JSON.stringify(rec.accidentStatusBefore)} and after ${JSON.stringify(rec.accidentStatusAfter)} must both be recorded and equal`));
        }
        if (want.decision === 'APPROVED' && ['UNCONFIRMED', 'DISPUTED'].includes(rec.accidentStatusBefore)) {
            r.fails.push(afterLive(label, `Approve on an accident that is ${rec.accidentStatusBefore} (OmniSyn refuses it, 409 ACCIDENT_UNRESOLVED)`));
        }
        const need = ACCIDENT_BEFORE[fee.id];
        if (need !== undefined && rec.accidentStatusBefore !== need) {
            r.fails.push(afterLive(label, `accident status when the insurer decides is ${JSON.stringify(rec.accidentStatusBefore)}, expected ${need}`));
        }
        if (!hasSecond(fee)) {
            if (rec.secondApprovalsPosted !== 0 || (rec.secondApproval !== undefined && rec.secondApproval !== null)) {
                r.fails.push(afterLive(label, `no second approval planned, secondApprovalsPosted ${JSON.stringify(rec.secondApprovalsPosted)}, secondApproval ${JSON.stringify(rec.secondApproval)}`));
            }
            continue;
        }
        ns++;
        const sa = rec.secondApproval;
        const sp = fee.secondApproval;
        if (rec.secondApprovalsPosted !== 1) {
            r.fails.push(afterLive(label, `secondApprovalsPosted is ${JSON.stringify(rec.secondApprovalsPosted)}, expected 1`));
        }
        if (!sa || typeof sa !== 'object') {
            r.fails.push(afterLive(label, `secondApproval is ${JSON.stringify(sa)}, expected the recorded second approval`));
            continue;
        }
        if (sa.decision !== sp.decision || sa.reason !== sp.reason) {
            r.fails.push(afterLive(label, `secondApproval ${JSON.stringify({ decision: sa.decision, reason: sa.reason })} differs from scenarios.json ${JSON.stringify(sp)}`));
        }
        if (sa.user !== SECOND_APPROVER) {
            r.fails.push(afterLive(label, `secondApproval.user ${JSON.stringify(sa.user)}, expected the configured second approver ${SECOND_APPROVER}`));
        }
        if (sa.firstDecider !== FIRST_DECIDER || sa.user === sa.firstDecider) {
            r.fails.push(afterLive(label, `secondApproval.firstDecider ${JSON.stringify(sa.firstDecider)} must be ${FIRST_DECIDER} and differ from the second approver ${JSON.stringify(sa.user)}`));
        }
        const end = want.decision === 'DECLINED' ? 'REJECTED' : 'SETTLEMENT_INSTRUCTED';
        if (sa.stateAfter !== end || rec.lifecycleAfter?.state !== end) {
            r.fails.push(afterLive(label, `secondApproval.stateAfter ${JSON.stringify(sa.stateAfter)} and lifecycleAfter.state ${JSON.stringify(rec.lifecycleAfter?.state)}, expected ${end} after a ${want.decision} first decision`));
        }
        if (!nonEmpty(sa.auditRef)) {
            r.fails.push(afterLive(label, `secondApproval.auditRef is ${JSON.stringify(sa.auditRef)}`));
        }
        const types = eventTypes(rec) ?? [];
        const tail = want.decision === 'DECLINED' ? ['SECOND_APPROVAL'] : ['SECOND_APPROVAL', 'SETTLEMENT_INSTRUCTED'];
        if (!same(types.slice(-tail.length), tail)) {
            r.fails.push(afterLive(label, `lifecycleAfter.events end with ${JSON.stringify(types.slice(-tail.length))}, expected ${JSON.stringify(tail)}`));
        }
    }
    if (nd === 0) {
        r.fails.push('no fee row with a claimDecision (scenarios.json has no REFERRED rows with a decision yet)');
    }
    r.notes.push(`${nd} first decisions, ${ns} second approvals checked`);
    return r;
}

// criterion 12: counts over all claim records
export function lc12_counts_over_records() {
    const r = res();
    const sx = sets();
    const recs = claimRecords(r);
    const sum = (k) => recs.reduce((a, x) => a + (typeof x.rec[k] === 'number' ? x.rec[k] : 0), 0);
    const want = { finalisesPosted: sx.F.length, decisionsPosted: sx.D.length, secondApprovalsPosted: sx.S.length, otherWrites: 0 };
    for (const [k, v] of Object.entries(want)) {
        if (sum(k) !== v) {
            r.fails.push(afterLive('claim records', `sum of ${k} is ${sum(k)}, expected ${v}`));
        }
    }
    for (const { rec, label } of recs) {
        for (const k of Object.keys(want)) {
            if (typeof rec[k] !== 'number') {
                r.fails.push(afterLive(label, `${k} is ${JSON.stringify(rec[k])}, expected a number`));
            }
        }
        if (rec.otherWrites !== 0) {
            r.fails.push(afterLive(label, `otherWrites is ${JSON.stringify(rec.otherWrites)}, expected 0`));
        }
        if (typeof rec.decisionsPosted === 'number' && rec.decisionsPosted > 1) {
            r.fails.push(afterLive(label, `${rec.decisionsPosted} first-decision requests, at most one per claim`));
        }
        if (typeof rec.finalisesPosted === 'number' && rec.finalisesPosted > 1) {
            r.fails.push(afterLive(label, `${rec.finalisesPosted} finalise requests, at most one per claim`));
        }
        if (!nonEmpty(rec.statusBefore) || rec.statusBefore !== rec.statusAfter) {
            r.fails.push(afterLive(label, `stored status before ${JSON.stringify(rec.statusBefore)} and after ${JSON.stringify(rec.statusAfter)} must be equal (no lifecycle action changes it)`));
        }
        if (!STATE_NAMES.includes(rec.lifecycleAfter?.state)) {
            r.fails.push(afterLive(label, `lifecycleAfter.state ${JSON.stringify(rec.lifecycleAfter?.state)} is not a lifecycle state`));
        }
        if (!nonEmpty(rec.outputFraming) || !/lifecycle|timeline/i.test(rec.outputFraming)) {
            r.fails.push(afterLive(label, `outputFraming ${JSON.stringify(rec.outputFraming)} must say the output picture is framed on the Lifecycle card`));
        }
    }
    // audit refs of different claims never collide
    const refs = new Map();
    for (const { rec, row } of recs) {
        for (const ref of [rec.finalise?.stampAuditRef, rec.secondApproval?.auditRef]) {
            if (nonEmpty(ref)) {
                refs.set(ref, [...(refs.get(ref) ?? []), row.id]);
            }
        }
    }
    for (const [ref, ids] of refs) {
        if (ids.length > 1) {
            r.fails.push(`audit ref ${ref} belongs to more than one claim step: ${ids.join(', ')}`);
        }
    }
    r.notes.push(`F=${sx.F.length}, decisions=${sx.D.length}, S=${sx.S.length}`);
    return r;
}

// ---------------------------------------------------------------- criterion 13: audit and queue after the decisions
export function l10_audit_after_decisions() {
    const r = res();
    const obs = obsMap();
    const lay = layout();
    const sx = sets();
    if (!lay.audit) {
        r.fails.push('no audit-after-decisions row in scenarios.json');
        return r;
    }
    const rec = obs.get(lay.audit.id);
    if (!rec) {
        r.fails.push(`step ${lay.audit.n} (${lay.audit.id}): no observed record`);
        return r;
    }
    const id = lay.audit.id;
    if (rec.screen !== 3 || rec.group !== L_GROUP) {
        r.fails.push(`${id}: screen/group ${rec.screen}/${rec.group}, expected 3/${L_GROUP}`);
    }
    if (!nonEmpty(rec.chain)) {
        r.fails.push(`${id}: no chain status recorded (chain)`);
    }
    for (const k of ['decisionsPosted', 'otherWrites']) {
        if (rec[k] !== 0) {
            r.fails.push(`${id}: ${k} is ${JSON.stringify(rec[k])}, expected 0 (read only)`);
        }
    }
    const tally = { APPROVED: 0, HELD: 0, DECLINED: 0 };
    sx.D.forEach((f) => { tally[f.claimDecision.decision] = (tally[f.claimDecision.decision] ?? 0) + 1; });
    const want = {
        CLAIM_FINALISED: sx.F.length,
        SECOND_APPROVAL_CONFIRMED: sx.S.length,
        ADJUDICATION_APPROVED: tally.APPROVED,
        ADJUDICATION_HELD: tally.HELD,
        ADJUDICATION_DECLINED: tally.DECLINED,
        HITL_APPROVED: 2,
        HITL_DECLINED: 2,
    };
    for (const [k, n] of Object.entries(want)) {
        const got = rec.counts?.[k] ?? 0;
        if (got !== n || (n > 0 && rec.counts?.[k] === undefined)) {
            r.fails.push(afterLive(id, `counts.${k} is ${JSON.stringify(rec.counts?.[k])}, expected ${n}`));
        }
    }
    for (const k of Object.keys(rec.counts ?? {})) {
        if (!(k in want)) {
            r.fails.push(`${id}: counts has the unexpected key ${k}`);
        }
    }
    if (rec.adjudicationRows !== sx.D.length) {
        r.fails.push(afterLive(id, `adjudicationRows is ${JSON.stringify(rec.adjudicationRows)}, expected ${sx.D.length} (one per decision row)`));
    }
    const list = rec.adjudications;
    if (!Array.isArray(list) || list.length !== sx.D.length) {
        r.fails.push(afterLive(id, `adjudications has ${Array.isArray(list) ? list.length : JSON.stringify(list)} entries, expected ${sx.D.length}`));
        return r;
    }
    const seenStep = new Set();
    const seenClaim = new Set();
    const seenAudit = new Set();
    for (const { fee, row } of lay.claim.filter(({ fee: f }) => isDecided(f))) {
        const d = obs.get(row.id);
        const a = list.find((x) => x.stepId === row.id);
        if (!a) {
            r.fails.push(`${id}: no adjudications entry for ${row.id}`);
            continue;
        }
        if (a.found !== true) {
            r.fails.push(`${id}: ${row.id} found is ${JSON.stringify(a.found)}, expected true`);
        }
        if (!nonEmpty(a.auditRef) || a.auditRef !== d?.auditRef) {
            r.fails.push(`${id}: ${row.id} auditRef ${JSON.stringify(a.auditRef)} differs from the decision row's ${JSON.stringify(d?.auditRef)}`);
        }
        if (a.decision !== fee.claimDecision.decision) {
            r.fails.push(`${id}: ${row.id} decision ${JSON.stringify(a.decision)}, expected ${fee.claimDecision.decision}`);
        }
        if (a.claimRef !== d?.claimRef) {
            r.fails.push(`${id}: ${row.id} claimRef ${JSON.stringify(a.claimRef)} differs from the decision row's ${JSON.stringify(d?.claimRef)}`);
        }
        if (a.scenario !== fee.id) {
            r.fails.push(`${id}: ${row.id} scenario ${JSON.stringify(a.scenario)}, expected ${fee.id}`);
        }
        if (a.actorUser !== FIRST_DECIDER) {
            r.fails.push(`${id}: ${row.id} actorUser ${JSON.stringify(a.actorUser)}, expected ${FIRST_DECIDER}`);
        }
        seenStep.add(a.stepId);
        seenClaim.add(a.claimRef);
        seenAudit.add(a.auditRef);
    }
    if (seenStep.size !== sx.D.length || seenClaim.size !== sx.D.length || seenAudit.size !== sx.D.length) {
        r.fails.push(`${id}: not one adjudication per claim (${seenStep.size} steps, ${seenClaim.size} claims, ${seenAudit.size} audit refs for ${sx.D.length} decisions)`);
    }
    return r;
}

const TASK_REF = /^HITL-\d{8}-\d{4}$/;

export function l11_queue_after_decisions() {
    const r = res();
    const obs = obsMap();
    const lay = layout();
    if (!lay.queue) {
        r.fails.push('no queue-after-decisions row in scenarios.json');
        return r;
    }
    const rec = obs.get(lay.queue.id);
    if (!rec) {
        r.fails.push(`step ${lay.queue.n} (${lay.queue.id}): no observed record`);
        return r;
    }
    const id = lay.queue.id;
    if (rec.screen !== 6 || rec.group !== L_GROUP) {
        r.fails.push(`${id}: screen/group ${rec.screen}/${rec.group}, expected 6/${L_GROUP}`);
    }
    if (rec.decisionsPosted !== 0) {
        r.fails.push(`${id}: decisionsPosted is ${JSON.stringify(rec.decisionsPosted)}, expected 0 (read only)`);
    }
    if (rec.otherWrites !== 0) {
        r.fails.push(`${id}: otherWrites is ${JSON.stringify(rec.otherWrites)}, expected 0`);
    }
    if (!Array.isArray(rec.decidedStillPending) || rec.decidedStillPending.length !== 0) {
        r.fails.push(`${id}: decidedStillPending is ${JSON.stringify(rec.decidedStillPending)}, expected an empty array`);
    }
    const decidedRecorded = Array.isArray(rec.decidedTasks) ? rec.decidedTasks : [];
    if (decidedRecorded.length !== TASKS.length) {
        r.fails.push(`${id}: decidedTasks has ${decidedRecorded.length} entries, expected ${TASKS.length}`);
    }
    // Clean-database plan 2.2 row 8: the four tasks of the run are decided and nothing else was ever pending, so the queue is empty.
    for (const old of ['seededSiblingsPending', 'seededSiblingsStillPending', 'accidentOfTask']) {
        if (old in rec) {
            r.fails.push(`${id}: the record still carries the old field ${old} (dropped, plan section 4)`);
        }
    }
    if (rec.pendingTasks !== 0) {
        r.fails.push(`${id}: pendingTasks is ${JSON.stringify(rec.pendingTasks)}, expected the number 0 (every task of the run is decided, no seeded task exists)`);
    }
    if (!Array.isArray(rec.pendingTaskRefs) || rec.pendingTaskRefs.length !== 0) {
        r.fails.push(`${id}: pendingTaskRefs is ${JSON.stringify(rec.pendingTaskRefs)}, expected an empty array`);
    }
    const pendingList = Array.isArray(rec.pendingTaskRefs) ? rec.pendingTaskRefs.map((x) => (typeof x === 'string' ? x : x?.taskRef)) : [];
    const kp = rec.kpis ?? {};
    if (String(kp.pendingDecisions) !== '0') {
        r.fails.push(`${id}: kpis.pendingDecisions is ${JSON.stringify(kp.pendingDecisions)}, expected 0`);
    }
    if (typeof kp.decidedInWindow !== 'number' || kp.decidedInWindow !== decidedRecorded.length) {
        r.fails.push(`${id}: kpis.decidedInWindow is ${JSON.stringify(kp.decidedInWindow)}, expected the number ${decidedRecorded.length} (the tasks decided in steps 22, 29, 31)`);
    }
    if (!Number.isInteger(kp.windowDays) || kp.windowDays <= 0) {
        r.fails.push(`${id}: kpis.windowDays is ${JSON.stringify(kp.windowDays)}, expected a positive integer number of days`);
    }
    if (!/Nothing is held\./.test(String(kp.heldBreakdown))) {
        r.fails.push(`${id}: kpis.heldBreakdown is ${JSON.stringify(kp.heldBreakdown)}, expected the sub text "Nothing is held."`);
    }
    if (!/Nothing is waiting on a person\./.test(String(rec.emptyMessage))) {
        r.fails.push(`${id}: emptyMessage is ${JSON.stringify(rec.emptyMessage)}, expected "Nothing is waiting on a person."`);
    }
    const decidedRefs = [];
    for (const t of TASKS) {
        const step = scenarioSteps().find((x) => x.n === t.step);
        const tk = (obs.get(step?.id)?.tasks ?? []).find((x) => x.accidentRef === t.accidentRef);
        const here = decidedRecorded.find((x) => x.scenario === t.scenario);
        if (!tk || !TASK_REF.test(tk.taskRef ?? '')) {
            r.fails.push(`${id}: step ${t.step} records no taskRef for ${t.accidentRef}, the queue cannot be compared`);
            continue;
        }
        decidedRefs.push(tk.taskRef);
        if (!here) {
            r.fails.push(`${id}: decidedTasks has no entry for ${t.scenario}`);
            continue;
        }
        if (here.taskRef !== tk.taskRef) {
            r.fails.push(`${id}: decidedTasks ${t.scenario} is ${here.taskRef}, step ${t.step} decided ${tk.taskRef}`);
        }
        if (here.taskType !== t.type) {
            r.fails.push(`${id}: decidedTasks ${t.scenario} taskType ${here.taskType}, expected ${t.type}`);
        }
        if (here.decision !== t.state) {
            r.fails.push(`${id}: decidedTasks ${t.scenario} decision ${here.decision}, expected ${t.state}`);
        }
        if (!nonEmpty(here.decidedBy)) {
            r.fails.push(`${id}: decidedTasks ${t.scenario} records no decidedBy`);
        }
        if (pendingList.includes(tk.taskRef)) {
            r.fails.push(`${id}: the decided task ${tk.taskRef} (${t.scenario}) is listed as pending`);
        }
        // the decision step recorded no other pending task of the accident, so none can be pending now
        if (!Array.isArray(tk.otherPendingTasksOfAccident) || tk.otherPendingTasksOfAccident.length !== 0) {
            r.fails.push(`${id}: step ${t.step} recorded ${JSON.stringify(tk.otherPendingTasksOfAccident)} as other pending tasks of ${t.accidentRef}, expected an empty array on a database with no demo history`);
        }
    }
    if (new Set(decidedRefs).size !== decidedRefs.length) {
        r.fails.push(`${id}: the four decided task refs are not distinct: ${decidedRefs}`);
    }
    return r;
}

// ---------------------------------------------------------------- criterion 12: pictures
export function l12_pictures() {
    const r = res();
    const all = scenarioSteps();
    const want = totalWanted(all);
    if (all.length !== want) {
        r.fails.push(`scenarios.json has ${all.length} steps, expected ${want} (78 + N + 2)`);
    }
    const plan = printoutPlan(observedRecords(), all);
    const expectedNames = new Set();
    for (const s of all) {
        for (const k of ['input', 'output']) {
            expectedNames.add(`${s.n}-${s.slug}-${k}.png`);
        }
    }
    plan.need.forEach((x) => expectedNames.add(x.file));
    const files = existsSync(SHOTS) ? readdirSync(SHOTS).filter((f) => f.endsWith('.png')) : [];
    if (files.length !== 2 * want + plan.need.length) {
        r.fails.push(`screenshots/ holds ${files.length} PNGs, expected 2 x ${want} + ${plan.need.length} printouts = ${2 * want + plan.need.length}`);
    }
    for (const f of expectedNames) {
        if (!files.includes(f)) {
            r.fails.push(`screenshots/${f} is missing`);
        }
    }
    for (const f of files) {
        if (!expectedNames.has(f)) {
            r.fails.push(`screenshots/${f} is not a step picture or printout of the plan`);
        }
        const info = pngInfo(join(SHOTS, f));
        if (!info.ok) {
            r.fails.push(`screenshots/${f}: invalid PNG (${info.why})`);
        } else if (info.size > MAX_PNG_BYTES) {
            r.fails.push(`screenshots/${f}: ${info.size} bytes, over 400 KiB`);
        }
    }
    const dd = existsSync(DROPDOWN_SHOTS) ? readdirSync(DROPDOWN_SHOTS).filter((f) => f.endsWith('.png')).length : 0;
    if (dd !== 5) {
        r.fails.push(`screenshots-dropdown/ holds ${dd} PNGs, expected 5`);
    }
    return r;
}

// ---------------------------------------------------------------- criterion 13: README
function sectionOfStep(n) {
    return steps().find((s) => s.n === n)?.body ?? '';
}

export function l13_readme() {
    const r = res();
    const src = text(README);
    const all = scenarioSteps();
    const lay = layout(all);
    const obs = obsMap();
    const st = steps();
    if (st.length !== all.length) {
        r.fails.push(`README has ${st.length} "### Step NN" headings, scenarios.json has ${all.length} steps`);
    }
    // one heading per step, in the pair order of plan section 3 (each claim view stands next to its fee step)
    const order = pairOrder().map((n) => ({ n: String(n).padStart(2, '0') }));
    st.forEach((s, i) => {
        if (s.n !== order[i]?.n) {
            r.fails.push(`README step order: position ${i + 1} is step ${s.n}, expected step ${order[i]?.n}`);
        }
    });
    // heading of group L: the overview, directly before A (the reader's note stands before it); no step heading stands under it
    const lines = src.split('\n');
    const at = (re) => lines.findIndex((l) => re.test(l));
    const iL = at(/^## L\. /);
    const iA = at(/^## A\. /);
    const iEnd = lines.findIndex((l, i) => i > iL && /^## /.test(l));
    if (iL < 0) {
        r.fails.push('README has no "## L." heading (group L, the insurer in OmniSyn)');
    } else if (!(iA > iL && iEnd === iA)) {
        r.fails.push(`## L. is at line ${iL + 1}, the next H2 is at line ${iEnd + 1}; it must be the overview directly before ## A. (${iA + 1})`);
    }
    if (lines.filter((l) => /^## L\. /.test(l)).length > 1) {
        r.fails.push('more than one "## L." heading');
    }
    const h2Line = (lineNo) => {
        for (let i = lineNo; i >= 0; i--) {
            if (/^## /.test(lines[i])) {
                return lines[i];
            }
        }
        return '';
    };
    const whole = pairBlocks().filter((b) => b.kind === 'whole').flatMap((b) => b.s);
    for (const row of lay.l) {
        const h = lines.findIndex((l) => l.startsWith(`### Step ${row.n}: `));
        const partner = pairBlocks().find((b) => b.kind !== 'whole' && b.s.includes(Number(row.n)))?.o[0];
        const placedUnder = h2Line(h);
        if (iL >= 0 && h > iL && h < iEnd) {
            r.fails.push(`step ${row.n} (${row.id}) heading (line ${h + 1}) is under ## L., the overview that holds no steps`);
        } else if (whole.includes(Number(row.n))) {
            if (placedUnder !== '## OmniSyn after the whole run') {
                r.fails.push(`step ${row.n} (${row.id}) heading (line ${h + 1}) is under ${JSON.stringify(placedUnder)}, expected "## OmniSyn after the whole run"`);
            }
        } else {
            const pLine = lines.findIndex((l) => l.startsWith(`### Step ${String(partner).padStart(2, '0')}: `));
            if (partner === undefined || h2Line(pLine) !== placedUnder) {
                r.fails.push(`step ${row.n} (${row.id}) heading (line ${h + 1}) is under ${JSON.stringify(placedUnder)}, its OpenEMR partner step ${partner} is under ${JSON.stringify(h2Line(pLine))}`);
            }
        }
        for (const k of ['input', 'output']) {
            if (!sectionOfStep(row.n).includes(`](screenshots/${row.n}-${row.slug}-${k}.png)`)) {
                r.fails.push(`step ${row.n}: the ${k} picture is not shown in its section`);
            }
        }
    }
    // the table "Every claim as the insurer sees it": one row per fee scenario with token, claim, decision, reason and audit ref
    const tAt = lines.findIndex((l) => /Every claim as the insurer sees it/.test(l));
    if (tAt < 0) {
        r.fails.push('README has no table "Every claim as the insurer sees it"');
    } else {
        const rows = [];
        let i = tAt + 1;
        while (i < lines.length && !/^\|/.test(lines[i]) && i < tAt + 6) {
            i++;
        }
        const head = lines[i];
        for (let j = i + 2; j < lines.length && /^\|/.test(lines[j]); j++) {
            rows.push(lines[j]);
        }
        if (!head || !/^\|/.test(head)) {
            r.fails.push('"Every claim as the insurer sees it" is not followed by a table');
        }
        if (rows.length !== lay.fee.length) {
            r.fails.push(`the table "Every claim as the insurer sees it" has ${rows.length} rows, expected ${lay.fee.length} (one per fee scenario)`);
        }
        for (const name of ['Finalised by', 'Route', 'Decision', 'Second approval', 'End state']) {
            if (!head || cells(head).findIndex((c) => c.toLowerCase() === name.toLowerCase()) < 0) {
                r.fails.push(`the table "Every claim as the insurer sees it" has no column "${name}" (header: ${head ? cells(head).join(' | ') : 'none'})`);
            }
        }
        for (const { fee, row } of lay.claim) {
            const rec = obs.get(row?.id);
            const mine = rows.filter((x) => cells(x).some((c) => c === fee.id || c.includes(`${fee.id} `) || c.startsWith(`${fee.id}:`) || c === `**${fee.id}**`));
            if (mine.length !== 1) {
                r.fails.push(`the table has ${mine.length} rows for ${fee.id}, expected 1`);
                continue;
            }
            const line = mine[0];
            for (const [what, v] of [['token', rec?.searchedBy], ['claim reference', rec?.claimRef]]) {
                if (!nonEmpty(v) || !line.includes(v)) {
                    r.fails.push(`the table row of ${fee.id} lacks the ${what} ${JSON.stringify(v)}`);
                }
            }
            if (isDecided(fee)) {
                for (const [what, v] of [['reason', fee.claimDecision?.reason], ['audit ref', rec?.auditRef]]) {
                    if (!nonEmpty(v) || !line.includes(v)) {
                        r.fails.push(`the table row of ${fee.id} lacks the ${what} ${JSON.stringify(v)}`);
                    }
                }
            }
            // lifecycle columns (plan 2.3): Finalised by, Route, Decision, Second approval, End state
            const col = (name) => cells(head).findIndex((c) => c.toLowerCase() === name.toLowerCase());
            const cs = cells(line);
            const lcv = lifecycleOf(fee);
            const flat = (v) => String(v ?? '').toLowerCase().replace(/[^a-z0-9]/g, '');
            if (col('End state') >= 0 && lcv && !flat(cs[col('End state')]).includes(flat(lcv.endState))) {
                r.fails.push(`the table row of ${fee.id}: End state cell ${JSON.stringify(cs[col('End state')])} lacks ${lcv.endState}`);
            }
            if (col('Route') >= 0 && lcv?.route && !flat(cs[col('Route')]).includes(flat(lcv.route))) {
                r.fails.push(`the table row of ${fee.id}: Route cell ${JSON.stringify(cs[col('Route')])} lacks ${lcv.route}`);
            }
            if (col('Finalised by') >= 0 && lcv) {
                const has = cs[col('Finalised by')].includes(FINALISER);
                if (has !== (lcv.finalise === true)) {
                    r.fails.push(`the table row of ${fee.id}: Finalised by cell ${JSON.stringify(cs[col('Finalised by')])} ${has ? 'names' : 'does not name'} ${FINALISER}, finalise is ${lcv.finalise}`);
                }
            }
            if (col('Decision') >= 0) {
                const dc = cs[col('Decision')].toLowerCase();
                const word = { APPROVED: 'approv', HELD: /hold|held/, DECLINED: 'declin' }[fee.claimDecision?.decision];
                const ok = word === undefined ? !/approv|hold|held|declin/.test(dc) : typeof word === 'string' ? dc.includes(word) : word.test(dc);
                if (!ok) {
                    r.fails.push(`the table row of ${fee.id}: Decision cell ${JSON.stringify(cs[col('Decision')])} does not match claimDecision ${JSON.stringify(fee.claimDecision?.decision ?? null)}`);
                }
            }
            if (col('Second approval') >= 0) {
                const sc = cs[col('Second approval')];
                const shows = sc.includes(SECOND_APPROVER) || /confirm/i.test(sc);
                if (hasSecond(fee) && !shows) {
                    r.fails.push(`the table row of ${fee.id}: Second approval cell ${JSON.stringify(sc)} does not show the planned second approval by ${SECOND_APPROVER}`);
                }
                if (!hasSecond(fee) && shows) {
                    r.fails.push(`the table row of ${fee.id}: Second approval cell ${JSON.stringify(sc)} shows an approval the row does not have`);
                }
            }
        }
    }
    // each fee step links to its insurer-view step, in the sentence that says how the insurer finds the claim
    for (const { fee, row } of lay.claim) {
        const body = sectionOfStep(fee.n);
        const sentences = body.split('\n').filter((l) => /\binsurer\b/i.test(l) && /\bstep \d+/.test(l));
        const linked = sentences.flatMap((l) => [...l.matchAll(/\bstep (\d+)/g)].map((m) => m[1]));
        if (!row || !linked.includes(row.n)) {
            r.fails.push(`README step ${fee.n} (${fee.id}) does not say that the insurer finds the claim in step ${row?.n} (insurer sentences name steps [${linked}])`);
        } else if (linked.some((x) => x !== row.n)) {
            r.fails.push(`README step ${fee.n} (${fee.id}) names another step than ${row.n} in its insurer sentences: [${linked}]`);
        }
        if (!/insurer finds the claim|insurer view/i.test(body)) {
            r.fails.push(`README step ${fee.n} (${fee.id}) has no insurer-view sentence`);
        }
    }
    // steps 22, 29, 31 state the answers and reasons
    for (const t of TASKS) {
        const body = sectionOfStep(t.step);
        if (!body.includes(t.answer)) {
            r.fails.push(`README step ${t.step} does not state the answer "${t.answer}" of ${t.scenario}`);
        }
        if (!body.includes(t.reason)) {
            r.fails.push(`README step ${t.step} does not state the reason of ${t.scenario}: "${t.reason}"`);
        }
    }
    // the statements
    const need = [
        [/Decisions are posted only in steps 22, 29 and 31 \(Screen 6 tasks\) and in the group L claim steps[^.]*Screen 4[^.]*\./, 'a sentence "Decisions are posted only in steps 22, 29 and 31 (Screen 6 tasks) and in the group L claim steps ... (Screen 4) ..." (the wording after "claim steps" may follow the lifecycle)'],
        [/Steps 75 to 78 post no decision/, 'the sentence "Steps 75 to 78 post no decision"'],
        [/for g in H J A B I C D E G L F/, 'the run command "for g in H J A B I C D E G L F"'],
        [/Patient token/, 'the "Patient token" box of the bill'],
        [/audit only/i, 'that a claim decision is audit only'],
    ];
    for (const [re, what] of need) {
        if (!re.test(src)) {
            r.fails.push(`README lacks ${what}`);
        }
    }
    return r;
}

// ---------------------------------------------------------------- static: group registration and the second-run guard
export function l_capture_static() {
    const r = res();
    const cap = text(join(CAPTURE, 'capture.mjs'));
    const code = cap.replace(/^\s*(\*|\/\/|\/\*).*$/gm, '');
    const listOf = (name) => new RegExp(`const ${name} = \\[([^\\]]*)\\]`).exec(code)?.[1].match(/'[A-Z]'/g)?.map((x) => x[1]) ?? [];
    const go = listOf('GROUP_ORDER');
    const idx = (g) => go.indexOf(g);
    if (!(idx('G') >= 0 && idx('L') > idx('G') && idx('K') > idx('L') && idx('F') > idx('K'))) {
        r.fails.push(`GROUP_ORDER is [${go}], the plan's order is ... G L K F`);
    }
    for (const name of ['OUT_OF_FILE_ORDER', 'BACKOFFICE_GROUPS', 'APPENDED_GROUPS']) {
        if (!listOf(name).includes(L_GROUP)) {
            r.fails.push(`${name} [${listOf(name)}] lacks ${L_GROUP}`);
        }
    }
    if (/const DEFAULT_GROUPS\s*=\s*GROUP_ORDER\.filter\(\(g\)\s*=>\s*g\s*!==\s*'K'\)/.test(code) === false) {
        r.fails.push("DEFAULT_GROUPS is no longer GROUP_ORDER without 'K' (L runs by default, K only on its own pair)");
    }
    // lifecycle: pre-flight on the state of every claim before the first write, finalise by API request, second approval (plan 2.3, criterion 17)
    const lifeCode = `${code}\n${text(join(CAPTURE, 'omnisyn-web.mjs')).replace(/^\s*(\*|\/\/|\/\*).*$/gm, '')}`;
    for (const [re, what] of [
        [/'CHECKED'|"CHECKED"|\bCHECKED\b/, 'the CHECKED state the pre-flight requires before any write (a second run on the same pair stops there)'],
        [/allowed_next/, 'the allowed_next entries of the claim JSON (FINALISE and DECIDE) that the pre-flight and the missing-form message read'],
        [/\/finalise/, 'the POST /api/claims/<ref>/finalise request'],
        [/x-omnisyn-csrf/i, 'the x-omnisyn-csrf header of the finalise request'],
        [/second-approval/, 'the second-approval answer the capture waits for'],
        [/OMNISYN_WEB_FINALISE_USER/, 'OMNISYN_WEB_FINALISE_USER'],
        [/OMNISYN_WEB_SECOND_USER/, 'OMNISYN_WEB_SECOND_USER'],
    ]) {
        if (!re.test(lifeCode)) {
            r.fails.push(`capture.mjs and omnisyn-web.mjs lack ${what}`);
        }
    }
    if (/role lacks s4\.adjudicate/i.test(cap + text(join(CAPTURE, 'omnisyn-web.mjs')))) {
        r.fails.push('the capture still blames "role lacks s4.adjudicate" for a missing decision form (the cause is the lifecycle state)');
    }
    // group K keeps its own functions: none of them is shared with group L
    for (const kfn of ['runGroupK', 'runClaimsListStep', 'runClaimDetailStep', 'runQueueHeldStep', 'runAuditValidationsStep']) {
        if (!new RegExp(`function ${kfn}\\b`).test(code)) {
            r.fails.push(`capture.mjs lost the group K function ${kfn}`);
        }
    }
    for (const lfn of ['runGroupL', 'runClaimViewStep', 'runQueueAfterStep', 'runAuditAfterStep']) {
        if (!new RegExp(`function ${lfn}\\b`).test(code)) {
            r.fails.push(`capture.mjs has no separate function ${lfn} for group L`);
        }
    }
    return r;
}

export const L_CHECKS = [
    ['L 1, 5', 'checks-l.mjs:l1_capture_check', l1_capture_check],
    ['L 1', 'checks-l.mjs:l1_first_rows_unchanged', l1_first_rows_unchanged],
    ['L 2, 3', 'checks-l.mjs:l2_rows', l2_rows],
    ['L 4', 'checks-l.mjs:l4_old_counts_gone', l4_old_counts_gone],
    ['L 5', 'checks-l.mjs:l5_usage_text', l5_usage_text],
    ['L task 3', 'checks-l.mjs:l3_task_decisions_in_scenarios', l3_task_decisions_in_scenarios],
    ['L task 5', 'checks-l.mjs:l5_task_records', l5_task_records],
    ['L 7 (token)', 'checks-l.mjs:l7_token_on_printout', l7_token_on_printout],
    ['L claim views', 'checks-l.mjs:l8_claim_views', l8_claim_views],
    ['L 7 (live)', 'checks-l.mjs:lc7_not_finalisable_records', lc7_not_finalisable_records],
    ['L 8, 9 (live)', 'checks-l.mjs:lc8_finalised_records', lc8_finalised_records],
    ['L 10, 11 (live)', 'checks-l.mjs:lc10_decisions_and_second_approvals', lc10_decisions_and_second_approvals],
    ['L 12 (live)', 'checks-l.mjs:lc12_counts_over_records', lc12_counts_over_records],
    ['L 13 (live)', 'checks-l.mjs:l10_audit_after_decisions', l10_audit_after_decisions],
    ['L queue', 'checks-l.mjs:l11_queue_after_decisions', l11_queue_after_decisions],
    ['L 14', 'checks-l.mjs:l12_pictures', l12_pictures],
    ['L README', 'checks-l.mjs:l13_readme', l13_readme],
    ['L 15 (README)', 'checks-l.mjs:l15_readme_lifecycle_text', l15_readme_lifecycle_text],
    ['L 17 (static)', 'checks-l.mjs:l_capture_static', l_capture_static],
];
