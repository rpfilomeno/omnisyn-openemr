/**
 * Fills the generated blocks of ../README.md from scenarios.json, readme-text.json, coverage.json,
 * observed.json, the seeded catalogue manifest and the PNG files. The text between a pair of markers
 * (<!-- BEGIN name --> and <!-- END name -->) is replaced; everything outside the markers is hand-written.
 * No network call; secrets never reach observed.json, so none can reach the README.
 *
 * Usage: node render-readme.mjs            fill the blocks
 *        node render-readme.mjs --check    verify the README (links, images, steps, coverage); exit 0 or 1
 *        node render-readme.mjs --prune-stale   delete PNG files no step (screenshots/), dropdown shot
 *                                          (screenshots-dropdown/) or start state shot (screenshots-start/) refers to, then fill the blocks
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { existsSync, readdirSync, readFileSync, statSync, unlinkSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadCatalogue } from './catalogue.mjs';
import { OBSERVED_FILE, readObserved } from './observed.mjs';
import { MASK_TEXT } from './secrets.mjs';
import process from 'node:process';

const HERE = dirname(fileURLToPath(import.meta.url));
const WALKTHROUGH = join(HERE, '..');
const README = join(WALKTHROUGH, 'README.md');
const SHOTS = join(WALKTHROUGH, 'screenshots');
const SHOTS_DROPDOWN = join(WALKTHROUGH, 'screenshots-dropdown');
const SHOTS_START = join(WALKTHROUGH, 'screenshots-start');
const DEMO_DATA = join(WALKTHROUGH, '..', '..', '..', 'interface', 'modules', 'custom_modules', 'oe-module-omnisyn', 'data', 'demo_scenarios.json');
const PARITY = join(WALKTHROUGH, '..', '..', '..', 'interface', 'modules', 'custom_modules', 'oe-module-omnisyn', 'docs', 'CLERK_PARITY.md');
const EVIDENCE = join(WALKTHROUGH, '..', '..', '..', 'interface', 'modules', 'custom_modules', 'oe-module-omnisyn', 'docs', 'evidence', 'clerk-parity-live-2026-12-14.json');
const MAX_PNG_BYTES = 400 * 1024;
const PHRASES = [
    /^Captured, steps? \d/,
    /^Same mechanism as [\w-]+ \(step \d+\), not captured/,
    /^Performed with the OmniSyn back-office, steps? \d/,
    /^Partly performed, steps? \d/,
    /^Not performed \(module has no such call\): /,
    /^Gap by design, step \d/,
];
const SCREEN_NAMES = { 2: 'External Registries', 3: 'Governance and Audit Trail', 4: 'Claims Decision Engine', 6: 'Human-in-the-Loop Work Queue', 7: 'e-LOG Payer Desk' };
const EXTRA_LABELS = {
    screening: 'Screening',
    named_doctor: 'Named doctor',
    approved_log_sgd: 'Approved e-LOG SGD',
    scheme: 'Scheme',
    cdmp_chronicity: 'CDMP chronicity',
    at_enrolled_clinic: 'Enrolled clinic',
    referral: 'Referral source',
    service: 'Service',
    exclusion: 'Pre-existing exclusion',
    accident_flag: 'Accident flag',
    days_since_accident: 'Days since accident',
    accident_ref: 'Accident reference',
    service_type: 'Service type',
    admission_token: 'Admission reference',
    service_class: 'Service class',
    other_payer_paid_sgd: 'Other payer paid SGD',
    accident_status: 'Accident status',
    mc_days: 'MC days',
    light_duty_days: 'Light duty days',
    panel_specialist: 'Panel specialist',
    scan_type: 'Scan type',
};
const PANEL_LABELS = { claimType: 'Claim type', careSetting: 'Care setting', gross: 'Gross SGD' };
const LINE_KINDS = { CPT4: 'a TOSP procedure', HCPCS: 'an OmniSyn service line', ICD10: 'a diagnosis' };

const scenarios = JSON.parse(readFileSync(join(HERE, 'scenarios.json'), 'utf8'));
const texts = JSON.parse(readFileSync(join(HERE, 'readme-text.json'), 'utf8')).steps;
const labels = JSON.parse(readFileSync(join(HERE, 'readme-text.json'), 'utf8')).labels;
const pairsSpec = JSON.parse(readFileSync(join(HERE, 'pairs.json'), 'utf8'));
const insurerText = JSON.parse(readFileSync(join(HERE, 'readme-text.json'), 'utf8')).insurer;
const coverage = JSON.parse(readFileSync(join(HERE, 'coverage.json'), 'utf8')).coverage;
const steps = scenarios.steps;
steps.forEach((step, index) => {
    step.n = String(index + 1).padStart(2, '0');
});
const records = new Map(readObserved(scenarios.version).map((r) => [r.id, r]));
const catalogue = loadCatalogue();
const demoIds = JSON.parse(readFileSync(DEMO_DATA, 'utf8')).scenarios.map((scenario) => scenario.id);
const demo = scenarios.dropdownDemo;
const startSpec = scenarios.startState;
/** The module's recorded live run of 2026-12-14, by scenario id: status and error codes as that file records them. */
const evidence = new Map(JSON.parse(readFileSync(EVIDENCE, 'utf8')).scenarios.map((row) => [row.id, { status: row.claim_status ?? null, errors: row.err_codes ?? [] }]));

/** observed.json also holds facts that are not step records (dropdownDemo, styling) of the same capture version. */
function readExtras() {
    try {
        const file = JSON.parse(readFileSync(OBSERVED_FILE, 'utf8'));
        return file.version === scenarios.version ? file : {};
    } catch {
        return {};
    }
}
const extras = readExtras();
const dropdownRecord = extras.dropdownDemo ?? null;
const startRecord = extras.startState ?? null;
const styling = extras.styling ?? null;

const tick = (value) => `\`${value}\``;
const yesNo = (value) => (value === 'true' ? 'Yes' : value === 'false' ? 'No' : value);
const imageName = (step, kind) => `${step.n}-${step.slug}-${kind}.png`;
const plural = (count, one, many) => `${count} ${count === 1 ? one : many}`;

function systemLine(step) {
    if (step.system === 'openemr-clerk') {
        return 'OpenEMR module (logged in as `demo_clerk`)';
    }
    if (step.system === 'openemr-admin') {
        return 'OpenEMR admin (logged in as `admin`)';
    }
    return `OmniSyn back-office, Screen ${step.screen} (${SCREEN_NAMES[step.screen]})`;
}

function codeLine(line) {
    if (line.siteLocal) {
        return `${line.type} ${tick(line.code)}, a site-local code that is not an MOH TOSP code (no band)`;
    }
    const extra = line.band ? ` (TOSP band ${line.band})` : '';
    return `${line.type} ${tick(line.code)}${extra}, ${LINE_KINDS[line.type]}`;
}

function feeInput(step, record) {
    const parts = [`Patient ${tick(step.patient)}.`];
    if (step.encounterDate) {
        parts.push(`Visit date (Date of Service on the New Encounter form): ${tick(step.encounterDate)}.`);
    }
    if (record && record.filledBy === 'dropdown') {
        parts.push(`Chosen in the Demo scenario dropdown: "${record.dropdownOption}". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of \`capture/scenarios.json\`).`);
    }
    if ((step.codes ?? []).length > 0) {
        parts.push(`Fee-sheet line${step.codes.length > 1 ? 's' : ''}: ${step.codes.map(codeLine).join('; ')}.`);
    }
    const panel = Object.entries(step.panel ?? {}).map(([key, value]) => `${PANEL_LABELS[key]} ${tick(value)}`);
    if (panel.length > 0) {
        parts.push(`Panel: ${panel.join(', ')}.`);
    }
    const extra = Object.entries(step.extra ?? {}).map(([key, value]) => `${EXTRA_LABELS[key]} = ${tick(yesNo(value))}`);
    if (extra.length > 0) {
        parts.push(`"More OmniSyn fields": ${extra.join(', ')}.`);
    }
    if ((step.oncologyLines ?? []).length > 0) {
        parts.push(`"Oncology line items", one row each: ${step.oncologyLines.map((l) => `${l.type} ${l.amount}`).join(', ')}.`);
    }
    parts.push(step.action === 'save' ? 'Press **Save** (the check runs first).' : 'Press **Check with OmniSyn**.');
    return parts.join(' ');
}

function expectedErrors(codes) {
    return codes.length > 0 ? `, error codes ${codes.join(', ')}` : '';
}

function expectedAmounts(amounts) {
    const parts = Object.entries(amounts ?? {}).map(([key, value]) => `${key} ${value}`);
    return parts.length > 0 ? ` (${parts.join(', ')})` : '';
}

function expectedLine(step) {
    const want = step.expected;
    if (step.reportOnly === true || want === null || want === undefined) {
        return `No expectation is recorded for this step (class ${step.klass}): the status that OmniSyn answers is reported below, not asserted.`;
    }
    let text = `Expected (class ${step.klass}): ${tick(want.status)}${expectedErrors(want.errors)}${expectedAmounts(want.amounts)}.`;
    if (want.saveBlocked === true) {
        text += ' Save is blocked and the page stays.';
    }
    if (want.saveBlocked === false) {
        text += ' Save is not blocked.';
    }
    if (typeof step.expectedSource === 'string') {
        text += ` Source of the expectation: ${step.expectedSource}.`;
    }
    if (step.divergent) {
        const errors = step.recordedLive.errors.length > 0 ? ` (${step.recordedLive.errors.join(', ')})` : '';
        text += ` **Recorded live divergence:** the OmniSyn fixture expects ${tick(step.expected.status)}; the live API answered ${tick(step.recordedLive.status)}${errors} on 2026-12-14 (see "Divergence notes").`;
    }
    return text;
}

function linesTable(record) {
    if (!Array.isArray(record.lines) || record.lines.length === 0) {
        return '';
    }
    if (record.group === 'K') {
        // Group K prints only what was recorded: a missing field stops the render instead of printing "undefined".
        record.lines.forEach((line, index) => needFields(line, ['type', 'code', 'description', 'fee'], `${record.id}, line ${index + 1}`));
    }
    const rows = record.lines.map((l) => `| ${l.type} | ${tick(l.code)} | ${l.descriptionBlank ? '(blank: added by the dropdown, see "The dropdown in screenshots")' : l.description} | ${l.fee ?? 'not shown'} |`);
    return ['Code lines as the fee sheet showed them (description and fee come from the seeded code lists):', '', '| Type | Code | Description shown | Fee shown |', '|---|---|---|---|', ...rows].join('\n');
}

/** The steps added after the first 40 (groups I and J): the only ones whose column is derived from the evidence file. */
const isAdded = (step) => step.group === 'I' || step.group === 'J';

/** Where the 2026-12-14 recorded run and the engine fixture status differ: [{ s, live }], from the evidence file. */
function liveDifferences() {
    return feeSteps().filter((s) => isAdded(s) && s.expected && evidence.has(s.id) && evidence.get(s.id).status !== s.expected.status).map((s) => ({ s, live: evidence.get(s.id) }));
}

const liveText = (live) => `${live.status ?? 'no status'}${live.errors.length > 0 ? ` (${live.errors.join(', ')})` : ''}`;

/** The "Recorded live" cell: the evidence file against the fixture status the walkthrough expects. */
function liveCell(step) {
    if (step.divergent && step.recordedLive) {
        return liveText(step.recordedLive);
    }
    if (!isAdded(step)) {
        return 'same as expected';
    }
    if (!evidence.has(step.id)) {
        return 'not recorded';
    }
    const live = evidence.get(step.id);
    return !step.expected || live.status === step.expected.status ? 'same as expected' : `${liveText(live)} (fixture ${step.expected.status})`;
}

function feeObserved(step, record) {
    const wantCodes = step.expected ? step.expected.errors ?? [] : [];
    const seen = record.observedErrors ?? [];
    let text = `Observed in the capture of ${record.capturedOn}: ${record.observedStatus ? tick(record.observedStatus) : 'no OmniSyn answer'}`;
    if (seen.length > 0) {
        text += `, error codes ${seen.join(', ')}`;
    } else if (wantCodes.length > 0) {
        text += ` (no error code was read from the panel text; the expected codes are ${wantCodes.join(', ')})`;
    }
    const amounts = record.observedAmounts;
    if (amounts && (amounts.corporate !== null || amounts.cash !== null) && step.expected && step.expected.amounts) {
        text += `; corporate ${amounts.corporate}, cash ${amounts.cash}`;
    }
    if (record.encounterDate) {
        text += `; visit dated ${record.encounterDate}`;
    }
    if (record.saveSubmitted !== null && record.saveSubmitted !== undefined) {
        text += record.saveSubmitted ? '; the Save button was pressed and the submit was not blocked' : '; Save was blocked (not submitted)';
    }
    if (step.reportOnly === true) {
        text += '; no expectation is recorded for this step, so the status is reported and not asserted';
    }
    return `${text}.`;
}

