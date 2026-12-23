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
import {
    README, SHOTS, DROPDOWN_SHOTS, CAPTURE, text, steps, cells,
    scenarioSteps, observedRecords, K_END, L_GROUP, K_GROUP, lRows, pngInfo, printoutPlan, skipReasonOf,
} from './lib.mjs';

const MAX_PNG_BYTES = 400 * 1024;
const SYNTHETIC = '(synthetic data)';

/**
 * The decision of every non-CLEARED fee scenario (plan section 2.3). The key set of the three lists is the set of fee rows
 * whose expected status is not CLEARED; the counts are 12 / 10 / 11.
 */
const PLANNED = {
    APPROVED: ['S34', 'S18', 'S03', 'S07', 'S11', 'S15', 'S21', 'S28', 'S30', 'S31', 'S36', 'S40'],
    HELD: ['S08', 'ERR-18', 'UNPRICED', 'S10', 'S16', 'S24', 'S29', 'S42', 'S45', 'S48'],
    DECLINED: ['S02', 'ERR-15', 'ERR-25', 'S38', 'S39', 'S13', 'S17', 'S20', 'S47', 'S25', 'S37'],
};
const CLEARED_PLANNED = ['S01', 'S12', 'S44', 'S33', 'S35', 'S22', 'S26', 'S04', 'S05', 'S06', 'S09', 'S14', 'S19', 'S23', 'S27', 'S32', 'S43', 'S46'];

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

