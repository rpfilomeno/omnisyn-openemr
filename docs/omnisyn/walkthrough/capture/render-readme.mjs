/**
 * Fills the generated blocks of ../README.md from scenarios.json, readme-text.json, coverage.json,
 * observed.json, the seeded catalogue manifest and the PNG files. The text between a pair of markers
 * (<!-- BEGIN name --> and <!-- END name -->) is replaced; everything outside the markers is hand-written.
 * No network call; secrets never reach observed.json, so none can reach the README.
 *
 * Usage: node render-readme.mjs            fill the blocks
 *        node render-readme.mjs --check    verify the README (links, images, steps, coverage); exit 0 or 1
 *        node render-readme.mjs --prune-stale   delete PNG files no step refers to, then fill the blocks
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
import { readObserved } from './observed.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const WALKTHROUGH = join(HERE, '..');
const README = join(WALKTHROUGH, 'README.md');
const SHOTS = join(WALKTHROUGH, 'screenshots');
const PARITY = join(WALKTHROUGH, '..', '..', '..', 'interface', 'modules', 'custom_modules', 'oe-module-omnisyn', 'docs', 'CLERK_PARITY.md');
const MAX_PNG_BYTES = 400 * 1024;
const PHRASES = [
    /^Captured, steps? \d/,
    /^Same mechanism as [\w-]+ \(step \d+\), not captured/,
    /^Performed with the OmniSyn back-office, steps? \d/,
    /^Partly performed, steps? \d/,
    /^Not performed \(module has no such call\): /,
    /^Gap by design, step \d/,
    /^In the dropdown, checked live, not screenshotted/,
];
const SCREEN_NAMES = { 2: 'External Registries', 3: 'Governance and Audit Trail', 6: 'Human-in-the-Loop Work Queue', 7: 'e-LOG Payer Desk' };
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
};
const PANEL_LABELS = { claimType: 'Claim type', careSetting: 'Care setting', gross: 'Gross SGD' };
const LINE_KINDS = { CPT4: 'a TOSP procedure', HCPCS: 'an OmniSyn service line', ICD10: 'a diagnosis' };

const scenarios = JSON.parse(readFileSync(join(HERE, 'scenarios.json'), 'utf8'));
const texts = JSON.parse(readFileSync(join(HERE, 'readme-text.json'), 'utf8')).steps;
const coverage = JSON.parse(readFileSync(join(HERE, 'coverage.json'), 'utf8')).coverage;
const steps = scenarios.steps;
steps.forEach((step, index) => {
    step.n = String(index + 1).padStart(2, '0');
});
const records = new Map(readObserved(scenarios.version).map((r) => [r.id, r]));
const catalogue = loadCatalogue();

const tick = (value) => `\`${value}\``;
const yesNo = (value) => (value === 'true' ? 'Yes' : value === 'false' ? 'No' : value);
const imageName = (step, kind) => `${step.n}-${step.slug}-${kind}.png`;
const sentence = (parts) => parts.filter((p) => p !== '').join(' ');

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

function feeInput(step) {
    const parts = [`Patient ${tick(step.patient)}.`];
    if (step.encounterDate) {
        parts.push(`Visit date (Date of Service on the New Encounter form): ${tick(step.encounterDate)}.`);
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
    let text = `Expected (class ${step.klass}): ${tick(want.status)}${expectedErrors(want.errors)}${expectedAmounts(want.amounts)}.`;
    if (want.saveBlocked === true) {
        text += ' Save is blocked and the page stays.';
    }
    if (want.saveBlocked === false) {
        text += ' Save is not blocked.';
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
    const rows = record.lines.map((l) => `| ${l.type} | ${tick(l.code)} | ${l.description} | ${l.fee ?? 'not shown'} |`);
    return ['Code lines as the fee sheet showed them (description and fee come from the seeded code lists):', '', '| Type | Code | Description shown | Fee shown |', '|---|---|---|---|', ...rows].join('\n');
}

function feeObserved(step, record) {
    const wantCodes = step.expected.errors ?? [];
    const seen = record.observedErrors ?? [];
    let text = `Observed in the capture of ${record.capturedOn}: ${record.observedStatus ? tick(record.observedStatus) : 'no OmniSyn answer'}`;
    if (seen.length > 0) {
        text += `, error codes ${seen.join(', ')}`;
    } else if (wantCodes.length > 0) {
        text += ` (message shown, not the code: the panel prints the message of the answer, the engine returns ${wantCodes.join(', ')})`;
    }
    const amounts = record.observedAmounts;
    if (amounts && (amounts.corporate !== null || amounts.cash !== null) && step.expected.amounts) {
        text += `; corporate ${amounts.corporate}, cash ${amounts.cash}`;
    }
    if (record.encounterDate) {
        text += `; visit dated ${record.encounterDate}`;
    }
    if (record.saveSubmitted !== null && record.saveSubmitted !== undefined) {
        text += record.saveSubmitted ? '; the Save button was pressed and the submit was not blocked' : '; Save was blocked (not submitted)';
    }
    return `${text}.`;
}

function backofficeObserved(step, record) {
    const lines = [];
    if (step.screen === 6) {
        for (const task of record.tasks ?? []) {
            if (task.taskRef === 'no task found') {
                lines.push(`- Accident ${tick(task.accidentRef)}: no task found in the pending queue.`);
            } else {
                lines.push(`- Accident ${tick(task.accidentRef)}: task ${tick(task.taskRef)}, type ${tick(task.taskType)}, answered "${task.answer}", recorded ${tick(task.decision ?? 'unknown')}.`);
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
            ? `- "Checks that did not run" is listed with ${record.notCheckedItems} entries (integration id hidden): the original "not checked" entries, not the late delivery.`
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

function stepBlock(step) {
    const record = records.get(step.id);
    const text = texts[step.slug] ?? {};
    const parts = [`### Step ${step.n}: ${step.title}`, '', `**System:** ${systemLine(step)}.`, ''];
    for (const paragraph of text.preface ?? []) {
        parts.push(paragraph, '');
    }
    if (text.description) {
        parts.push(text.description, '');
    } else if (step.kind === 'fee') {
        parts.push(feeInput(step), '');
    }
    if (step.kind === 'fee') {
        parts.push(expectedLine(step), '');
    }
    for (const note of text.notes ?? []) {
        parts.push(note, '');
    }
    if (step.id === 'replay-late-1') {
        parts.push('Expected: the badge "OmniSyn: not checked" with a reason, and the Save goes on (fail open); the module queues the skipped check.', '');
    }
    parts.push(observedText(step, record), '');
    if (record && !record.failed && Array.isArray(record.lines) && record.lines.length > 0) {
        parts.push(linesTable(record), '');
    }
    parts.push(`![input](screenshots/${imageName(step, 'input')})`, '', `![output](screenshots/${imageName(step, 'output')})`);
    return parts.join('\n');
}

function pngFiles() {
    return existsSync(SHOTS) ? readdirSync(SHOTS).filter((f) => f.endsWith('.png')).sort() : [];
}

function shotsSummary() {
    const files = pngFiles();
    const sizes = files.map((f) => statSync(join(SHOTS, f)).size);
    const dates = [...records.values()].map((r) => r.capturedOn).filter(Boolean).sort();
    const first = dates[0];
    const last = dates.at(-1);
    const when = !first ? 'No capture of this redo has been recorded yet' : first === last ? `Screenshots were captured on ${first}` : `Screenshots were captured between ${first} and ${last}`;
    const kb = (bytes) => Math.round(bytes / 1024);
    return `${when} with the script in [\`capture/\`](capture/) (see "Regenerate the screenshots"). There are ${files.length} PNG files (${steps.length} steps, an input and an output each); the largest is ${kb(Math.max(0, ...sizes))} KiB and together they are ${kb(sizes.reduce((a, b) => a + b, 0))} KiB (1 KiB = 1024 bytes).`;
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
    const plain = rows.filter(({ s }) => !s.divergent);
    const matched = plain.filter(({ r }) => r.matchesExpectation);
    const differ = plain.filter(({ r }) => !r.matchesExpectation).map(({ s }) => s.id);
    const noAnswer = rows.filter(({ r }) => r.observedStatus === null).map(({ s }) => s.id);
    const divergent = rows.filter(({ s }) => s.divergent);
    const reproduced = divergent.filter(({ r }) => r.divergenceConfirmed).map(({ s }) => s.id);
    const notReproduced = divergent.filter(({ r }) => !r.divergenceConfirmed).map(({ s }) => `${s.id} (observed ${r_status(rows, s.id)})`);
    const amountDiffs = plain.filter(({ s, r }) => r.observedStatus === s.expected.status && !r.matchesExpectation && s.expected.amounts).map(({ s }) => s.id);
    const statusDiffs = differ.filter((id) => !amountDiffs.includes(id));
    const divergentText = divergent.length === 1 ? 'is a recorded divergence' : 'are recorded divergences';
    const differText = differ.length > 0
        ? `${statusDiffs.length > 0 ? `the status differs for ${statusDiffs.join(', ')}` : 'no status differs'}${amountDiffs.length > 0 ? `; ${amountDiffs.join(', ')} matches on the status and differs on the amounts` : ''}. The cause of each difference is in "Divergence notes".`
        : 'no status differs.';
    return [
        `Fee-sheet steps captured: ${rows.length}${divergent.length > 0 ? `, of which ${divergent.length} ${divergentText} of the live run. Of the other ${plain.length}` : `. Of these ${plain.length}`}, ${plain.length - differ.length} match the fixture and ${differ.length} differ: ${differText} No OmniSyn status returned: ${noAnswer.join(', ') || 'none'}.`,
        `Recorded divergences reproduced: ${reproduced.join(', ') || 'none'}. Recorded divergences that answered differently: ${notReproduced.join(', ') || 'none'}.`,
        'The "Expected (walkthrough)" column is the walkthrough\'s own expectation. For ERR-25 and UNPRICED it is not the OmniSyn fixture\'s (see their sections: the fixture says BLOCKED for ERR-25, and UNPRICED uses a site-local code, not the fixture\'s); for S33 and the other steps it equals the fixture.',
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
        const recorded = s.recordedLive ? `${s.recordedLive.status}${s.recordedLive.errors.length > 0 ? ` (${s.recordedLive.errors.join(', ')})` : ''}` : 'same as expected';
        const observed = !r || r.failed ? 'not captured' : `${tick(r.observedStatus ?? 'no answer')}${(r.observedErrors ?? []).length > 0 ? `, error codes ${r.observedErrors.join(', ')}` : ''}${s.expected.amounts ? amountsOf(r) : ''}`;
        lines.push(`| ${s.n} | ${s.id} | ${s.klass} | ${s.expected.status}${expectedAmounts(s.expected.amounts)} | ${recorded} | ${observed} |`);
    }
    lines.push('');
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
    for (const s of feeSteps().filter((x) => x.id !== 'replay-late-1' && (x.expected.errors ?? []).length > 0)) {
        const r = records.get(s.id);
        const seen = r && !r.failed ? ((r.observedErrors ?? []).join(', ') || 'message shown, not the code') : 'not captured';
        lines.push(`| ${s.n} | ${s.id} | ${r && !r.failed ? tick(r.observedStatus ?? 'no answer') : 'not captured'} | ${s.expected.errors.join(', ')} | ${seen} |`);
    }
    lines.push('', 'The capture reads the status word on the panel (`data-omnisyn-status`) for every fee-sheet step and the error codes only where the panel prints them (the item line of the blocking dialog, for example). Where the last column says "message shown, not the code", the panel printed the message of the answer and the status word was observed; the expected codes are those the engine returns, from the fixture or the probe.');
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

function coverageBlock() {
    const rows = parityRows();
    const count = (k) => rows.filter((r) => r.klass === k).length;
    const lines = [
        `[\`CLERK_PARITY.md\`](../../../interface/modules/custom_modules/oe-module-omnisyn/docs/CLERK_PARITY.md) has ${rows.length} scenario rows (${count('R')} R reproducible, ${count('P')} P partial, ${count('G')} G gap). One representative per mechanism is captured; the rest are mapped here. Every id appears once, with the class of that file.`,
        '',
        '| Id | Patient | Class | Coverage |',
        '|---|---|---|---|',
        ...rows.map((r) => `| ${r.id} | ${r.patient} | ${r.klass} | ${coverage[r.id] ?? 'MISSING'} |`),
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
    return steps.flatMap((s) => [imageName(s, 'input'), imageName(s, 'output')]);
}

function render() {
    let text = readFileSync(README, 'utf8');
    text = replaceBlock(text, 'shots-summary', shotsSummary());
    text = replaceBlock(text, 'seed-counts', seedCounts());
    text = replaceBlock(text, 'seed-counts-2', seedCounts());
    text = replaceBlock(text, 'status', statusBlock());
    text = replaceBlock(text, 'coverage', coverageBlock());
    text = replaceBlock(text, 'divergence', divergenceBlock());
    text = replaceBlock(text, 'checked', checkedBlock());
    for (const step of steps) {
        text = replaceBlock(text, `step:${step.id}`, stepBlock(step));
    }
    return text;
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
    for (const step of steps) {
        if (!text.includes(`### Step ${step.n}: `)) {
            problems.push(`heading of step ${step.n} is missing`);
        }
    }
    const ids = parityRows().map((r) => r.id);
    for (const id of ids) {
        const phrase = coverage[id];
        if (!phrase || !PHRASES.some((p) => p.test(phrase))) {
            problems.push(`coverage of ${id} does not use an allowed phrase`);
            continue;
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
}
const rendered = render();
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