function backofficeObserved(step, record) {
    const lines = [];
    if (step.screen === 6 && record.decisionsPosted !== undefined) {
        // A record of the current capture: the tasks are the ones the Checks created, found through their claims.
        for (const task of record.tasks ?? []) {
            needFields(task, ['scenario', 'accidentRef', 'claimRef', 'taskRef', 'taskRefFrom', 'taskType', 'answer', 'reason', 'decision', 'accidentStatusBefore', 'accidentStatusAfter', 'claimPageTaskState', 'otherPendingTasksOfAccident', 'otherPendingTasksOfAccidentAfter'], `the task record of ${step.id}`);
            const others = task.otherPendingTasksOfAccident;
            const siblings = others.length === 0
                ? 'no other task of the accident was pending'
                : `${plural(others.length, 'other task', 'other tasks')} of the accident (${others.map((sibling) => `${tick(sibling.taskRef)} ${sibling.taskType}`).join(', ')}) ${others.length === 1 ? 'was' : 'were'} pending and ${others.length === 1 ? 'is' : 'are'} left undecided (${task.otherPendingTasksOfAccidentAfter} still pending afterwards)`;
            lines.push(`- ${task.scenario}, accident ${tick(task.accidentRef)}: the task of the Check of ${task.scenario}, ${tick(task.taskRef)} (type ${tick(task.taskType)}), found through its claim ${tick(task.claimRef)} (${task.taskRefFrom}); answered "${task.answer}" with the reason "${task.reason}"; recorded ${tick(task.decision)}. The claim page shows the task as ${tick(task.claimPageTaskState)}; the accident was ${tick(task.accidentStatusBefore)} and is now ${tick(task.accidentStatusAfter)}${task.accidentStatusBefore === task.accidentStatusAfter ? ' (unchanged: this task never changes the accident)' : ''}; ${siblings}.`);
        }
        lines.push(`- Decision requests sent by this step: ${record.decisionsPosted}; other writes: ${record.otherWrites}.`);
    } else if (step.screen === 6) {
        // A record of an earlier capture (before the task of the Check was looked up through its claim).
        for (const task of record.tasks ?? []) {
            if (task.taskRef === 'no task found') {
                lines.push(`- Accident ${tick(task.accidentRef)}: no task found in the pending queue.`);
            } else {
                lines.push(`- Accident ${tick(task.accidentRef)}: task ${tick(task.taskRef)}, type ${tick(task.taskType)}, answered "${task.answer}", recorded ${tick(task.decision ?? 'unknown')} (recorded by an earlier capture; recapture group G to see which task it was).`);
            }
        }
    } else if (step.screen === 2) {
        for (const a of record.accidentRecords ?? []) {
            lines.push(`- Accident ${tick(a.ref)}: status ${a.status}, cap ${a.cap}, drawn ${a.drawn}, days ${a.daysElapsed}.`);
        }
        if ((record.accidentRecords ?? []).length === 0) {
            lines.push('- No accident record is shown.');
        }
        if ((record.missingRefs ?? []).length > 0) {
            lines.push(`- Not shown: ${record.missingRefs.map(tick).join(', ')}.`);
        }
    } else if (step.screen === 7) {
        lines.push(`- Pending requests: ${record.pendingRequests || 'not shown'}; rows in "Episodes with an e-LOG": ${record.episodeRows}.`);
    } else {
        lines.push(`- Chain status: ${record.chain || 'not shown'}.`);
        lines.push(record.notCheckedListed
            ? `- "Checks that did not run" is listed with ${plural(record.notCheckedItems, 'entry', 'entries')} (integration id hidden): the original "not checked" ${record.notCheckedItems === 1 ? 'entry' : 'entries'}, not the late delivery.`
            : '- "Checks that did not run" is not visible in the UI for this capture.');
    }
    return `Observed in the capture of ${record.capturedOn}:\n\n${lines.join('\n')}`;
}

function adminObserved(step, record) {
    if (step.id === 'settings') {
        return `Observed in the capture of ${record.capturedOn}: the Integration key field is ${record.keyFieldEmpty ? 'empty' : 'NOT empty'}; Base URL and Integration id hidden.`;
    }
    if (step.id === 'test-connection') {
        return `Observed in the capture of ${record.capturedOn}: Test connection ${record.ok ? 'succeeded' : 'did not succeed'}: "${record.text}"`;
    }
    if (step.id === 'replay-late-1') {
        return `${feeObserved(step, record)} The badge status word ${tick(record.observedStatus ?? 'none')} stands for "not checked".${outboxText(record)}`;
    }
    if (step.id === 'replay-late-2') {
        return `Observed in the capture of ${record.capturedOn}: after ${record.waitedSeconds} s, Test connection ${record.ok ? 'succeeded' : 'did not succeed'}: "${record.text}".${outboxText(record)}`;
    }
    return `Observed in the capture of ${record.capturedOn}: "${record.text}"`;
}

function outboxText(record) {
    const page = record.pageEventsWaiting !== undefined ? ` The settings page showed "Events waiting to be recorded: ${record.pageEventsWaiting}" (page reloaded before the reading).` : '';
    if (!record.outbox) {
        return `${page} Outbox row counts: not recorded yet.`;
    }
    const parts = Object.entries(record.outbox).map(([key, value]) => `${key} ${value}`);
    return `${page} Outbox rows (SQL, counts only): ${parts.join(', ')}.`;
}

function observedText(step, record) {
    if (!record) {
        return 'Observed: not captured yet.';
    }
    if (record.failed) {
        return `Observed: the capture stopped at this step (${record.error}).`;
    }
    if (step.group === 'K') {
        return trailObserved(step, record);
    }
    if (step.group === 'L') {
        return insurerObserved(step, record);
    }
    if (step.system === 'omnisyn-backoffice') {
        return backofficeObserved(step, record);
    }
    if (step.kind === 'admin') {
        return adminObserved(step, record);
    }
    if (step.kind === 'fee') {
        return feeObserved(step, record);
    }
    if (step.kind === 'gap') {
        return `Observed in the capture of ${record.capturedOn}: identity inputs found in the panel: ${(record.identityInputs ?? []).length} (of ${record.inputCount} panel inputs).`;
    }
    return `Observed in the capture of ${record.capturedOn}: the step completed.`;
}

// ---- Group K: the trail from the dropdown to the OmniSyn records. Every figure below is read from observed.json. ----

/** A field that a group K table prints must be in the record (null is "not shown", undefined means the capture lacks it). */
function needFields(row, keys, where) {
    const missing = keys.filter((key) => row === null || typeof row !== 'object' || row[key] === undefined);
    if (missing.length > 0) {
        throw new MissingFieldError(`observed.json lacks ${missing.map((key) => `"${key}"`).join(', ')} in ${where}; recapture the group of that step with the current capture.mjs`);
    }
}

class MissingFieldError extends Error {}

/** The actor of an audit row as a readable label (templates in readme-text.json, "labels"). */
function actorLabel(row) {
    needFields(row, ['actorUser', 'actorRole'], `the audit row of ${row?.claimRef}`);
    if (row.actorUser === null) {
        return labels.actorUnknown;
    }
    const hidden = new RegExp(`^${MASK_TEXT.replace(/[()]/g, '\\$&')}:(.+)$`).exec(row.actorUser);
    const user = hidden === null ? row.actorUser : labels.actorHiddenIntegration.replace('{user}', hidden[1]);
    return row.actorRole === null ? user : `${user}, role ${row.actorRole}`;
}

const yes = (value) => (value === true ? 'yes' : value === false ? 'no' : 'not recorded');
const amount = (value) => (value === null || value === undefined ? 'not assessed' : String(value));
const cell = (value) => String(value ?? 'not recorded').replace(/\|/g, '/');
const stepNo = (id) => steps.find((s) => s.id === id)?.n ?? '??';
const stepRecord = (id) => records.get(id) ?? null;
const usable = (record) => record !== null && !record.failed;

// ---- Group L: the insurer in OmniSyn. Every figure below is read from observed.json; a missing field stops the render. ----

/** The fee row of a claimview step, and its claimview step (the other way round). */
const feeOfView = (step) => steps.find((s) => s.kind === 'fee' && s.id === step.scenario);
const viewOfFee = (fee) => steps.find((s) => s.kind === 'claimview' && s.scenario === fee.id);
const DECISION_WORDS = { APPROVED: 'Approve', HELD: 'Hold for review', DECLINED: 'Decline' };

/** Where the insurer's token came from: the printout (step NN) or the panel, because the step has no printout. */
function tokenWhere(record, fee) {
    if (!record || record.failed || record.tokenSource === undefined) {
        return 'the printout of the fee step (or, for a scenario without a printout, the result panel)';
    }
    return record.tokenSource === 'printout'
        ? `the printout of step ${fee.n} (the bill)`
        : `the result panel of step ${fee.n} (that step has no printout, see below)`;
}

/** The G steps (Screen 6 task decisions) as "22, 29 and 31", from scenarios.json. */
/** The same steps with the number of tasks each decides: "22 (one), 29 (two) and 31 (one)". */
const taskStepCounts = () => joinWords(steps.filter((s) => s.kind === 'backoffice' && s.screen === 6 && s.group === 'G').map((s) => `${s.n} (${['none', 'one', 'two', 'three', 'four'][s.tasks.length] ?? s.tasks.length})`));

const taskStepNumbers = () => joinWords(steps.filter((s) => s.kind === 'backoffice' && s.screen === 6 && s.group === 'G').map((s) => s.n));

/** Which text a claim step uses, from the lifecycle that scenarios.json expects for its fee row. */
function claimVariant(fee) {
    const life = fee.lifecycle;
    if (!life.finalise) {
        return 'claimviewNotFinalised';
    }
    if (life.route === 'STRAIGHT_THROUGH') {
        return 'claimviewStraight';
    }
    if (fee.claimDecision.decision === 'HELD') {
        return 'claimviewHeld';
    }
    return fee.secondApproval === undefined ? 'claimviewDecided' : 'claimviewSecond';
}

function insurerDescription(step) {
    if (step.kind === 'claimview') {
        const fee = feeOfView(step);
        const decision = fee.claimDecision;
        return insurerText[claimVariant(fee)]
            .replaceAll('{scenario}', fee.id)
            .replaceAll('{feeStep}', fee.n)
            .replaceAll('{status}', fee.expected.status)
            .replaceAll('{tokenWhere}', tokenWhere(records.get(fee.id), fee))
            .replaceAll('{claimBy}', records.get(fee.id)?.tokenSource === 'panel' ? 'the claim reference of the result panel (that step has no printout)' : 'the estimate number printed on the bill (the claim reference of the row)')
            .replaceAll('{button}', decision === undefined ? '' : DECISION_WORDS[decision.decision])
            .replaceAll('{reason}', decision === undefined ? '' : decision.reason)
            .replaceAll('{secondReason}', fee.secondApproval === undefined ? '' : fee.secondApproval.reason)
            .replaceAll('{endState}', fee.lifecycle.endState);
    }
    return (step.id === 'queue-after-decisions' ? insurerText.queue : insurerText.audit).replaceAll('{taskSteps}', taskStepNumbers()).replaceAll('{taskStepCounts}', taskStepCounts());
}