function isDecided(fee) {
    return fee.expected?.status !== undefined && fee.expected.status !== 'CLEARED';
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

// ---------------------------------------------------------------- criterion 1: capture.mjs --check
export function l1_capture_check() {
    const r = res();
    const all = scenarioSteps();
    try {
        const out = execFileSync(process.execPath, [join(CAPTURE, 'capture.mjs'), '--check'], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], cwd: CAPTURE });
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
    // claim decisions: present exactly on the non-CLEARED fee rows, with the planned decision and a synthetic reason
    const counts = { APPROVED: 0, HELD: 0, DECLINED: 0 };
    let decided = 0;
    for (const f of lay.fee) {
        const cd = f.claimDecision;
        if (!isDecided(f)) {
            if (cd !== undefined && cd !== null) {
                r.fails.push(`${f.id} (expected ${f.expected?.status}): a CLEARED row must carry no claimDecision, it has ${JSON.stringify(cd)}`);
            }
            if (!CLEARED_PLANNED.includes(f.id)) {
                r.fails.push(`${f.id} is CLEARED in scenarios.json but not in the plan's list of 18 visual-check scenarios`);
            }
            continue;
        }
        decided++;
        if (!cd || typeof cd !== 'object') {
            r.fails.push(`${f.id} (expected ${f.expected?.status}): no claimDecision (every non-CLEARED fee row needs one)`);
            continue;
        }
        if (!['APPROVED', 'HELD', 'DECLINED'].includes(cd.decision)) {
            r.fails.push(`${f.id}: claimDecision.decision ${JSON.stringify(cd.decision)} is not APPROVED, HELD or DECLINED`);
            continue;
        }
        counts[cd.decision]++;
        if (!nonEmpty(cd.reason) || !cd.reason.trim().endsWith(SYNTHETIC) || cd.reason.length > 500) {
            r.fails.push(`${f.id}: claimDecision.reason must be 1 to 500 characters and end with "${SYNTHETIC}": ${JSON.stringify(cd.reason)}`);
        }
        const planned = Object.entries(PLANNED).find(([, ids2]) => ids2.includes(f.id))?.[0];
        if (planned === undefined) {
            r.fails.push(`${f.id} has a claimDecision but is not in the plan's decision table (section 2.3)`);
        } else if (planned !== cd.decision) {
            r.fails.push(`${f.id}: claimDecision ${cd.decision}, the plan says ${planned}`);
        }
    }
    const plannedAll = Object.values(PLANNED).flat();
    for (const id of plannedAll) {
        if (!lay.fee.some((f) => f.id === id)) {
            r.fails.push(`the plan decides ${id} but scenarios.json has no fee row ${id}`);
        }
    }
    if (decided !== plannedAll.length) {
        r.fails.push(`${decided} non-CLEARED fee rows, the plan decides ${plannedAll.length}`);
    }
    if (`${counts.APPROVED}/${counts.HELD}/${counts.DECLINED}` !== '12/10/11') {
        r.fails.push(`claim decisions are ${counts.APPROVED} APPROVED / ${counts.HELD} HELD / ${counts.DECLINED} DECLINED, expected 12 / 10 / 11`);
    }
    r.notes.push(`${lay.l.length} group L rows for ${n} fee rows; ${decided} decisions ${counts.APPROVED}/${counts.HELD}/${counts.DECLINED}`);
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
        if (!Array.isArray(tk.seededSiblingsPending)) {
            r.fails.push(`${where}: seededSiblingsPending is not recorded as an array (an empty array is allowed)`);
        } else if (tk.seededSiblingsPending.some((x) => (typeof x === 'string' ? x : x?.taskRef) === tk.taskRef)) {
            r.fails.push(`${where}: the decided task ${tk.taskRef} is listed among the seeded siblings, the walkthrough decided a seeded task`);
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

export function l9_claim_decisions() {
    const r = res();
    const obs = obsMap();
    const lay = layout();
    if (lay.l.length === 0) {
        r.fails.push(`no group L rows in scenarios.json (steps after ${K_END})`);
        return r;
    }
    const claimRefs = new Map();
    const auditRefs = new Map();
    let posted = 0;
    for (const { fee, row } of lay.claim) {
        if (!row) {
            continue;
        }
        const label = `step ${row.n} (${row.id})`;
        const rec = obs.get(row.id);
        const feeRec = obs.get(fee.id);
        if (!rec) {
            r.fails.push(`${label}: no observed record`);
            continue;
        }
        if (rec.otherWrites !== 0) {
            r.fails.push(`${label}: otherWrites is ${JSON.stringify(rec.otherWrites)}, expected 0`);
        }
        if (!isDecided(fee)) {
            // visual check only: no decision control used
            if (rec.claimDecision !== undefined && rec.claimDecision !== null) {
                r.fails.push(`${label}: a CLEARED claim carries claimDecision ${JSON.stringify(rec.claimDecision)}`);
            }
            if (rec.decisionsPosted !== 0) {
                r.fails.push(`${label}: a CLEARED claim posted ${JSON.stringify(rec.decisionsPosted)} decisions, expected 0`);
            }
            if (rec.adjudicationAfter !== undefined && rec.adjudicationAfter !== null) {
                r.fails.push(`${label}: a CLEARED claim shows a recorded decision ${JSON.stringify(rec.adjudicationAfter)}`);
            }
            continue;
        }
        const want = fee.claimDecision;
        const got = rec.claimDecision;
        if (!got || got.decision !== want?.decision || got.reason !== want?.reason) {
            r.fails.push(`${label}: claimDecision ${JSON.stringify(got)}, scenarios.json says ${JSON.stringify(want)}`);
        }
        if (rec.decisionsPosted !== 1) {
            r.fails.push(`${label}: decisionsPosted is ${JSON.stringify(rec.decisionsPosted)}, expected exactly 1`);
        } else {
            posted++;
        }
        if (!nonEmpty(rec.statusBefore) || rec.statusBefore !== rec.statusAfter) {
            r.fails.push(`${label}: stored claim status before ${JSON.stringify(rec.statusBefore)} and after ${JSON.stringify(rec.statusAfter)}: a decision is audit only and must not change it`);
        } else if (rec.statusBefore !== feeRec?.observedStatus) {
            r.fails.push(`${label}: stored status ${rec.statusBefore} differs from the panel status of ${fee.id} (${JSON.stringify(feeRec?.observedStatus)})`);
        }
        if (!('accidentStatusBefore' in rec) || !('accidentStatusAfter' in rec) || rec.accidentStatusBefore !== rec.accidentStatusAfter) {
            r.fails.push(`${label}: accident status before ${JSON.stringify(rec.accidentStatusBefore)} and after ${JSON.stringify(rec.accidentStatusAfter)} must both be recorded and equal`);
        }
        const aa = rec.adjudicationAfter;
        if (!aa || aa.decision !== want?.decision || aa.reason !== want?.reason) {
            r.fails.push(`${label}: adjudicationAfter ${JSON.stringify(aa)}, expected decision ${want?.decision} and the reason of scenarios.json`);
        }
        if (!nonEmpty(rec.auditRef)) {
            r.fails.push(`${label}: no auditRef of the recorded decision`);
        } else {
            auditRefs.set(rec.auditRef, [...(auditRefs.get(rec.auditRef) ?? []), row.id]);
        }
        claimRefs.set(rec.claimRef, [...(claimRefs.get(rec.claimRef) ?? []), row.id]);
        // the gate of OmniSyn: Approve is refused while the live accident is UNCONFIRMED or DISPUTED
        if (want?.decision === 'APPROVED' && ['UNCONFIRMED', 'DISPUTED'].includes(rec.accidentStatusBefore)) {
            r.fails.push(`${label}: Approve on an accident that is ${rec.accidentStatusBefore} (OmniSyn refuses it, 409 ACCIDENT_UNRESOLVED)`);
        }
        const need = ACCIDENT_BEFORE[fee.id];
        if (need !== undefined && rec.accidentStatusBefore !== need) {
            r.fails.push(`${label}: accident status when the insurer decides is ${JSON.stringify(rec.accidentStatusBefore)}, the plan needs ${need} (after the task decisions of steps 22, 29, 31)`);
        }
    }
    for (const [ref, ids] of claimRefs) {
        if (ids.length > 1) {
            r.fails.push(`claim ${ref} is decided by more than one row: ${ids.join(', ')} (one decision per claim)`);
        }
    }
    for (const [ref, ids] of auditRefs) {
        if (ids.length > 1) {
            r.fails.push(`audit ref ${ref} is shown for more than one row: ${ids.join(', ')}`);
        }
    }
    r.notes.push(`${posted} decision rows with exactly one decision posted`);
    return r;
}

// ---------------------------------------------------------------- criteria 10 and 11: audit and queue after the decisions
export function l10_audit_after_decisions() {
    const r = res();
    const obs = obsMap();
    const lay = layout();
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
    const decided = lay.claim.filter(({ fee }) => isDecided(fee));
    const want = { ADJUDICATION_APPROVED: 12, ADJUDICATION_HELD: 10, ADJUDICATION_DECLINED: 11, HITL_APPROVED: 2, HITL_DECLINED: 2 };
    for (const [k, n] of Object.entries(want)) {
        if (rec.counts?.[k] !== n) {
            r.fails.push(`${id}: counts.${k} is ${JSON.stringify(rec.counts?.[k])}, expected ${n}`);
        }
    }
    for (const k of Object.keys(rec.counts ?? {})) {
        if (!(k in want)) {
            r.fails.push(`${id}: counts has the unexpected key ${k}`);
        }
    }
    if (rec.adjudicationRows !== decided.length) {
        r.fails.push(`${id}: adjudicationRows is ${JSON.stringify(rec.adjudicationRows)}, expected ${decided.length} (one per decision row)`);
    }
    const list = rec.adjudications;
    if (!Array.isArray(list) || list.length !== decided.length) {
        r.fails.push(`${id}: adjudications has ${Array.isArray(list) ? list.length : JSON.stringify(list)} entries, expected ${decided.length}`);
        return r;
    }
    const seenStep = new Set();
    const seenClaim = new Set();
    const seenAudit = new Set();
    for (const { fee, row } of decided) {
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
        if (a.decision !== fee.claimDecision?.decision) {
            r.fails.push(`${id}: ${row.id} decision ${JSON.stringify(a.decision)}, expected ${fee.claimDecision?.decision}`);
        }
        if (a.claimRef !== d?.claimRef) {
            r.fails.push(`${id}: ${row.id} claimRef ${JSON.stringify(a.claimRef)} differs from the decision row's ${JSON.stringify(d?.claimRef)}`);
        }
        if (a.scenario !== fee.id) {
            r.fails.push(`${id}: ${row.id} scenario ${JSON.stringify(a.scenario)}, expected ${fee.id}`);
        }
        if (!nonEmpty(a.actorUser)) {
            r.fails.push(`${id}: ${row.id} records no actorUser`);
        }
        seenStep.add(a.stepId);
        seenClaim.add(a.claimRef);
        seenAudit.add(a.auditRef);
    }
    if (seenStep.size !== decided.length || seenClaim.size !== decided.length || seenAudit.size !== decided.length) {
        r.fails.push(`${id}: not one adjudication per claim (${seenStep.size} steps, ${seenClaim.size} claims, ${seenAudit.size} audit refs for ${decided.length} decisions)`);
    }
    const tally = { APPROVED: 0, HELD: 0, DECLINED: 0 };
    list.forEach((x) => { tally[x.decision] = (tally[x.decision] ?? 0) + 1; });
    if (`${tally.APPROVED}/${tally.HELD}/${tally.DECLINED}` !== '12/10/11') {
        r.fails.push(`${id}: the adjudications are ${tally.APPROVED}/${tally.HELD}/${tally.DECLINED} APPROVED/HELD/DECLINED, expected 12/10/11`);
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
    const sibRecorded = Array.isArray(rec.seededSiblingsPending) ? rec.seededSiblingsPending : [];
    const sibRefs = sibRecorded.map((x) => x?.taskRef);
    if (sibRecorded.length !== 4 || rec.seededSiblingsStillPending !== 4) {
        r.fails.push(`${id}: ${sibRecorded.length} seeded siblings listed, seededSiblingsStillPending ${JSON.stringify(rec.seededSiblingsStillPending)}, expected 4 and 4`);
    }
    const pendingList = Array.isArray(rec.pendingTasks) ? rec.pendingTasks.map((x) => (typeof x === 'string' ? x : x?.taskRef)) : null;
    if (pendingList === null && typeof rec.pendingTasks !== 'number') {
        r.fails.push(`${id}: pendingTasks is ${JSON.stringify(rec.pendingTasks)}, expected a count or a list`);
    }
    if (typeof rec.pendingTasks === 'number' && rec.pendingTasks < 4) {
        r.fails.push(`${id}: pendingTasks is ${rec.pendingTasks}, the four seeded siblings alone are 4`);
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
        if (sibRefs.includes(tk.taskRef) || (pendingList && pendingList.includes(tk.taskRef))) {
            r.fails.push(`${id}: the decided task ${tk.taskRef} (${t.scenario}) is listed as pending or as a seeded sibling`);
        }
        // the seeded sibling of this type recorded at the decision step is pending now
        for (const sib of tk.seededSiblingsPending ?? []) {
            const ref = typeof sib === 'string' ? sib : sib?.taskRef;
            if (!sibRefs.includes(ref)) {
                r.fails.push(`${id}: the seeded sibling ${ref} of ${t.scenario} (step ${t.step}) is not in seededSiblingsPending`);
            }
            if (pendingList && !pendingList.includes(ref)) {
                r.fails.push(`${id}: the seeded sibling ${ref} of ${t.scenario} is not in pendingTasks`);
            }
        }
    }
    if (new Set(decidedRefs).size !== decidedRefs.length) {
        r.fails.push(`${id}: the four decided task refs are not distinct: ${decidedRefs}`);
    }
    for (const ref of sibRefs) {
        if (!TASK_REF.test(ref ?? '')) {
            r.fails.push(`${id}: seeded sibling ref ${JSON.stringify(ref)}`);
        }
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
    // one heading per step, the group K block then the group L block before the first group F step
    const order = all.filter((x) => x.group !== K_GROUP && x.group !== L_GROUP);
    const firstF = order.findIndex((x) => x.group === 'F');
    order.splice(firstF < 0 ? order.length : firstF, 0, ...all.filter((x) => x.group === K_GROUP), ...all.filter((x) => x.group === L_GROUP));
    st.forEach((s, i) => {
        if (s.n !== order[i]?.n) {
            r.fails.push(`README step order: position ${i + 1} is step ${s.n}, expected step ${order[i]?.n}`);
        }
    });
    // heading of group L between K and F
    const lines = src.split('\n');
    const at = (re) => lines.findIndex((l) => re.test(l));
    const iK = at(/^## K\. /);
    const iL = at(/^## L\. /);
    const iF = at(/^## F\. /);
    if (iL < 0) {
        r.fails.push('README has no "## L." heading (group L, the insurer in OmniSyn)');
    } else if (!(iK >= 0 && iK < iL && iL < iF)) {
        r.fails.push(`## L. is at line ${iL + 1}, it must sit after ## K. (${iK + 1}) and before ## F. (${iF + 1})`);
    }
    if (lines.filter((l) => /^## L\. /.test(l)).length > 1) {
        r.fails.push('more than one "## L." heading');
    }
    for (const row of lay.l) {
        const h = lines.findIndex((l) => l.startsWith(`### Step ${row.n}: `));
        if (iL >= 0 && !(h > iL && h < iF)) {
            r.fails.push(`step ${row.n} (${row.id}) heading (line ${h + 1}) is not under ## L.`);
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
        [/Decisions are posted only in steps 22, 29 and 31 \(Screen 6 tasks\) and in the group L claim steps that carry a decision \(Screen 4\); all other steps send no decision\./, 'the sentence "Decisions are posted only in steps 22, 29 and 31 (Screen 6 tasks) and in the group L claim steps that carry a decision (Screen 4); all other steps send no decision."'],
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
    // a second run on the same pair stops at the first decision row before posting
    if (!/already decided/i.test(code)) {
        r.fails.push('capture.mjs has no "already decided" failure for a claim that already carries a recorded decision (criterion 17)');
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
    ['L 1', 'checks-l.mjs:l1_capture_check', l1_capture_check],
    ['L 2', 'checks-l.mjs:l2_rows', l2_rows],
    ['L 3', 'checks-l.mjs:l3_task_decisions_in_scenarios', l3_task_decisions_in_scenarios],
    ['L 5', 'checks-l.mjs:l5_task_records', l5_task_records],
    ['L 7', 'checks-l.mjs:l7_token_on_printout', l7_token_on_printout],
    ['L 8', 'checks-l.mjs:l8_claim_views', l8_claim_views],
    ['L 9', 'checks-l.mjs:l9_claim_decisions', l9_claim_decisions],
    ['L 10', 'checks-l.mjs:l10_audit_after_decisions', l10_audit_after_decisions],
    ['L 11', 'checks-l.mjs:l11_queue_after_decisions', l11_queue_after_decisions],
    ['L 12', 'checks-l.mjs:l12_pictures', l12_pictures],
    ['L 13', 'checks-l.mjs:l13_readme', l13_readme],
    ['L 17 (static)', 'checks-l.mjs:l_capture_static', l_capture_static],
];