function insurerObserved(step, record) {
    const head = `Observed in the capture of ${record.capturedOn}:`;
    const line = (items) => `${head}\n\n${items.map((item) => `- ${item}`).join('\n')}`;
    if (step.kind === 'claimview') {
        needFields(record, ['claimRef', 'claimRefSource', 'searchedBy', 'tokenSource', 'tokenOnPrintout', 'rowPosition', 'rowsOnPage', 'narrowedByType', 'memberToken', 'source', 'claimType', 'statusStored', 'panelStatus', 'claimableTotal', 'knownTotal', 'panelTotal', 'panelBill', 'matchesPanel', 'adjudicationBefore', 'decisionsPosted', 'otherWrites'], `the record of ${step.id}`);
        const fee = feeOfView(step);
        const items = [
            `The insurer searched the claim queue (Source ${tick('OPENEMR')}) for the token ${tick(record.searchedBy)}, read from ${tokenWhere(record, fee)}${record.tokenSource === 'panel' ? `: ${records.get(fee.id)?.printoutSkipReason ?? 'no printout'}` : ''}. The claim ${tick(record.claimRef)} (reference from the ${record.claimRefSource === 'list' ? 'list: the panel showed none' : 'result panel'}) is row ${record.rowPosition} of ${record.rowsOnPage} on the page${record.listTotal === null ? '' : ` (${record.listTotal} claims matched)`}${record.narrowedByType ? `, after narrowing the list to the claim type ${tick(fee.panel.claimType)}` : ''}.`,
            `The claim page shows member ${tick(record.memberToken)}, type ${tick(record.claimType)}, source ${tick(record.source)}, status ${tick(record.statusStored)} (the API status; the OmniSyn screen shows its own display label for a status), claimable total ${amount(record.claimableTotal)} and known total ${amount(record.knownTotal)}. The panel of step ${fee.n} showed status ${tick(record.panelStatus)}, settlement total ${amount(record.panelTotal)} and Bill ${amount(record.panelBill)};${record.panelBill === null && record.expectedKnownTotal !== undefined ? ` (with no Bill, the known total is the sum of the known amounts of the panel's payer rows, ${record.expectedKnownTotal})` : ''} the claim equals the panel in token, status, type, source and both totals: ${yes(record.matchesPanel)}${record.matchesPanel ? '' : ` (differs in ${(record.mismatches ?? []).join(', ')})`}. The scenario expects ${tick(fee.expected.status)}.`,
            `No decision was recorded on the claim before this step: ${yes(record.adjudicationBefore === null)}.`,
        ];
        needFields(record, ['statusBefore', 'statusAfter', 'accidentStatusBefore', 'accidentStatusAfter', 'lifecycleBefore', 'lifecycleAfter', 'finalise', 'secondApproval', 'finalisesPosted', 'secondApprovalsPosted', 'outputFraming'], `the lifecycle record of ${step.id}`);
        const before = record.lifecycleBefore;
        const after = record.lifecycleAfter;
        if (record.finalise === null) {
            items.push(`Finalise: not offered. Before this step the claim was ${tick(before.state)} and OmniSyn disabled FINALISE with the reason "${before.finaliseReason}". Nothing was finalised or decided; the claim page shows the state ${tick(after.state)}${record.decideUnavailableText ? ` and the note "${record.decideUnavailableText}"` : ''}.`);
        } else {
            const fin = record.finalise;
            items.push(
                `Finalise: ${tick(fin.user)} (${fin.role ?? 'role not recorded'}) finalised the claim; OmniSyn proposed ${tick(fin.proposedOutcome)} and routed it ${tick(fin.route)}: "${fin.routeReason}". The stamp is ${tick(fin.stampAuditRef)}.${fin.instructed === null ? '' : ` OmniSyn instructed settlement itself: template ${tick(fin.instructed.siTemplate ?? 'none')}, instructed amount ${amount(fin.instructed.instructedAmountSgd)}.`}`,
            );
        }
        if (record.claimDecision !== undefined) {
            needFields(record, ['adjudicationAfter', 'auditRef', 'recordedText', 'stateAfterFirst', 'secondApprovalNeeded'], `the decision record of ${step.id}`);
            items.push(`First decision by ${tick(record.adjudicationAfter.decidedBy ?? 'the signed-in user')}: **${record.claimDecision.button}** (${tick(record.claimDecision.decision)}) with the reason "${record.claimDecision.reason}". OmniSyn recorded it as ${tick(record.auditRef)} and the claim page shows: "${record.recordedText}" The claim was then ${tick(record.stateAfterFirst)}; OmniSyn says a second approval is needed: ${yes(record.secondApprovalNeeded)}.`);
        }
        if (record.secondApproval !== null) {
            const sec = record.secondApproval;
            items.push(`Second approval by ${tick(sec.user)} (the first decider was ${tick(sec.firstDecider)}): ${tick(sec.decision)} with the reason "${sec.reason}", recorded as ${tick(sec.auditRef)}; the claim is then ${tick(sec.stateAfter)}.`);
        }
        items.push(
            `The claim page ends in the state ${tick(after.state)}; recorded events: ${after.events.length === 0 ? 'none' : after.events.map((event) => `${event.type} (${event.actor}, ${event.role})`).join(', ')}. The output picture is framed on the Lifecycle card.`,
            `No lifecycle action changes the check: the stored status was ${tick(record.statusBefore)} before and ${tick(record.statusAfter)} after; the accident status was ${tick(record.accidentStatusBefore ?? 'none')} before and ${tick(record.accidentStatusAfter ?? 'none')} after.`,
            `Requests sent by this step: finalise ${record.finalisesPosted}, first decision ${record.decisionsPosted}, second approval ${record.secondApprovalsPosted}; other writes: ${record.otherWrites}. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): ${(record.reLogins ?? []).length === 0 ? 'none' : (record.reLogins ?? []).map(tick).join(', ')}.`,
        );
        return line(items);
    }
    if (step.id === 'queue-after-decisions') {
        needFields(record, ['decidedTasks', 'decidedStillPending', 'pendingTasks', 'pendingTaskRefs', 'kpis', 'emptyMessage', 'decisionsPosted', 'otherWrites'], `the record of ${step.id}`);
        needFields(record.kpis, ['pendingDecisions', 'decidedInWindow', 'windowDays', 'decidedLabel', 'heldBreakdown'], `the tile record of ${step.id}`);
        return line([
            `The queue is ${record.pendingTasks === 0 ? 'empty' : `not empty (${record.pendingTasks} pending)`}: ${record.pendingTasks} tasks are pending${record.pendingTaskRefs.length === 0 ? '' : ` (${record.pendingTaskRefs.map(tick).join(', ')})`}, and the page says "${record.emptyMessage}". The tiles read (observed): Pending decisions ${tick(record.kpis.pendingDecisions)}, "${record.kpis.decidedLabel}" ${tick(record.kpis.decidedInWindow)} (window ${record.kpis.windowDays} days), Held claim value: "${record.kpis.heldBreakdown}". The pictures therefore do not show the decisions.`,
            `The tasks decided in steps ${taskStepNumbers()}: ${record.decidedTasks.map((task) => `${tick(task.taskRef)} (${task.scenario}, ${task.taskType}, ${task.decision})`).join(', ')}. Any of them still pending: ${record.decidedStillPending.length === 0 ? 'none' : record.decidedStillPending.map(tick).join(', ')}.`,
            `Decision requests sent by this step: ${record.decisionsPosted}; other writes: ${record.otherWrites}.`,
        ]);
    }
    needFields(record, ['chain', 'counts', 'adjudications', 'lifecycle', 'hitl', 'decisionsPosted', 'otherWrites'], `the record of ${step.id}`);
    const counts = record.counts;
    return line([
        `Chain status: ${record.chain || 'not shown'}.`,
        `Claim lifecycle, rows of the audit trail by action. The rows of the run are told from any other row by the audit references the claim steps recorded (each one found with the right type and actor, ${record.adjudications.filter((row) => row.found).length} of ${record.adjudications.length} first decisions): ${['CLAIM_FINALISED', 'ADJUDICATION_APPROVED', 'ADJUDICATION_HELD', 'ADJUDICATION_DECLINED', 'SECOND_APPROVAL_CONFIRMED'].map((action) => `\`${action}\` ${record.lifecycle[action].runRows} row(s) of this run (${record.lifecycle[action].wanted} recorded by the claim steps), ${needValue(record.lifecycle[action], 'rowsNotFromThisRun')} other row(s) in the trail (observed)`).join('; ')}.`,
        `Task decisions, the rows written by the user that decided: \`HITL_APPROVED\` ${counts.HITL_APPROVED} row(s) (${record.hitl.HITL_APPROVED.wanted} expected; ${needValue(record.hitl.HITL_APPROVED, 'rowsNotFromThisRun')} other row(s) in the trail, observed), \`HITL_DECLINED\` ${counts.HITL_DECLINED} row(s) (${record.hitl.HITL_DECLINED.wanted} expected; ${needValue(record.hitl.HITL_DECLINED, 'rowsNotFromThisRun')} other row(s) in the trail, observed).`,
        `Decision requests sent by this step: ${record.decisionsPosted}; other writes: ${record.otherWrites}.`,
    ]);
}

// ---- Pairs: every OpenEMR step is followed by the OmniSyn step(s) that show its result (capture/pairs.json). ----

const isOmnisyn = (step) => step.system === 'omnisyn-backoffice';

/**
 * The README reading order as blocks, derived from pairs.json, the scenarios and the capture order, plus the problems of
 * pairs.json itself. A block has its OpenEMR steps, its OmniSyn steps and edges (step id to the step ids of the other side).
 */
function buildPairs() {
    const problems = [];
    const byId = new Map(steps.map((s) => [s.id, s]));
    const get = (id) => {
        const step = byId.get(id);
        if (step === undefined) {
            problems.push(`pairs.json names the step ${id}, which scenarios.json does not have`);
        }
        return step;
    };
    const placed = new Set();
    const mark = (list) => list.forEach((step) => {
        if (placed.has(step.id)) {
            problems.push(`the reading order places step ${step.n} (${step.id}) twice`);
        }
        placed.add(step.id);
    });
    const clusters = pairsSpec.clusters.map((cluster) => ({
        before: cluster.beforeStep ?? null,
        block: { kind: 'pair', openemr: cluster.openemr.map(get).filter(Boolean), omnisyn: cluster.omnisyn.map(get).filter(Boolean), edges: cluster.edges },
    }));
    const only = pairsSpec.openemrOnly.map((entry) => ({ kind: 'only', openemr: entry.steps.map(get).filter(Boolean), omnisyn: [], edges: {}, reason: entry.reason }));
    const summaries = pairsSpec.summaries.map((entry) => ({ kind: 'summary', openemr: [], omnisyn: [get(entry.id)].filter(Boolean), edges: {}, summarises: entry.summarises.map(get).filter(Boolean) }));
    const listed = [...clusters.map((c) => c.block), ...only];
    [...listed, ...summaries].forEach((block) => mark([...block.openemr, ...block.omnisyn]));
    const blocks = [];
    for (const step of steps) {
        const own = listed.find((block) => block.openemr.includes(step));
        if (own === undefined && placed.has(step.id)) {
            continue;
        }
        if (own === undefined && step.kind === 'claimview') {
            continue;
        }
        if (own !== undefined) {
            const cluster = clusters.find((c) => c.block === own);
            if (blocks.includes(own) || (cluster !== undefined && cluster.before !== null)) {
                continue;
            }
            blocks.push(own);
            continue;
        }
        const view = step.kind === 'fee' ? viewOfFee(step) : undefined;
        if (view === undefined) {
            problems.push(`step ${step.n} (${step.id}) has no OmniSyn partner and is not listed as OpenEMR only in pairs.json`);
            continue;
        }
        mark([view, step]);
        blocks.push({ kind: 'pair', openemr: [step], omnisyn: [view], edges: { [step.id]: [view.id] } });
    }
    // A cluster placed before a step (the K trail before the admin steps) goes in right ahead of that step's block.
    for (const cluster of clusters.filter((c) => c.before !== null)) {
        const target = byId.get(cluster.before);
        const at = blocks.findIndex((block) => block.openemr[0] === target);
        if (at < 0) {
            problems.push(`pairs.json: beforeStep ${cluster.before} is not the first step of a block`);
            continue;
        }
        blocks.splice(at, 0, cluster.block);
    }
    blocks.push(...summaries);
    for (const step of steps) {
        const count = blocks.filter((block) => [...block.openemr, ...block.omnisyn].includes(step)).length;
        if (count !== 1) {
            problems.push(`step ${step.n} (${step.id}) is in ${count} blocks of the reading order`);
        }
    }
    for (const block of blocks) {
        const all = [...block.openemr, ...block.omnisyn];
        block.first = all[0]?.n ?? '??';
        if (block.openemr.some(isOmnisyn) || block.omnisyn.some((s) => !isOmnisyn(s))) {
            problems.push(`the block of step ${block.first} has an OmniSyn step among its OpenEMR steps or the other way round`);
        }
        for (const [from, targets] of Object.entries(block.edges)) {
            if (!block.openemr.some((s) => s.id === from) || targets.some((id) => !block.omnisyn.some((s) => s.id === id))) {
                problems.push(`an edge of the block of step ${block.first} names a step outside the block (${from})`);
            }
        }
    }
    return { blocks, problems };
}

const pairs = buildPairs();
const pairOrder = pairs.blocks.flatMap((block) => [...block.openemr, ...block.omnisyn]).map((s) => s.n);
const stepLink = (step) => `[step ${step.n}](#step-${step.n})`;
const joinAnd = (items) => (items.length <= 1 ? items.join('') : `${items.slice(0, -1).join(', ')} and ${items.at(-1)}`);

/** The pair line of a step: its block number and its partners, all computed from pairs.json. */
function pairLine(step) {
    const block = pairs.blocks.find((b) => [...b.openemr, ...b.omnisyn].includes(step));
    if (block === undefined) {
        throw new Error(`step ${step.n} is in no block of pairs.json`);
    }
    if (block.kind === 'summary') {
        return labels.pairWholeRun.replace('{links}', joinAnd(block.summarises.map(stepLink)));
    }
    if (block.kind === 'only') {
        return labels.pairOpenemrOnly.replace('{pair}', block.first).replace('{reason}', block.reason);
    }
    if (isOmnisyn(step)) {
        const sources = block.openemr.filter((s) => (block.edges[s.id] ?? []).includes(step.id));
        return labels.pairOmnisynSide.replace('{pair}', block.first).replace('{links}', joinAnd(sources.map(stepLink)));
    }
    const targets = (block.edges[step.id] ?? []).map((id) => block.omnisyn.find((s) => s.id === id));
    if (targets.length === 0) {
        return labels.pairOpenemrSideNone.replace('{pair}', block.first).replace('{links}', joinAnd(block.omnisyn.map(stepLink)));
    }
    return labels.pairOpenemrSide.replace('{pair}', block.first).replace('{links}', joinAnd(targets.map((t) => `${stepLink(t)} (Screen ${t.screen})`)));
}

/** Problems of README.md against pairs.json: step order, anchors, in-page links, claim view after its fee step. */
function checkPairs(text) {
    const found = [...pairs.problems];
    const headings = [...text.matchAll(/^### Step (\d{2,3}): /gm)].map((m) => m[1]);
    if (headings.join() !== pairOrder.join()) {
        found.push(`the step headings of README.md are not in the order of pairs.json (README: ${headings.join(' ')}; pairs.json: ${pairOrder.join(' ')})`);
    }
    const lines = text.split('\n');
    for (const step of steps) {
        const anchor = `<a id="step-${step.n}"></a>`;
        const at = lines.flatMap((line, index) => (line === anchor ? [index] : []));
        if (at.length !== 1) {
            found.push(`step ${step.n} has ${at.length} anchors, expected 1`);
        } else if (!lines[at[0] + 1].startsWith(`### Step ${step.n}: `)) {
            found.push(`the anchor of step ${step.n} is not directly above its heading`);
        }
    }
    const anchorIds = new Set([...text.matchAll(/^<a id="(step-\d+)"><\/a>$/gm)].map((m) => m[1]));
    for (const link of new Set([...text.matchAll(/\]\(#(step-\d+)\)/g)].map((m) => m[1]))) {
        if (!anchorIds.has(link)) {
            found.push(`the link #${link} has no anchor`);
        }
    }
    for (const block of pairs.blocks.filter((b) => b.kind === 'pair' && b.openemr.length === 1 && b.omnisyn.length === 1)) {
        const view = viewOfFee(block.openemr[0]);
        if (view !== undefined && pairOrder[pairOrder.indexOf(block.openemr[0].n) + 1] !== view.n) {
            found.push(`the claim view ${view.n} does not follow its fee step ${block.openemr[0].n} directly`);
        }
    }
    return found;
}

/** The lines after the observation of a fee step: the token on its bill and the link to its insurer view. */
function insurerLinks(step, record) {
    if (step.kind !== 'fee' || viewOfFee(step) === undefined) {
        return [];
    }
    const view = viewOfFee(step);
    const parts = [];
    if (record && !record.failed && record.tokenSource === 'printout') {
        parts.push(labels.tokenOnBill.replace('{token}', tick(record.printoutToken)).replace('{viewStep}', view.n), '');
    } else if (record && !record.failed && record.tokenSource === 'panel') {
        parts.push(labels.tokenFromPanel.replace('{token}', tick(record.patientToken)).replace('{viewStep}', view.n), '');
    }
    parts.push(labels.insurerViewLink.replace('{viewStep}', view.n), '');
    return parts;
}

/** An example of how many claims a token narrows the list to, from the first captured claim step; empty when none is captured. */
function rowExample() {
    const first = steps.filter((s) => s.kind === 'claimview').map((s) => records.get(s.id)).find((r) => r && !r.failed && typeof r.rowPosition === 'number');
    return first === undefined ? '' : `(in this capture the list for \`${first.searchedBy}\` holds ${first.rowsOnPage} claims, and the claim of step ${first.step} is row ${first.rowPosition} of them)`;
}

/** What the capture recorded about the estimate number on the printouts (the printout pictures are photographed from the real print answer). */
function printoutSentence() {
    const printed = [...records.values()].filter((r) => r.kind !== 'claimview' && !r.failed && typeof r.printoutShot === 'string');
    if (printed.length === 0) {
        return 'No printout has been captured yet.';
    }
    const wrong = printed.filter((r) => typeof r.printoutClaimRef !== 'string' || r.printoutClaimRef === '' || r.printoutClaimRef !== r.claimRef);
    if (wrong.length > 0) {
        throw new MissingFieldError(`observed.json: the printout of ${wrong.map((r) => r.id).join(', ')} does not carry an estimate number (printoutClaimRef) equal to the claim reference of the Check (claimRef); the insurer step would open another claim than the bill names`);
    }
    return `In this capture ${printed.length} printouts were photographed (the pictures of "Printout after Save" in the fee steps); every one carries the estimate number, and on every one it equals the claim reference of the Check of that step, which is the claim the insurer step opens.`;
}

/** The intro of group L, with the counts read from scenarios.json (never typed). */
function insurerIntroBlock() {
    const rows = steps.filter((s) => s.group === 'L');
    const fees = steps.filter((s) => s.kind === 'fee');
    const count = (test) => String(fees.filter(test).length);
    const decided = (name) => count((f) => f.claimDecision?.decision === name);
    const fill = (paragraph) => paragraph
        .replaceAll('{provenanceDate}', scenarios.lifecycleProvenance.capturedOn)
        .replaceAll('{provenanceCommit}', scenarios.lifecycleProvenance.omnisynCommit)
        .replaceAll('{range}', rows.length === 0 ? 'no step' : `steps ${rows[0].n} to ${rows.at(-1).n}`)
        .replaceAll('{count}', String(rows.length))
        .replaceAll('{claims}', String(fees.length))
        .replaceAll('{notFinalisable}', count((f) => !f.lifecycle.finalise))
        .replaceAll('{finalisable}', count((f) => f.lifecycle.finalise))
        .replaceAll('{straight}', count((f) => f.lifecycle.route === 'STRAIGHT_THROUGH'))
        .replaceAll('{referred}', count((f) => f.lifecycle.route === 'REFERRED'))
        .replaceAll('{approve}', decided('APPROVED'))
        .replaceAll('{hold}', decided('HELD'))
        .replaceAll('{decline}', decided('DECLINED'))
        .replaceAll('{second}', count((f) => f.secondApproval !== undefined))
        .replaceAll('{settled}', count((f) => f.lifecycle.endState === 'SETTLEMENT_INSTRUCTED'))
        .replaceAll('{rejected}', count((f) => f.lifecycle.endState === 'REJECTED'))
        .replaceAll('{awaiting}', count((f) => f.lifecycle.endState === 'AWAITING_ASSESSOR'))
        .replaceAll('{checkedOnly}', count((f) => f.lifecycle.endState === 'CHECKED'))
        .replaceAll('{printoutSentence}', printoutSentence())
        .replaceAll('{rowExample}', rowExample())
        .replaceAll('{taskSteps}', taskStepNumbers());
    return insurerText.intro.map(fill).join('\n\n');
}

/** The table "Every claim as the insurer sees it": one row per claimview step, from its record. */
function insurerClaimsBlock() {
    const views = steps.filter((s) => s.kind === 'claimview');
    const heading = '| Step | Scenario | Token on the bill, and where it was read | Claim | OmniSyn status | Finalised by | Route | Decision | Second approval | End state |\n|---|---|---|---|---|---|---|---|---|---|';
    const rows = views.map((view) => {
        const record = records.get(view.id) ?? null;
        if (!usable(record)) {
            return `| ${view.n} | ${view.scenario} | not captured | | | | | | | |`;
        }
        needFields(record, ['searchedBy', 'tokenSource', 'claimRef', 'statusStored', 'finalise', 'secondApproval', 'lifecycleAfter'], `the record of ${view.id}`);
        const fee = feeOfView(view);
        const where = record.tokenSource === 'printout' ? `printout of step ${fee.n}` : `result panel of step ${fee.n} (no printout)`;
        const finalised = record.finalise === null ? 'not finalisable' : tick(record.finalise.user);
        const route = record.finalise === null ? 'none' : tick(record.finalise.route);
        let decision = 'none (paid by OmniSyn)';
        if (record.finalise === null) {
            decision = 'none';
        } else if (record.claimDecision !== undefined) {
            needFields(record, ['auditRef'], `the decision record of ${view.id}`);
            decision = `${record.claimDecision.button}: ${cell(record.claimDecision.reason)} (${tick(record.auditRef)})`;
        }
        const second = record.secondApproval === null ? 'none' : `${tick(record.secondApproval.user)}: ${tick(record.secondApproval.decision)} (${tick(record.secondApproval.auditRef)})`;
        return `| ${view.n} | ${view.scenario} | ${tick(record.searchedBy)}, ${where} | ${tick(record.claimRef)} | ${cell(record.statusStored)} | ${finalised} | ${route} | ${decision} | ${second} | ${tick(record.lifecycleAfter.state)} |`;
    });
    return `${heading}\n${rows.join('\n')}`;
}

function trailObserved(step, record) {
    const head = `Observed in the capture of ${record.capturedOn}:`;
    const line = (items) => `${head}\n\n${items.map((item) => `- ${item}`).join('\n')}`;
    switch (step.id) {
    case 'trail-dropdown':
        return line([
            `The "Demo scenario" dropdown is offered on the new sheet: ${yes(record.dropdownPresentOnNewSheet)}; it lists ${record.dropdownOptionCount} scenarios, ${step.scenario} among them: ${yes((record.dropdownOptionIds ?? []).includes(step.scenario))}. The entries are: ${needList(record, 'dropdownOptionLabels').map((label) => `"${label}"`).join(', ')}.`,
            `Chosen: "${record.dropdownOption}". Confirm text: "${record.dropdownConfirmText}"`,
            `Page reloaded: ${yes(record.dropdownReloaded)}. The page read back after the fill equals the scenario of \`capture/scenarios.json\`: ${yes(record.dropdownFillMatches)}.`,
            `Toolbar after the fill: claim type ${tick(record.claimType)}, care setting ${tick(record.careSetting)}, gross ${tick(record.gross)}. After the reload the sheet counts as saved: ${yes(record.sheetSavedAfter)}; the dropdown is still offered: ${yes(record.dropdownPresentAfter)}.`,
        ]);
    case 'trail-check':
        return line([
            `Status ${tick(record.observedStatus ?? 'no answer')}; the scenario's expected status is ${tick(record.expectedStatus)}, matched: ${yes(record.matchesExpectation)}.`,
            `The panel shows the claim reference ${tick(record.claimRef)}, Bill ${amount(record.bill)}, the settlement total ${amount(record.total)} (the same number as the Bill, or the Claimable total when MAF made the Bill the gross), and the patient token ${tick(record.patientToken)}.`,
            `The Check sent claim type ${tick(needValue(record, 'claimTypeSent'))} and care setting ${tick(needValue(record, 'careSettingSent'))} (the values the toolbar held when the button was pressed).`,
            `The panel offers "Print patient cost estimate": ${yes(record.printButtonPresent)}.`,
        ]);
    case 'trail-print-before-save':
        return line([
            `The sheet counts as saved before Print: ${yes(record.sheetSavedBeforePrint)}; code lines on the page: ${record.linesOnPageBeforePrint}; saved billing lines: ${record.savedLineCount === null ? 'not recorded' : record.savedLineCount}.`,
            `Confirm box shown: ${yes(record.confirmShown)} (${record.confirmType}). Its text equals the \`data-omnisyn-print-confirm\` text of the button: ${yes(record.confirmTextEqualsButtonAttribute)}. Text: "${record.confirmText}"`,
            `The confirmation was accepted; items listed in the printout: ${yes(record.itemsListed)}, item rows ${(record.printoutItems ?? []).length}. Note under the button: "${record.noteShown}"`,
            `Printout total ${tick(record.printoutTotal)} equals the panel Bill: ${yes(record.printoutTotalCents === record.panelTotalCents)}; you pay today ${tick(record.printoutPay)}; payer rows ${record.printoutPayerRows}; the printout carries the patient name: ${yes(record.printoutNameShown)} (the synthetic name, not recorded here); print requests seen: ${record.printRequests} (the first, withheld, wrote no audit event).`,
        ]);
    case 'trail-save-reopen':
        return line([
            `Save pressed: ${yes(record.saveSubmitted)}. The check before Save returned claim ${tick(record.saveClaimRef)}, the same claim as step ${stepNo('trail-check')}: ${yes(record.sameClaimAsStep69)}, status ${tick(record.saveCheckStatus ?? 'no answer')}, Bill ${amount(record.saveCheckBill)}, settlement total ${amount(record.saveCheckTotal)}; check requests seen ${record.saveCheckRequests}; Continue pressed: ${yes(record.continuePressed)}.`,
            `After reopening the visit the sheet counts as saved: ${yes(record.savedMarker)}.`,
            `Claim type ${tick(record.claimTypeValue)}: disabled ${yes(record.claimTypeDisabled)}, equal to the one the Check used (${tick(record.claimTypeOfCheck)}).`,
            `Care setting ${tick(record.careSettingValue)}: disabled ${yes(record.careSettingDisabled)}, equal to the one the Check used (${tick(record.careSettingOfCheck)}).`,
            `Gross ${tick(record.grossValue)}: read only ${yes(record.grossReadOnly)}; the saved fees add up to ${record.savedFeeCents === null ? 'no readable sum' : tick(record.savedFeeCents / 100)}.`,
            `The "Demo scenario" dropdown is offered: ${yes(record.demoDropdownPresent)}.`,
        ]);
    case 'trail-check-print-saved':
        return line([
            `Status ${tick(record.observedStatus ?? 'no answer')}, claim reference ${tick(record.claimRef)} (the same as that of step ${stepNo('trail-check')}: ${yes(record.sameClaimAsStep69)}; the same as that of the Save: ${yes(record.sameClaimAsSave)}; re-checking the same content returns the same claim), Bill ${amount(record.bill)}, settlement total ${amount(record.total)}. The locked values posted were claim type ${tick(record.claimTypeUsed)} and care setting ${tick(record.careSettingUsed)}.`,
            `Confirm box shown: ${yes(record.confirmShown)}. Items listed in the printout: ${yes(record.itemsListed)}; note under the button: ${record.noteShown ? 'shown' : 'none'}.`,
            `Printout total ${tick(record.printoutTotal)} equals the panel Bill: ${yes(record.printoutTotalCents === record.panelTotalCents)}, item rows ${(record.printoutItems ?? []).length}, the item amounts add up to the printout total: ${yes(record.itemSumCents !== null && record.itemSumCents === record.printoutTotalCents)}; you pay today ${tick(record.printoutPay)}; the printout carries the patient name: ${yes(record.printoutNameShown)} (the synthetic name, not recorded here).`,
            ...(record.printoutItems ?? []).map((item) => `Item: ${item.description}, ${tick(item.fee)}.`),
        ]);
    case 'trail-print-audit-log':
        return line([
            `Logs filter "Name of Events": ${tick(record.eventFilter)}. Printouts produced by this capture: ${record.printoutsProduced}.`,
            `Rows of the event ${tick('omnisyn-estimate-print')}: ${(record.printRows ?? []).length}; rows of the refused event: ${record.refusedRows}; rows of other events with that prefix: ${record.otherEventRows}. One row per printout produced, and no row of the refused event: ${yes(record.auditRowsMatch)}.`,
            ...(record.printRows ?? []).map((row) => `Row: user ${tick(row.user)}, success ${tick(row.success)}, comment ${tick(row.comment)}.`),
        ]);
    case 'trail-held-s34':
        return line([
            `Status ${tick(record.observedStatus ?? 'no answer')}; the scenario's expected status is ${tick(record.expectedStatus)}, matched: ${yes(record.matchesExpectation)}.`,
            `Claim reference ${tick(record.claimRef)}, Bill ${amount(record.bill)}, settlement total ${amount(record.total)}, accident reference ${tick(record.accidentRef)}. The Check sent claim type ${tick(needValue(record, 'claimTypeSent'))} and care setting ${tick(needValue(record, 'careSettingSent'))}.`,
            `A "Print patient cost estimate" button on the panel: ${yes(record.printButtonPresent)}. The module refuses to print a BLOCKED or UNPRICED claim, so nothing is printed in this step.`,
        ]);
    case 'omnisyn-claims-list': {
        (record.claims ?? []).forEach((claim) => needFields(claim, ['claimRef', 'member', 'claimType', 'status', 'claimableTotal', 'knownTotal', 'source', 'matchesPanel'], `the claim row of ${claim?.claimRef}`));
        const rows = (record.claims ?? []).map((claim) => `| ${fromSteps(claim)} | ${tick(claim.claimRef)} | ${cell(claim.member)} | ${cell(claim.claimType)} | ${cell(claim.status)} | ${amount(claim.claimableTotal)} | ${amount(claim.knownTotal)} | ${cell(claim.source)} | ${yes(claim.matchesPanel)} |`);
        const labelNote = 'The Status column of this table gives the status the OmniSyn API answers; the OmniSyn screen shows its own display label for a status (in the screenshot a BLOCKED claim reads "FIX BEFORE SENDING"), so the words on the screen can differ from this column.';
        return `${head}\n\n| From steps | Claim | Member | Type | Status | Claimable total | Known total | Source | Equals the panel |\n|---|---|---|---|---|---|---|---|---|\n${rows.join('\n')}\n\n${labelNote}\n\nRows on the page filtered by Source \`OPENEMR\`: ${needValue(record, 'rowsOnPage')} (observed); distinct claims of the trail: ${(record.claims ?? []).length}.`;
    }
    case 'omnisyn-claim-detail-held':
        return line([
            `Claim ${tick(record.claimRef)}, source ${tick(record.source)}, status ${tick(record.claimStatus)} (the API status; the OmniSyn screen shows its own display label for a status, for example "FIX BEFORE SENDING" for BLOCKED); accident ${tick(record.accidentRef)}, status now ${tick(record.accidentStatus)}; a decision recorded on the claim: ${yes(record.decisionRecorded)}.`,
            ...(record.tasks ?? []).map((task) => `Task ${tick(task.taskRef)}, type ${tick(task.taskType)}, state ${tick(task.state)}.`),
            `Pending ${tick(needValue(record, 'createdTask').taskType)} tasks on the held claim (observed): ${needList(record, 'tasks').filter((task) => task.taskType === needValue(record, 'createdTask').taskType && task.state === 'PENDING').length}. ${needValue(record, 'olderPendingTasks').length === 0 ? `Exactly one pending ${tick(needValue(record, 'createdTask').taskType)} task is on the claim: the task the Check of step ${stepNo('trail-held-s34')} created, ${tick(needValue(record, 'createdTask').taskRef)}.` : `The task the Check of step ${stepNo('trail-held-s34')} created is ${tick(needValue(record, 'createdTask').taskRef)}; the claim page lists ${needValue(record, 'olderPendingTasks').length} more pending task(s) of that type (${needValue(record, 'olderPendingTasks').map((task) => tick(task.taskRef)).join(', ')}), which the capture reports as a PROBLEM.`}`,
            `The task is listed under "What a human still owns" on the page: ${yes(record.taskListedOnPage)}.`,
        ]);
    case 'omnisyn-queue-held':
        return line([
            `Accident ${tick(record.accidentRef)}: task ${tick(record.taskRef)} (the task created by the check of step ${stepNo('trail-held-s34')}), type ${tick(record.taskType)}, patient ${tick(record.patient)}, accident status ${tick(record.accidentStatus)}. It is the task of the held claim on Screen 4: ${yes(record.sameTaskAsScreen4)}.`,
            `Pending tasks per patient of the trail: ${Object.entries(record.pendingTasksByPatient ?? {}).map(([token, n]) => `${token} ${n}`).join(', ') || 'none recorded'}.`,
            `Decisions sent by the capture so far: ${record.decisionsPosted}. The task was selected to show its evidence; the decision form was not used.`,
        ]);
    case 'omnisyn-audit-validations': {
        (record.validations ?? []).forEach((v) => needFields(v, ['claimRef', 'patient', 'action', 'validationResult', 'split', 'viaIntegration', 'found'], `the audit row of ${v?.claimRef}`));
        const rows = (record.validations ?? []).map((v) => `| ${fromSteps(v)} | ${tick(v.claimRef)} | ${cell(v.patient)} | ${cell(v.action)} | ${cell(v.validationResult)} | ${amount(v.split)} | ${yes(v.viaIntegration)} | ${cell(actorLabel(v))} | ${yes(v.found)} |`);
        const access = record.accessLog ?? {};
        return `${head}\n\n- Chain status: ${record.chain || 'not shown'}.\n- Rows of the Access log read: ${access.listed ? `${access.rowsRead}, of which ${access.rowsNamingTrailClaims} name a claim of the trail (reported, not asserted)` : 'the Access log is not shown to this user'}.\n- e-LOG desk before the first and after the last check of the trail: pending requests "${record.elogBefore?.pendingRequests}" and "${record.elogAfter?.pendingRequests}", episode rows ${record.elogBefore?.episodeRows} and ${record.elogAfter?.episodeRows}; unchanged: ${yes(record.elogUnchanged)}.\n- Decisions or other writes sent to OmniSyn by group K: decisions ${record.decisionsPosted}, other writes ${record.otherWrites}.\n\n| From steps | Claim | Patient | Action | Validation result | Split (total) | Came through an integration | Actor | Row found |\n|---|---|---|---|---|---|---|---|---|\n${rows.join('\n')}`;
    }
    default:
        return `${head} the step completed.`;
    }
}

/** A list field of a group K record that must be there. */
function needList(record, key) {
    const value = needValue(record, key);
    if (!Array.isArray(value)) {
        throw new MissingFieldError(`observed.json: "${key}" of ${record.id} is not a list`);
    }
    return value;
}

/** A field of a group K record that must be there (null is allowed, undefined is not). */
function needValue(record, key) {
    needFields(record, [key], `the record of ${record.id}`);
    return record[key];
}

/** The steps whose checks one distinct claim or audit row answers, as step numbers. */
const fromSteps = (entry) => (entry.fromSteps ?? [entry.fromStep]).map((id) => stepNo(id)).join(', ');

/** The range of the steps of group K, from scenarios.json. */
function kRangeSentence() {
    const k = steps.filter((s) => s.group === 'K');
    return k.length === 0 ? 'no step' : `steps ${k[0].n} to ${k.at(-1).n}`;
}

/** The table "Where a check shows up in OmniSyn": one row per check of the trail, from the records of steps 69 to 78. */
function omnisynRecordsBlock() {
    const checks = [['trail-check', 'Check on the new sheet'], ['trail-save-reopen', 'Check before Save'], ['trail-check-print-saved', 'Check on the saved sheet'], ['trail-held-s34', 'Held claim (S34)']];
    const claims = stepRecord('omnisyn-claims-list');
    const queue = stepRecord('omnisyn-queue-held');
    const audit = stepRecord('omnisyn-audit-validations');
    const heading = '| Step | Check | Claim reference | Status | Settlement total / Bill | Claims (Screen 4) | Audit (Screen 3) | Work Queue (Screen 6) | e-LOG (Screen 7) |\n|---|---|---|---|---|---|---|---|---|';
    if (![claims, queue, audit].some(usable)) {
        return 'Not captured yet.';
    }
    const elog = usable(audit) && audit.elogBefore
        ? `not applicable: the module sends no e-LOG request; pending requests "${audit.elogBefore.pendingRequests}" before and "${audit.elogAfter?.pendingRequests}" after, episode rows ${audit.elogBefore.episodeRows} and ${audit.elogAfter?.episodeRows}`
        : 'not applicable: the module sends no e-LOG request (counts not recorded)';
    const rows = checks.map(([id, label]) => {
        const raw = stepRecord(id);
        // The check before Save is recorded in the fields of step 71 with a Save prefix.
        const own = id === 'trail-save-reopen' && usable(raw)
            ? { claimRef: raw.saveClaimRef, observedStatus: raw.saveCheckStatus, total: raw.saveCheckTotal, bill: raw.saveCheckBill, patientToken: (stepRecord('trail-check') ?? {}).patientToken }
            : raw;
        if (!usable(raw)) {
            return `| ${stepNo(id)} | ${label} | not captured | | | | | | |`;
        }
        const inClaims = usable(claims) ? (claims.claims ?? []).find((claim) => claim.claimRef === own.claimRef) : undefined;
        const inAudit = usable(audit) ? (audit.validations ?? []).find((v) => v.claimRef === own.claimRef) : undefined;
        const pending = usable(queue) ? (queue.pendingTasksByPatient ?? {})[own.patientToken] : undefined;
        const taskText = id === 'trail-held-s34' && usable(queue)
            ? `task ${tick(queue.taskRef)} (${queue.taskType}) pending`
            : pending === undefined ? 'not recorded' : `${plural(pending, 'pending task', 'pending tasks')} for the patient`;
        return `| ${stepNo(id)} | ${label} | ${tick(own.claimRef)} | ${tick(own.observedStatus)} | ${amount(own.total)} / ${amount(own.bill)} | ${inClaims ? `listed, source ${inClaims.source}, status ${inClaims.status}` : 'not found'} | ${inAudit && inAudit.found ? `VALIDATED row ${tick(inAudit.auditRef)}` : 'not found'} | ${taskText} | ${elog} |`;
    });
    return `${heading}\n${rows.join('\n')}\n\nOmniSyn answers the same fee-sheet content with the same claim: re-checking it returns the same claim reference, so the Check, the check before Save and the Check on the saved sheet are one claim, listed once on Screen 4 and answered by one audit row, and the printouts of the trail carry that one reference.`;
}

/**
 * Numbers and ids that hand-written step text quotes from the capture ({waitedSeconds}, {resetRows}, ...): read from
 * observed.json at render time, so they cannot go stale. A value that is not recorded renders as "not recorded".
 */
function textTokens() {
    const of = (id) => records.get(id) ?? {};
    const reset = String(of('reset-demo').text ?? '');
    const audit = String(of('replay-audit').notCheckedText ?? '');
    const number = (text, pattern) => (pattern.exec(text) ?? [])[1];
    // The timestamp is taken whole (fraction and Z included), never cut to the second.
    const entry = /ENC-([0-9a-f]{8})[0-9a-f]*: ([A-Z_]+) \(.*?(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?Z?)/.exec(audit) ?? [];
    const billingRows = number(reset, /Rows deleted per table.*?\bbilling (\d+)/);
    const counted = (value, one, many) => (typeof value === 'number' ? plural(value, one, many) : undefined);
    const outbox2 = of('replay-late-2').outbox;
    const outboxRecorded = outbox2 !== undefined && of('replay-late-1').outbox !== undefined;
    const pageWaiting = of('replay-late-2').pageEventsWaiting;
    // Only recorded facts are printed: without the hand-recorded SQL counts or an audit entry, the text says so.
    const waitText = of('replay-late-2').waitedSeconds ?? 'an unrecorded number of';
    const outboxSentence = outboxRecorded
        ? `Recorded in this capture (the outbox counts are SQL counts hand-recorded by \`record-outbox.mjs\`, not produced by the page): before the restore the outbox held ${plural(of('replay-late-1').outbox.waiting, 'waiting event', 'waiting events')} (step 37); after the wait it held ${outbox2.waiting} waiting and ${outbox2.delivered} delivered, ${outbox2.failed} failed (see the observed line below).`
        : `In this capture the outbox row counts (\`record-outbox.mjs\`, SQL counts) were not recorded, so the delivery was not observed${typeof pageWaiting === 'number' ? `; the settings page showed ${plural(pageWaiting, 'event', 'events')} waiting after the wait of ${waitText} s for the retry` : ''}.`;
    const outboxTail = outboxRecorded
        ? 'The row stays in the table, marked recorded, until Reset demo deletes it. The settings page counts only unrecorded rows, so after the delivery it reads "Events waiting to be recorded: 0". This capture does not record which trigger of the background service ran the delivery (the in-app browser poller or a cron-style call); the delivery is shown only by the counts.'
        : 'Expected, not observed in this capture: the row stays in the table, marked recorded, until Reset demo deletes it, and the settings page counts only unrecorded rows, so after a delivery it would read "Events waiting to be recorded: 0". This capture does not record which trigger of the background service ran a delivery (the in-app browser poller or a cron-style call), and it shows no delivery.';
    const auditSentence = entry[3] === undefined
        ? 'In this capture the list was empty: no "not checked" entry had reached OmniSyn when the page was photographed, so no encounter, reason or time of it is quoted here.'
        : `The list "Checks that did not run" shows ${counted(of('replay-audit').notCheckedItems, 'entry', 'entries')} in this capture: \`ENC-${entry[1]}...\`, ${entry[2]}, occurred at ${entry[3]}.`;
    return {
        outboxSentence,
        outboxTail,
        auditSentence,
        waitedSeconds: of('replay-late-2').waitedSeconds,
        outbox1Waiting: (of('replay-late-1').outbox ?? {}).waiting,
        outbox1WaitingEvents: counted((of('replay-late-1').outbox ?? {}).waiting, 'waiting event', 'waiting events'),
        outbox2Waiting: (of('replay-late-2').outbox ?? {}).waiting,
        outbox2Delivered: (of('replay-late-2').outbox ?? {}).delivered,
        outbox2Failed: (of('replay-late-2').outbox ?? {}).failed,
        auditItems: of('replay-audit').notCheckedItems,
        auditEntries: counted(of('replay-audit').notCheckedItems, 'entry', 'entries'),
        auditEncounter: entry[1],
        auditReason: entry[2],
        auditOccurred: entry[3],
        resetPatients: number(reset, /Demo patients deleted (\d+)/),
        resetRows: number(reset, /Rows deleted (\d+)/),
        resetQueued: number(reset, /Queued events removed (\d+)/),
        resetBilling: billingRows,
        resetBillingRows: billingRows === undefined ? undefined : plural(Number(billingRows), 'billing row', 'billing rows'),
    };
}

function fillTokens(paragraph) {
    const tokens = textTokens();
    // {step:S15} is the README step number of the step with that id.
    const withSteps = paragraph.replace(/\{step:([\w-]+)\}/g, (whole, id) => {
        const hit = steps.find((s) => s.id === id);
        return hit ? hit.n : whole;
    });
    return withSteps.replace(/\{(\w+)\}/g, (whole, name) => (name in tokens ? String(tokens[name] ?? 'not recorded') : whole));
}

function stepBlock(step) {
    const record = records.get(step.id);
    const text = texts[step.slug] ?? {};
    const parts = [`<a id="step-${step.n}"></a>`, `### Step ${step.n}: ${step.title}`, '', `**System:** ${systemLine(step)}.`, '', pairLine(step), ''];
    // {capturedOn} in a text is the date of this step's record, so a hand-written sentence never carries a stale date.
    const dated = (paragraph) => fillTokens(paragraph.replaceAll('{capturedOn}', record && record.capturedOn ? record.capturedOn : 'the latest capture'));
    for (const paragraph of text.preface ?? []) {
        parts.push(dated(paragraph), '');
    }
    if (text.description) {
        parts.push(dated(text.description), '');
    } else if (step.group === 'L') {
        parts.push(dated(insurerDescription(step)), '');
    } else if (step.kind === 'fee') {
        parts.push(feeInput(step, record), '');
    }
    if (step.kind === 'fee') {
        parts.push(expectedLine(step), '');
    }
    for (const note of text.notes ?? []) {
        parts.push(dated(note), '');
    }
    if (step.id === 'replay-late-1') {
        parts.push('Expected: the badge "OmniSyn: not checked" with a reason, and the Save goes on (fail open); the module queues the skipped check.', '');
    }
    parts.push(observedText(step, record), '');
    if (record && !record.failed && Array.isArray(record.lines) && record.lines.length > 0) {
        parts.push(linesTable(record), '');
    }
    parts.push(...insurerLinks(step, record));
    parts.push(`![input](screenshots/${imageName(step, 'input')})`, '', `![output](screenshots/${imageName(step, 'output')})`);
    parts.push(...printoutBlock(step, record));
    return parts.join('\n');
}

/** The file name of the printout picture a step's record names, or null (a step without a printout after Save). */
function printoutFile(step) {
    const record = records.get(step.id);
    return record && !record.failed && typeof record.printoutShot === 'string' ? record.printoutShot : null;
}

/** The "Printout after Save" lines of a step: what the capture recorded about the printout, then the picture. */
function printoutBlock(step, record) {
    const file = printoutFile(step);
    if (file === null) {
        // The first full capture wrote the reason as printoutSkippedReason; later captures write printoutSkipReason.
        let reason = record ? record.printoutSkipReason ?? record.printoutSkippedReason : undefined;
        // An earlier capture wrote "the panel offers no Print button" for answers whose panel did have the button (the
        // record says so itself: panelPrintButton true). The cause is then the capture's status rule, derived here from the record.
        if (record && record.printoutSkipReason === undefined && record.panelPrintButton === true && /offers no Print button/.test(String(reason ?? ''))) {
            reason = `the panel offers the Print button, but the capture that recorded this step took the printout after Save only for CLEARED and ADVISORY answers, and this answer is ${record.observedStatus}; no Save was attempted (the current capture script prints every answer whose panel offers the button)`;
        }
        return typeof reason === 'string' && reason !== '' ? ['', `**Printout after Save.** Not captured for this step: ${reason}.`] : [];
    }
    const money = (cents) => (typeof cents === 'number' ? (cents / 100).toFixed(2) : 'not readable');
    // A withheld printout carries no items; when the panel Bill is 0 it shows S$0, so it says so (recorded fields only).
    const weak = record.printoutItemsWithheld === true
        ? ` This printout is a weak illustration: ${record.printoutPanelTotalCents === 0 ? `the answer carries no bill (the panel Bill is ${money(0)}), so the module withheld the saved items and the picture shows ${tick(record.printoutTotal)}` : 'the module withheld the saved items, so the picture shows the total only'}; the saved fee lines are listed in the table above.`
        : '';
    const other = record.printoutSameStatusAsCheck === false ? ` The saved sheet locks its Gross to the sum of the saved fees (${tick(record.printoutGrossAfterSave)}), so this second Check answered ${tick(record.printoutSavedStatus)} and the printout belongs to that answer.` : '';
    const facts = record.printoutItemsWithheld === true
        ? `the saved fee sheet lines (together ${tick(money(record.printoutSavedFeeSumCents))}) do not add up to the Bill of the panel (${tick(money(record.printoutPanelTotalCents))}), so the module asked first (the confirm box was accepted) and printed the total only, without items; the printout total ${tick(record.printoutTotal)} equals the Bill of the panel (${yesNo(String(record.printoutTotalEqualsPanel === true))})`
        : `the printout lists ${record.printoutItemCount} saved fee sheet item(s), its total ${tick(record.printoutTotal)} equals the Bill of the panel (${yesNo(String(record.printoutTotalEqualsPanel === true))}), and no total-only confirm box appeared`;
    return ['', `**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": ${facts}. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.${other}${weak}`, '', `![printout](screenshots/${file})`];
}

function pngFiles() {
    return existsSync(SHOTS) ? readdirSync(SHOTS).filter((f) => f.endsWith('.png')).sort() : [];
}

function dropdownPngFiles() {
    return existsSync(SHOTS_DROPDOWN) ? readdirSync(SHOTS_DROPDOWN).filter((f) => f.endsWith('.png')).sort() : [];
}

function startPngFiles() {
    return existsSync(SHOTS_START) ? readdirSync(SHOTS_START).filter((f) => f.endsWith('.png')).sort() : [];
}

const lastCaptureDate = () => [...records.values()].map((r) => r.capturedOn).filter(Boolean).sort().at(-1) ?? 'not captured yet';

/** The record of a dropdown shot of the last capture, or null. */
const dropdownEntry = (spec) => (dropdownRecord && Array.isArray(dropdownRecord.shots) ? dropdownRecord.shots.find((e) => e.id === spec.id) ?? null : null);

/** An optional shot that the last capture recorded as not taken: it has no file and the README says why. */
const skippedShot = (spec) => spec.optional === true && dropdownEntry(spec) !== null && dropdownEntry(spec).captured === false;

const joinWords = (items) => (items.length > 1 ? `${items.slice(0, -1).join(', ')} and ${items.at(-1)}` : items.join(''));

function shotsSummary() {
    const files = pngFiles();
    const sizes = files.map((f) => statSync(join(SHOTS, f)).size);
    const dates = [...records.values()].map((r) => r.capturedOn).filter(Boolean).sort();
    const first = dates[0];
    const last = dates.at(-1);
    const when = !first ? 'No capture of this redo has been recorded yet' : first === last ? `Screenshots were captured on ${first}` : `Screenshots were captured between ${first} and ${last}`;
    const kb = (bytes) => Math.round(bytes / 1024);
    return `${when} with the script in [\`capture/\`](capture/) (see "Regenerate the screenshots"). There are ${files.length} PNG files (${steps.length} steps, an input and an output each, and ${files.length - steps.length * 2} printout pictures taken after a Save); the largest is ${kb(Math.max(0, ...sizes))} KiB and together they are ${kb(sizes.reduce((a, b) => a + b, 0))} KiB (1 KiB = 1024 bytes). The dropdown pictures of "Fill a scenario from the fee sheet" are ${dropdownPngFiles().length} more PNG files in [\`screenshots-dropdown/\`](screenshots-dropdown/), not counted above. The ${startPngFiles().length} start state pictures of "Start state of the OmniSyn database" are in [\`screenshots-start/\`](screenshots-start/), not counted above either.`;
}

/** The facts of the PDF file itself (readme-text.json, "pdf"): they belong to that file, not to the folder as it is now. */
const pdfFacts = JSON.parse(readFileSync(join(HERE, 'readme-text.json'), 'utf8')).pdf;

function pdfNote() {
    const firstFee = steps.find((s) => s.kind === 'fee');
    const lastBefore = steps.filter((s) => s.group !== 'K' && s.group !== 'L').at(-1);
    const dates = [...records.values()].map((r) => r.capturedOn).filter(Boolean).sort();
    const early = dates.length === 0 ? '' : ` Every step from ${firstFee.n} to ${lastBefore.n} shows the current panel: the OMNISYN SG header, the "Print patient cost estimate" button, the payer table, the "Demo scenario" dropdown and the locked toolbar of a saved sheet (captured ${dates[0] === dates.at(-1) ? `on ${dates[0]}` : `between ${dates[0]} and ${dates.at(-1)}`}).`;
    return `Note: omnisyn-walkthrough.pdf is this README printed to PDF by [\`capture/make-pdf.mjs\`](capture/make-pdf.mjs) with headless Chromium (A4; steps ${steps[0].n} to ${steps.at(-1).n}; all ${pngFiles().length} step screenshots, the ${dropdownPngFiles().length} dropdown screenshots and the ${startPngFiles().length} start state screenshots embedded; ${pdfFacts.pages} pages), printed on ${pdfFacts.printedOn} from the README of that day. The step screenshots are ${steps.length * 2} input and output pictures and ${pngFiles().length - steps.length * 2} printouts taken after a Save. These figures are facts of that file: print it again (see "Regenerate the PDF") after the README or the screenshots change.${early} The links in the PDF are not clickable between files.\n\nNote: the fee column in the screenshots and \`observed.json\` shows the fee the dropdown fills from the scenario's own data (see the module README, "Demo scenario dropdown"); where a scenario declares none, it shows the catalogue price.`;
}

function pdfRegenerate() {
    return [
        'Run from the capture folder (no stack and no secret needed; it reads only `PLAYWRIGHT_CHROMIUM_PATH`, default `~/.cache/ms-playwright/chromium-1255/chrome-linux64/chrome`). The script stops with a non-zero exit code when a picture the README names is missing; `--check` only verifies that every picture exists.',
        '',
        '```bash',
        'cd docs/omnisyn/walkthrough/capture',
        'node render-readme.mjs --prune-stale   # refresh the README first',
        'node make-pdf.mjs --check              # every referenced picture exists',
        'node make-pdf.mjs                      # prints, reads the page count with pdfinfo, updates the README note and prints again until it is stable',
        'node make-pdf.mjs --verify             # no write: the PDF page count must equal the README note (exit 1 otherwise)',
        '```',
        '',
        'The note in the README holds the page count of the PDF it is printed into, so `make-pdf.mjs` closes the loop itself: it prints, reads the count with `pdfinfo` (poppler-utils; the script stops if it is missing), writes a differing count into the `pdf.pages` key of `readme-text.json`, runs `node render-readme.mjs` and prints again, at most 3 prints. Only the date in `pdf.printedOn` is still set by hand.',
    ].join('\n');
}

/** The counts of the "Fill a scenario" paragraph, from the module's scenario data file and scenarios.json. */
function dropdownCounts() {
    const rows = parityRows();
    const workbook = rows.filter((r) => /^S\d\d$/.test(r.id));
    const listedS = demoIds.filter((id) => /^S\d\d$/.test(id));
    const presets = demoIds.filter((id) => !/^S\d\d$/.test(id));
    return {
        listed: `${listedS.length} of the ${workbook.length}, plus the presets ${joinWords(presets)}`,
        withSteps: String(demoIds.filter((id) => steps.some((s) => s.kind === 'fee' && s.id === id)).length),
        total: String(demoIds.length),
    };
}

/** Why a step was not filled through the dropdown, from the facts of scenarios.json and the module's scenario list. */
function manualReason(step) {
    if (step.kind === 'gap') {
        return 'the gap step: it is not in the dropdown by design, and the capture only sets the claim type and opens "More OmniSyn fields" by hand';
    }
    if (!demoIds.includes(step.id)) {
        return 'a failure-injection step that the dropdown does not list';
    }
    return 'listed by the dropdown only once the site-local code exists';
}

function fillSummary() {
    const fee = feeSteps().map((s) => ({ s, r: records.get(s.id) })).filter(({ r }) => r && !r.failed);
    if (fee.length === 0) {
        return 'No fee-sheet step has been captured yet.';
    }
    const via = fee.filter(({ r }) => r.filledBy === 'dropdown');
    // The by-hand steps: every captured fee step the dropdown did not fill, plus the gap step (kind gap, S41).
    const hand = [
        ...fee.filter(({ r }) => r.filledBy !== 'dropdown').map(({ s }) => s),
        ...steps.filter((s) => s.kind === 'gap' && records.has(s.id) && !records.get(s.id).failed),
    ];
    const matched = via.filter(({ r }) => r.dropdownFillMatches === true);
    const withFill = via.length + hand.length;
    const handText = hand.length > 0 ? `${hand.length} by hand (${hand.map((s) => `${s.id}: ${manualReason(s)}`).join('; ')})` : '0 by hand';
    return `${plural(withFill, 'step', 'steps')} with a fill: ${via.length} through the dropdown (${via.map(({ s }) => s.id).join(', ')}), ${handText}. For ${matched.length === via.length ? (via.length === 1 ? 'that step' : `all ${via.length} dropdown steps`) : `${matched.length} of the ${via.length} dropdown steps`} the page read back after the fill equals the scenario of \`capture/scenarios.json\` (claim type, care setting, gross, "More OmniSyn fields", oncology rows and code lines).`;
}

function stylingSentence() {
    if (!styling) {
        return '';
    }
    const parts = [];
    if (styling.toolbar && styling.toolbar.checkButton) {
        parts.push(`the Check button has the classes ${tick(styling.toolbar.checkButton.classes)}`);
    }
    if (styling.toolbar && styling.toolbar.demoSelect) {
        parts.push(`the dropdown ${tick(styling.toolbar.demoSelect.classes)}`);
    }
    if (styling.badge) {
        parts.push(`the status badge of ${styling.badge.step} ${tick(styling.badge.classes)} (${styling.badge.text})`);
    }
    return parts.length > 0 ? `Styling, read from the page by the capture (\`styling\` in \`capture/observed.json\`): ${parts.join('; ')}. These are the Bootstrap classes of the OpenEMR theme.` : '';
}

/**
 * The section "Start state of the OmniSyn database": what group S read on Screens 4, 6 and 7 before any other group ran, with the three
 * pictures. Every figure and message is the one recorded in observed.json (startState), nothing is typed here.
 */
function startStateBlock() {
    const intro = 'These pictures and figures come from group S of the capture. It runs first, opens no OpenEMR visit and only reads: before the first check of the walkthrough the OmniSyn web app must show Screens 4, 6 and 7 empty. The capture stops with a PROBLEM line when they are not, because then the database is not a fresh pair started with `SEED_DEMO_HISTORY=off`. They are not among the numbered steps; the files are in [`screenshots-start/`](screenshots-start/). The reference data of OmniSyn (patients, accident records and their usage, demo users) is not empty and the walkthrough relies on it.';
    if (!startRecord) {
        return `${intro}\n\nNot captured yet.`;
    }
    for (const [key, keys] of [['claims', ['rows', 'emptyMessage']], ['queue', ['pendingTasks', 'pendingDecisionsTile', 'decidedTile', 'emptyMessage']], ['elog', ['pendingRequests', 'episodeRows', 'emptyMessages']], ['audit', ['rows', 'chain']]]) {
        needFields(startRecord[key] ?? {}, keys, `the startState.${key} record of observed.json`);
    }
    const { claims, queue, elog, audit } = startRecord;
    const lines = [intro, ''];
    for (const spec of startSpec.shots) {
        lines.push(`**Screen ${spec.screen}.** ${spec.caption}`, '', `![${spec.id}: Screen ${spec.screen}](screenshots-start/${spec.file})`, '');
    }
    lines.push(
        'Read by the capture (`startState` in `capture/observed.json`):',
        '',
        `- Screen 4, Claims: ${claims.rows} claim row(s); the page says "${claims.emptyMessage}"`,
        `- Screen 6, Work Queue: ${queue.pendingTasks} pending task(s); the tile "Pending decisions" reads ${tick(queue.pendingDecisionsTile)} and the tile "Decided" reads ${tick(queue.decidedTile)}; the page says "${queue.emptyMessage}"`,
        `- Screen 7, e-LOG Payer Desk: pending requests ${tick(elog.pendingRequests)}, ${elog.episodeRows} episode row(s); the page says ${elog.emptyMessages.map((message) => `"${message}"`).join(' and ')}`,
        `- Screen 3, Audit (recorded, not asserted): ${audit.rows} row(s) on the first page of 100${Array.isArray(audit.actions) && audit.actions.length > 0 ? `, of the action(s) ${audit.actions.map(tick).join(', ')}` : ''}; chain status "${audit.chain || 'not shown'}". The row count and the actions were observed. The audit trail of a database with no demo history is not necessarily empty: OmniSyn's \`integration:create\` command appends an \`INTEGRATION_CREATED\` row to it in the same transaction as the integration (OmniSyn \`packages/db/sql/migrations/028_integration_admin.sql\`, lines 150-151), and the walkthrough creates an integration before group S runs. Whether the recorded row is that one is read from the recorded action(s) above; where they are not listed, the origin of the rows was not investigated beyond that source.`,
    );
    return lines.join('\n');
}

function dropdownBlock() {
    const intro = `These pictures show the dropdown itself. They were taken in group A on the visit of \`${demo.patient}\`, right after step 04, and no check was pressed, so they draw no OmniSyn usage. They are not among the ${steps.length * 2} step screenshots; the files are in [\`screenshots-dropdown/\`](screenshots-dropdown/).`;
    if (!dropdownRecord) {
        return `${intro}\n\nNot captured yet.`;
    }
    if (dropdownRecord.failed) {
        return `${intro}\n\nThe dropdown capture stopped (${dropdownRecord.error}).`;
    }
    const lines = [intro, ''];
    for (const spec of demo.shots) {
        const entry = dropdownEntry(spec);
        lines.push(`**${spec.id}.** ${spec.caption}`, '');
        if (skippedShot(spec)) {
            lines.push(`This picture was not taken: ${entry.reason}.`, '');
            continue;
        }
        lines.push(`![${spec.id}: ${spec.action}](screenshots-dropdown/${spec.file})`, '');
        if (entry && spec.action === 'busy' && typeof entry.busyTextInViewport === 'boolean') {
            lines.push(`Measured on the page right before the picture: the busy text is ${entry.busyTextInViewport ? 'inside' : 'NOT inside'} the visible area, and so is the toolbar (${entry.toolbarInViewport ? 'yes' : 'no'}) and the status area (${entry.statusAreaInViewport ? 'yes' : 'no'}).`, '');
        }
        if (entry && entry.replaced) {
            const codes = (list) => (list.length > 0 ? list.map((l) => `${l.type} ${l.code}${l.deleted ? ' (ticked for deletion)' : ''}`).join(', ') : 'none');
            lines.push(`Read back from the page: before the choice the code lines were ${codes(entry.linesBefore)}; after it ${codes(entry.linesAfter)}. The line of ${entry.replaced} ${entry.replacedLineGone ? 'is no longer on the page' : 'IS STILL on the page'}.`, '');
        }
    }
    if (dropdownRecord.confirmText) {
        lines.push(`The browser asks for a confirmation after each choice (a native dialog, which a screenshot cannot show). Its text in this capture: "${dropdownRecord.confirmText}"`, '');
    }
    if ([...records.values()].some((r) => Array.isArray(r.lines) && r.lines.some((l) => l.descriptionBlank === true))) {
        lines.push(`**Diagnosis lines.** In this capture a diagnosis added by the dropdown shows its code but a blank description (core's code-adding path does not look diagnosis descriptions up). The module now fills the stored ICD10 description into the line on screen after the reload (display only, Save unchanged, the same text core stores); this capture was taken before that change. Steps affected in this capture: ${[...records.values()].filter((r) => Array.isArray(r.lines) && r.lines.some((l) => l.descriptionBlank === true)).map((r) => r.id).join(', ')}.`, '');
    }
    lines.push(`The list has ${dropdownRecord.optionCount} scenarios (the options of the module's \`data/demo_scenarios.json\`).`, '', fillSummary());
    const trailDrop = steps.find((s) => s.id === 'trail-dropdown');
    const trailSaved = steps.find((s) => s.id === 'trail-save-reopen');
    const trailBefore = steps.find((s) => s.id === 'trail-print-before-save');
    const trailAfter = steps.find((s) => s.id === 'trail-check-print-saved');
    if (trailDrop && trailSaved && trailBefore && trailAfter) {
        lines.push('', `The dropdown is offered on a new fee sheet only. Choosing a scenario adds its lines to the page, but they are not stored until Save, so the sheet is still new after the choice; every step from ${steps.find((s) => s.kind === 'fee').n} to ${steps.filter((s) => s.group !== 'K' && s.group !== 'L').at(-1).n} follows this rule in the current capture. Step ${trailDrop.n} shows the choice on a new sheet, step ${trailBefore.n} the print before Save (total only), step ${trailSaved.n} the sheet after Save (claim type and care setting from the last Check, locked, Gross read only, no dropdown) and step ${trailAfter.n} the print with the items after Save.`);
    }
    const style = stylingSentence();
    if (style !== '') {
        lines.push('', style);
    }
    return lines.join('\n');
}

/** The sentence about the code descriptions in the screenshots, from the code lines the capture read. */
function lineDescriptionSentence() {
    const lines = [...records.values()].filter((r) => r.group !== 'K' && !r.failed && Array.isArray(r.lines)).flatMap((r) => r.lines.map((l) => ({ ...l, step: r.id })));
    const blank = (l) => l.descriptionBlank === true || l.description === '';
    const shown = lines.filter((l) => !blank(l));
    const base = 'The fee-sheet screenshots show the seeded text and fee of the code lines, taken from the seeded code lists (`data/catalogue/` of the module), not placeholder names.';
    if (lines.length === 0) {
        return `${base} No code line has been recorded yet.`;
    }
    const kinds = ['CPT4', 'HCPCS', 'ICD10'].map((type) => ({ type, n: shown.filter((l) => l.type === type).length })).filter(({ n }) => n > 0);
    const blanks = lines.filter(blank);
    const blankText = blanks.length === 0 ? 'No line shows an empty description.' : `${plural(blanks.length, 'line shows', 'lines show')} no description, only the code: ${blanks.map((l) => `${l.type} ${l.code} of ${l.step}`).join(', ')} (a diagnosis added through the dropdown showed its code only when this was captured; the module now fills its stored description in, see "Diagnosis lines" under "The dropdown in screenshots").`;
    return `${base} In this capture ${plural(shown.length, 'line', 'lines')} show a description (${kinds.map(({ type, n }) => `${n} ${type}`).join(', ')}). ${blankText}`;
}

/** The steps added after the first 40 (groups I and J): their count and range, from scenarios.json. */
function moreStepsSentence() {
    const added = steps.filter((s) => s.group === 'I' || s.group === 'J');
    if (added.length === 0) {
        return 'no scenario';
    }
    return `${added.length} scenarios (steps ${added[0].n} to ${added.at(-1).n})`;
}

function seedCounts() {
    const c = catalogue.manifest.counts;
    return `${c.tosp} TOSP procedure codes (CPT4), ${c.services} \`OS-\` service lines (HCPCS), ${c.icd10} ICD10 diagnoses and ${c.prices} prices (the counts of \`data/catalogue/manifest.json\`)`;
}

const feeSteps = () => steps.filter((s) => s.kind === 'fee' || s.id === 'replay-late-1');

function statusBlock() {
    const rows = feeSteps().map((s) => ({ s, r: records.get(s.id) })).filter(({ r }) => r && !r.failed);
    if (rows.length === 0) {
        return 'No fee-sheet step of this redo has been captured yet.';
    }
    const reported = rows.filter(({ s }) => s.reportOnly === true);
    const plain = rows.filter(({ s }) => !s.divergent && s.reportOnly !== true);
    const differ = plain.filter(({ r }) => !r.matchesExpectation).map(({ s }) => s.id);
    const noAnswer = rows.filter(({ r }) => r.observedStatus === null).map(({ s }) => s.id);
    const divergent = rows.filter(({ s }) => s.divergent && s.reportOnly !== true);
    const reproduced = divergent.filter(({ r }) => r.divergenceConfirmed).map(({ s }) => s.id);
    const notReproduced = divergent.filter(({ r }) => !r.divergenceConfirmed).map(({ s }) => `${s.id} (observed ${r_status(rows, s.id)})`);
    const amountDiffs = plain.filter(({ s, r }) => r.observedStatus === s.expected.status && !r.matchesExpectation && s.expected.amounts).map(({ s }) => s.id);
    const statusDiffs = differ.filter((id) => !amountDiffs.includes(id));
    const divergentText = divergent.length === 1 ? 'is a recorded divergence' : 'are recorded divergences';
    const differText = differ.length > 0
        ? `${statusDiffs.length > 0 ? `the status differs for ${statusDiffs.join(', ')}` : 'no status differs'}${amountDiffs.length > 0 ? `; ${amountDiffs.join(', ')} matches on the status and differs on the amounts` : ''}. "Divergence notes" lists each with the status OmniSyn answered; a cause is given there only where one is recorded.`
        : 'no status differs.';
    const reportedText = reported.length > 0 ? ` No expectation is recorded for ${reported.map(({ s }) => s.id).join(', ')}; the status OmniSyn answered is reported, not asserted (${reported.map(({ s, r }) => `${s.id}: ${r.observedStatus ?? 'no answer'}`).join(', ')}).` : '';
    return [
        `Fee-sheet steps captured: ${rows.length}${divergent.length > 0 ? `, of which ${divergent.length} ${divergentText} of the live run. Of the other ${plain.length}` : `. Of these ${plain.length}`}, ${plain.length - differ.length} match the fixture and ${differ.length} differ: ${differText} No OmniSyn status returned: ${noAnswer.join(', ') || 'none'}.${reportedText}`,
        `Recorded divergences reproduced: ${reproduced.join(', ') || 'none'}. Recorded divergences that answered differently: ${notReproduced.join(', ') || 'none'}.`,
        'The "Expected (walkthrough)" column is the walkthrough\'s own expectation. For ERR-25 and UNPRICED it is not the OmniSyn fixture\'s (see their sections: the fixture says BLOCKED for ERR-25, and UNPRICED uses a site-local code, not the fixture\'s); for S33 and the other steps, including steps 41 and later (the scenarios added after the first 40), it equals the fixture status.',
        'The checks were answered by a local OmniSyn stack (see "Which OmniSyn API to point at"). All observed statuses are listed under "Divergence notes".',
    ].join('\n\n');
}

function r_status(rows, id) {
    const hit = rows.find(({ s }) => s.id === id);
    return hit ? hit.r.observedStatus : 'none';
}

function divergenceBlock() {
    const lines = ['All dates below are the capture dates recorded in `capture/observed.json`.', '', '| Step | Id | Class | Expected (walkthrough) | Recorded live (2026-12-14) | Observed in this capture |', '|---|---|---|---|---|---|'];
    for (const s of feeSteps().filter((x) => x.id !== 'replay-late-1')) {
        const r = records.get(s.id);
        const recorded = liveCell(s);
        const observed = !r || r.failed ? 'not captured' : `${tick(r.observedStatus ?? 'no answer')}${(r.observedErrors ?? []).length > 0 ? `, error codes ${r.observedErrors.join(', ')}` : ''}${s.expected && s.expected.amounts ? amountsOf(r) : ''}`;
        lines.push(`| ${s.n} | ${s.id} | ${s.klass} | ${s.expected ? `${s.expected.status}${expectedAmounts(s.expected.amounts)}` : 'none recorded'} | ${recorded} | ${observed} |`);
    }
    lines.push('');
    const differing = liveDifferences();
    lines.push(`The "Recorded live (2026-12-14)" column compares the status of the module's recorded live run (\`docs/evidence/clerk-parity-live-2026-12-14.json\`, the status it records, codes in brackets) with the engine fixture status that this walkthrough expects, for steps 41 and later (the first 40 rows keep the meaning they had: "same as expected" unless a divergence is recorded in scenarios.json): "same as expected" when they are equal, "not recorded" when that file has no entry for the id. ${differing.length === 0 ? 'No row differs.' : `The recorded run differs from the fixture for ${differing.map(({ s }) => s.id).join(', ')}.`} These are differences between the 2026-12-14 recorded run and the engine fixture, not between this capture and the fixture: this capture (${lastCaptureDate()}) observed ${differing.length === 0 ? 'the fixture status for every row' : differing.map(({ s }) => { const r = records.get(s.id); return `${s.id} ${r && !r.failed ? tick(r.observedStatus ?? 'no answer') : 'not captured'}`; }).join(', ')}.`, '');
    for (const s of steps.filter((x) => !x.divergent && texts[x.slug] && texts[x.slug].divergence)) {
        const r = records.get(s.id);
        const observed = r && !r.failed ? tick(r.observedStatus ?? 'no answer') : 'not captured';
        lines.push(`- **${s.id}** (step ${s.n}, history): fixture ${tick(s.expected.status)}. ${texts[s.slug].divergence} **Observed here: ${observed}.**`);
    }
    for (const s of steps.filter((x) => x.divergent)) {
        const r = records.get(s.id);
        const observed = r && !r.failed ? tick(r.observedStatus ?? 'no answer') : 'not captured';
        const note = texts[s.slug] && texts[s.slug].divergence ? ` ${texts[s.slug].divergence}` : '';
        lines.push(`- **${s.id}** (step ${s.n}): fixture ${tick(s.expected.status)}, recorded live ${tick(s.recordedLive.status)}.${note} **Observed here: ${observed}.**${r && !r.failed ? (r.divergenceConfirmed ? ' The recorded divergence reproduced.' : ' The recorded divergence did not reproduce.') : ''}`);
    }
    lines.push('- **S41 and ERR-28** are not run: see step 20.');
    return lines.join('\n');
}

function amountsOf(r) {
    const a = r.observedAmounts;
    return a && (a.corporate !== null || a.cash !== null) ? `, corporate ${a.corporate}, cash ${a.cash}` : '';
}

function checkedBlock() {
    const lines = ['| Step | Id | Status word observed | Expected codes (fixture) | Codes printed on the panel |', '|---|---|---|---|---|'];
    for (const s of feeSteps().filter((x) => x.id !== 'replay-late-1' && (x.expected && (x.expected.errors ?? []).length > 0))) {
        const r = records.get(s.id);
        const seen = r && !r.failed ? ((r.observedErrors ?? []).join(', ') || 'none read from the panel') : 'not captured';
        lines.push(`| ${s.n} | ${s.id} | ${r && !r.failed ? tick(r.observedStatus ?? 'no answer') : 'not captured'} | ${s.expected.errors.join(', ')} | ${seen} |`);
    }
    lines.push('', 'The capture reads the status word on the panel (`data-omnisyn-status`) for every fee-sheet step and the error codes from the full text of the panel, which prints the codes of the answer ("OmniSyn codes: ..."). The last column lists the codes read from the panel; "none read from the panel" would mean the panel text held no code.');
    return lines.join('\n');
}

function parityRows() {
    const rows = [];
    for (const line of readFileSync(PARITY, 'utf8').split('\n')) {
        const hit = /^\| (S\d\d|ERR-\d\d|REPLAY|UNPRICED) \| (SYN-P\d\d) \| ([RPG]) \|/.exec(line);
        if (hit) {
            rows.push({ id: hit[1], patient: hit[2], klass: hit[3] });
        }
    }
    return rows;
}

/** How the rows are covered, counted from coverage.json and scenarios.json, never typed. */
function coverageSummary(rows) {
    const kinds = [
        [/^Captured, steps? \d/, 'captured in a step of their own'],
        [/^Performed with the OmniSyn back-office/, 'performed with the OmniSyn back-office'],
        [/^Partly performed/, 'partly performed'],
        [/^Gap by design/, 'gaps by design'],
        [/^Same mechanism as/, 'covered by the mechanism of another captured row, without screenshots of their own'],
    ];
    const counts = kinds.map(([pattern, label]) => ({ label, n: rows.filter((r) => pattern.test(coverage[r.id] ?? '')).length })).filter(({ n }) => n > 0);
    const uncaptured = demoIds.filter((id) => !steps.some((s) => s.id === id));
    const dropdown = uncaptured.length === 0 ? `Every scenario that the Demo scenario dropdown lists (${demoIds.length}) has a step with screenshots in this walkthrough.` : `The dropdown scenarios without a step of their own: ${uncaptured.join(', ')}.`;
    return `Of the ${rows.length} rows, ${counts.map(({ n, label }) => `${n} ${label}`).join(', ')}. ${dropdown}`;
}

/** The step of the insurer view of a scenario, derived from scenarios.json: appended to its coverage text. */
function insurerCoverage(id) {
    const view = steps.find((s) => s.kind === 'claimview' && s.scenario === id);
    return view === undefined ? '' : `. The insurer's view of the claim: step ${view.n}`;
}

function coverageBlock() {
    const rows = parityRows();
    const count = (k) => rows.filter((r) => r.klass === k).length;
    const lines = [
        `[\`CLERK_PARITY.md\`](../../../interface/modules/custom_modules/oe-module-omnisyn/docs/CLERK_PARITY.md) has ${rows.length} scenario rows (${count('R')} R reproducible, ${count('P')} P partial, ${count('G')} G gap). ${coverageSummary(rows)} Every id appears once, with the class of that file.`,
        '',
        '| Id | Patient | Class | Coverage |',
        '|---|---|---|---|',
        ...rows.map((r) => `| ${r.id} | ${r.patient} | ${r.klass} | ${coverage[r.id] ?? 'MISSING'}${insurerCoverage(r.id)} |`),
    ];
    return lines.join('\n');
}

function replaceBlock(text, name, content) {
    const pattern = new RegExp(`(<!-- BEGIN ${name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')} -->)[\\s\\S]*?(<!-- END ${name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')} -->)`);
    if (!pattern.test(text)) {
        throw new Error(`marker pair not found in README.md: ${name}`);
    }
    const inline = !content.includes('\n') && text.match(pattern)[0].indexOf('\n') < 0;
    return text.replace(pattern, (_, begin, end) => (inline ? `${begin}${content}${end}` : `${begin}\n${content}\n${end}`));
}

function expectedImages() {
    return steps.flatMap((s) => [imageName(s, 'input'), imageName(s, 'output'), ...(printoutFile(s) === null ? [] : [printoutFile(s)])]);
}

function render() {
    let text = readFileSync(README, 'utf8');
    text = replaceBlock(text, 'shots-summary', shotsSummary());
    text = replaceBlock(text, 'pdf-note', pdfNote());
    text = replaceBlock(text, 'pdf-regenerate', pdfRegenerate());
    text = replaceBlock(text, 'line-descriptions', lineDescriptionSentence());
    text = replaceBlock(text, 'capture-date', lastCaptureDate());
    text = replaceBlock(text, 'capture-date-2', lastCaptureDate());
    text = replaceBlock(text, 'dropdown-listed', dropdownCounts().listed);
    text = replaceBlock(text, 'dropdown-with-steps', dropdownCounts().withSteps);
    text = replaceBlock(text, 'dropdown-total', dropdownCounts().total);
    text = replaceBlock(text, 'dropdown-demo', dropdownBlock());
    text = replaceBlock(text, 'start-state', startStateBlock());
    text = replaceBlock(text, 'more-steps', moreStepsSentence());
    text = replaceBlock(text, 'live-differences', liveDifferences().map(({ s, live }) => `${s.id} (${live.status ?? 'no status'})`).join(', '));
    text = replaceBlock(text, 'seed-counts', seedCounts());
    text = replaceBlock(text, 'seed-counts-2', seedCounts());
    text = replaceBlock(text, 'omnisyn-records', omnisynRecordsBlock());
    text = replaceBlock(text, 'k-range', kRangeSentence());
    text = replaceBlock(text, 'insurer-intro', insurerIntroBlock());
    text = replaceBlock(text, 'insurer-claims', insurerClaimsBlock());
    text = replaceBlock(text, 'status', statusBlock());
    text = replaceBlock(text, 'coverage', coverageBlock());
    text = replaceBlock(text, 'divergence', divergenceBlock());
    text = replaceBlock(text, 'checked', checkedBlock());
    for (const step of steps) {
        text = replaceBlock(text, `step:${step.id}`, stepBlock(step));
    }
    return text;
}

function checkDropdownImages(text) {
    const found = [];
    const files = dropdownPngFiles();
    const referenced = [...text.matchAll(/!\[[^\]]*\]\(screenshots-dropdown\/([^)]+)\)/g)].map((m) => m[1]);
    for (const spec of demo.shots) {
        if (skippedShot(spec)) {
            if (files.includes(spec.file)) {
                found.push(`${spec.file} exists in screenshots-dropdown/ but observed.json says the shot was not taken`);
            }
            if (referenced.includes(spec.file)) {
                found.push(`${spec.file} is referenced in the README but observed.json says the shot was not taken`);
            }
            continue;
        }
        const count = referenced.filter((r) => r === spec.file).length;
        if (count !== 1) {
            found.push(`${spec.file} is referenced ${count} times in the README`);
        }
        if (!files.includes(spec.file)) {
            found.push(`${spec.file} does not exist in screenshots-dropdown/`);
            continue;
        }
        const bytes = readFileSync(join(SHOTS_DROPDOWN, spec.file));
        if (bytes.length === 0 || bytes.subarray(0, 8).toString('hex') !== '89504e470d0a1a0a') {
            found.push(`${spec.file} is not a valid PNG`);
        }
        if (bytes.length > MAX_PNG_BYTES) {
            found.push(`${spec.file} is larger than 400 KiB`);
        }
    }
    for (const name of files.filter((f) => !demo.shots.some((spec) => spec.file === f))) {
        found.push(`${name} is in screenshots-dropdown/ but no dropdownDemo shot refers to it`);
    }
    return found;
}

function checkStartImages(text) {
    const found = [];
    const files = startPngFiles();
    const referenced = [...text.matchAll(/!\[[^\]]*\]\(screenshots-start\/([^)]+)\)/g)].map((m) => m[1]);
    for (const spec of startSpec.shots) {
        const count = referenced.filter((r) => r === spec.file).length;
        if (count !== 1) {
            found.push(`${spec.file} is referenced ${count} times in the README`);
        }
        if (!files.includes(spec.file)) {
            found.push(`${spec.file} does not exist in screenshots-start/`);
            continue;
        }
        const bytes = readFileSync(join(SHOTS_START, spec.file));
        if (bytes.length === 0 || bytes.subarray(0, 8).toString('hex') !== '89504e470d0a1a0a') {
            found.push(`${spec.file} is not a valid PNG`);
        }
        if (bytes.length > MAX_PNG_BYTES) {
            found.push(`${spec.file} is larger than 400 KiB`);
        }
    }
    for (const name of files.filter((f) => !startSpec.shots.some((spec) => spec.file === f))) {
        found.push(`${name} is in screenshots-start/ but no startState shot refers to it`);
    }
    return found;
}

function check(text) {
    const problems = [];
    const expected = expectedImages();
    const files = pngFiles();
    const referenced = [...text.matchAll(/!\[[^\]]*\]\(screenshots\/([^)]+)\)/g)].map((m) => m[1]);
    for (const name of expected) {
        const count = referenced.filter((r) => r === name).length;
        if (count !== 1) {
            problems.push(`${name} is referenced ${count} times in the README`);
        }
        if (!files.includes(name)) {
            problems.push(`${name} does not exist in screenshots/`);
        } else {
            const bytes = readFileSync(join(SHOTS, name));
            if (bytes.length === 0 || bytes.subarray(0, 8).toString('hex') !== '89504e470d0a1a0a') {
                problems.push(`${name} is not a valid PNG`);
            }
            if (bytes.length > MAX_PNG_BYTES) {
                problems.push(`${name} is larger than 400 KiB`);
            }
        }
    }
    for (const name of files.filter((f) => !expected.includes(f))) {
        problems.push(`${name} is in screenshots/ but no step refers to it`);
    }
    problems.push(...checkDropdownImages(text));
    problems.push(...checkStartImages(text));
    for (const step of steps) {
        if (!text.includes(`### Step ${step.n}: `)) {
            problems.push(`heading of step ${step.n} is missing`);
        }
    }
    problems.push(...checkPairs(text));
    const ids = parityRows().map((r) => r.id);
    const normal = (value) => value.toLowerCase().replace(/[^a-z0-9]/g, '');
    for (const s of steps.filter((x) => x.recordedLive && !x.divergent)) {
        const live = evidence.get(s.id);
        if (!live || live.status !== s.recordedLive.status || live.errors.join() !== s.recordedLive.errors.join()) {
            problems.push(`${s.id}: recordedLive in scenarios.json does not equal the evidence file`);
        }
    }
    for (const id of demoIds.filter((demoId) => !steps.some((s) => s.id === demoId))) {
        problems.push(`the dropdown lists ${id} but scenarios.json has no step for it`);
    }
    for (const id of ids) {
        const phrase = coverage[id];
        if (!phrase || !PHRASES.some((p) => p.test(phrase))) {
            problems.push(`coverage of ${id} does not use an allowed phrase`);
            continue;
        }
        const own = /^Captured, step (\d+)/.exec(phrase);
        if (own !== null) {
            const target = steps[Number(own[1]) - 1];
            if (!target || !target.slug.startsWith(normal(id))) {
                problems.push(`coverage of ${id} says step ${own[1]}, which is not a step of ${id}`);
            }
        }
        for (const n of [...phrase.matchAll(/\bsteps? ([0-9][0-9 ,and-]*)/g)].flatMap((m) => m[1].match(/\d+/g) ?? [])) {
            if (Number(n) < 1 || Number(n) > steps.length) {
                problems.push(`coverage of ${id} cites step ${n}, which does not exist`);
            }
        }
    }
    for (const link of [...text.matchAll(/\]\(((?!https?:|#)[^)\s]+)\)/g)].map((m) => m[1])) {
        const target = join(WALKTHROUGH, link.split('#')[0]);
        if (!existsSync(target)) {
            problems.push(`link ${link} does not resolve`);
        }
    }
    return problems;
}

const argv = process.argv.slice(2);
if (argv.includes('--prune-stale')) {
    const expected = new Set(expectedImages());
    for (const file of pngFiles().filter((f) => !expected.has(f))) {
        unlinkSync(join(SHOTS, file));
        process.stdout.write(`removed stale ${file}\n`);
    }
    const expectedStart = new Set(startSpec.shots.map((spec) => spec.file));
    for (const file of startPngFiles().filter((f) => !expectedStart.has(f))) {
        unlinkSync(join(SHOTS_START, file));
        process.stdout.write(`removed stale screenshots-start/${file}\n`);
    }
    const expectedDropdown = new Set(demo.shots.map((spec) => spec.file));
    for (const file of dropdownPngFiles().filter((f) => !expectedDropdown.has(f))) {
        unlinkSync(join(SHOTS_DROPDOWN, file));
        process.stdout.write(`removed stale screenshots-dropdown/${file}\n`);
    }
}
let rendered;
try {
    rendered = render();
} catch (error) {
    if (!(error instanceof MissingFieldError)) {
        throw error;
    }
    // Explicit and non-zero in both modes: the README is not written from a record that lacks a field.
    process.stderr.write(`PROBLEM cannot render the README: ${error.message}\n`);
    process.exit(1);
}
if (argv.includes('--check')) {
    const problems = check(rendered);
    if (readFileSync(README, 'utf8') !== rendered) {
        problems.push('README.md is not up to date: run node render-readme.mjs');
    }
    problems.forEach((p) => process.stderr.write(`PROBLEM ${p}\n`));
    process.exit(problems.length > 0 ? 1 : 0);
}
writeFileSync(README, rendered);
process.stdout.write(`README.md rendered (${steps.length} steps)\n`);
