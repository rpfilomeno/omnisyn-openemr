/**
 * Screenshot capture for the OmniSyn module walkthrough. It drives a headless Chromium through the OpenEMR
 * tabbed UI of a throwaway demo stack, runs the steps of scenarios.json (the fee sheet, the settings page and,
 * where the module has no call, the OmniSyn back-office screens 2, 3, 4, 6 and 7), and writes one input and one
 * output PNG per step plus observed.json. A fee step whose id the fee sheet's "Demo scenario" dropdown lists is filled
 * through that dropdown (confirm dialog accepted, fill read back and compared with scenarios.json); other fee steps
 * are filled by hand. Group A also photographs the dropdown itself (screenshots-dropdown/). Group K follows one check
 * from the dropdown to its records: the saved-sheet toolbar, the printed estimate, the OpenEMR audit row of the print
 * and the OmniSyn Claims, Work Queue and Audit screens, which it only reads. Group L shows the insurer's side of every
 * fee scenario: the claim found by the token on the bill, and the decision on every claim that is not CLEARED. It reads
 * settings from the environment only and never prints, types or stores a secret. Groups run alone: node capture.mjs --group B
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { existsSync, readFileSync, mkdirSync, unlinkSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { checkScenarioCodes, judgeLines, loadCatalogue } from './catalogue.mjs';
import { mergeRecords, OBSERVED_FILE, readObserved } from './observed.mjs';
import { MAX_PNG_BYTES, OmniSynWeb, shrinkPngIfLarge } from './omnisyn-web.mjs';
import { assertNoSecrets, maskAndAssertNoSecrets, scrub, secretValues, MASK_TEXT } from './secrets.mjs';
import process from 'node:process';
import { Buffer } from 'node:buffer';

const HERE = dirname(fileURLToPath(import.meta.url));
const SHOTS = join(HERE, '..', 'screenshots');
const SHOTS_DROPDOWN = join(HERE, '..', 'screenshots-dropdown');
const SHOTS_START = join(HERE, '..', 'screenshots-start');
const DEMO_DATA = join(HERE, '..', '..', '..', '..', 'interface', 'modules', 'custom_modules', 'oe-module-omnisyn', 'data', 'demo_scenarios.json');
const MODULE_PATH = '/interface/modules/custom_modules/oe-module-omnisyn/public/';
const FEE_SHEET_OFFSET_PX = 250;
const NEW_ENCOUNTER_WAIT_MS = 12000;
const PAUSE_BETWEEN_CHECKS_MS = 2500;
const VIEWPORT = { width: 1366, height: 900 };
const CLOSED_PORT_URL = 'http://localhost:1';
const RESET_PHRASE = 'RESET DEMO';
// The retry service runs every 5 minutes (execute_interval 300 s), so the default wait must outlast one interval.
const DEFAULT_OUTBOX_WAIT_S = 420;
// The order the groups run in. S is the start state of the OmniSyn database (read only, no steps of its own: it proves that Screens 4, 6 and 7
// are empty before anything else runs, so it comes first). H is the two dated steps (S36, S44): they must run first on a fresh stack, before any
// step has created today's visit for their patients. Their rows stay at their place in scenarios.json (the step
// numbers and screenshot names do not change). J is the two later-added dated steps (S29, S46): they run right after
// H, for the same reason. I is the other later-added dropdown scenarios (steps 41 and later): they run after B and
// before C, because S11 and S09 must come before S10 and S25 of group C (CDMP balances of SYN-P03). K is the trail
// from the dropdown to the OmniSyn records (steps 68 and later): it runs after G (read only on the OmniSyn side, and
// it uses the admin login for the OpenEMR audit log) and before F, which resets the demo. The rows of H, I, J and K
// are not in group order in the file (I, J and K are appended after F so that steps 01 to 40 keep their numbers),
// so the file order check below skips them. L is the insurer's view (steps 79 and later): it runs after G (it needs the
// claims, the printouts and the task decisions of the groups before it) and before K and F, and it gives the claim
// decisions of the insurer, so it needs a fresh pair like G.
const GROUP_ORDER = ['S', 'H', 'J', 'A', 'B', 'I', 'C', 'D', 'E', 'G', 'L', 'K', 'F'];
const OUT_OF_FILE_ORDER = ['S', 'H', 'I', 'J', 'K', 'L'];
const FILE_ORDER = GROUP_ORDER.filter((g) => !OUT_OF_FILE_ORDER.includes(g));
const BACKOFFICE_GROUPS = ['S', 'G', 'L', 'K', 'F'];
const ADMIN_GROUPS = ['D', 'K', 'F'];
const APPENDED_GROUPS = ['I', 'J', 'K', 'L'];
// The claim decisions of Screen 4 (API value and the name of the button), the task states and accident statuses of Screen 6.
const CLAIM_DECISIONS = { APPROVED: 'Approve', HELD: 'Hold for review', DECLINED: 'Decline' };
const TASK_DECISION_STATES = ['APPROVED', 'DECLINED'];
const ACCIDENT_STATUSES = ['UNCONFIRMED', 'CONFIRMED', 'DISPUTED', 'DISMISSED'];
const UNRESOLVED_ACCIDENT_STATUSES = ['UNCONFIRMED', 'DISPUTED'];
const SYNTHETIC_TAIL = '(synthetic data)';
const TOKEN_LABEL = 'Patient token';
const DECISION_PATH = /decision|decide|adjudicat/i;
// OmniSyn claim lifecycle (docs/work/omnisyn-walkthrough-claim-lifecycle/plan.md): who finalises, who decides, who approves a second time.
const ROUTES = ['STRAIGHT_THROUGH', 'REFERRED'];
const LIFECYCLE_END_STATES = ['CHECKED', 'SETTLEMENT_INSTRUCTED', 'AWAITING_ASSESSOR', 'REJECTED'];
const SECOND_DECISION = 'CONFIRMED';
const FINALISER_DEFAULT = 'clerk.tan';
const SECOND_APPROVER_DEFAULT = 'senior.lee';
const finaliserUser = (process.env.OMNISYN_WEB_FINALISE_USER ?? '') === '' ? FINALISER_DEFAULT : process.env.OMNISYN_WEB_FINALISE_USER;
const secondUser = (process.env.OMNISYN_WEB_SECOND_USER ?? '') === '' ? SECOND_APPROVER_DEFAULT : process.env.OMNISYN_WEB_SECOND_USER;
// K is not in the default run: it checks S34 on patients that group G also uses and needs its own fresh stacks.
const DEFAULT_GROUPS = GROUP_ORDER.filter((g) => g !== 'K');
const SYSTEMS = ['openemr-clerk', 'openemr-admin', 'omnisyn-backoffice'];
const BACKOFFICE_SCREENS = [2, 3, 4, 6, 7];
const PRINT_EVENT = 'omnisyn-estimate-print';
const PRINT_REFUSED_EVENT = 'omnisyn-estimate-print-refused';
const LOG_VIEW_PATH = '/interface/logview/logview.php';
const PRINTOUT_URL_PATH = '/__walkthrough_printout__.html';
const CODES_PATH = '/interface/patient_file/encounter/superbill_custom_full.php';
const PRICE_LEVEL_OPTION = 'standard';
const FILL_MODES = ['dropdown', 'manual'];
const DEMO_SELECT = '#omnisyn-demo-scenario';
const DEMO_PLACEHOLDER = 'Demo scenario';
const DIALOG_WAIT_MS = 15000;
const SCENARIO_SETTLE_MS = 60000;
const FILL_READBACK_MS = 15000;
const LINE_DESCRIPTION_WAIT_MS = 20000;
const BUSY_DELAY_MS = 4000;
const BUSY_LOOK_MS = 3000;
const OPEN_LIST_MAX_ROWS = 12;
const DROPDOWN_ACTIONS = ['placeholder', 'open-list', 'choose', 'busy'];

const USAGE = [
    'Usage: OPENEMR_BASE_URL=http://localhost:PORT node capture.mjs [--group A,B,...]',
    '',
    'Groups (run in this order, each on its own): S the start state of the OmniSyn database (read only, no OpenEMR visit: Screens 4, 6 and 7 must be empty,',
    '  as they are on a stack started with SEED_DEMO_HISTORY=off; it stops the run with a PROBLEM line when they are not; pictures go to screenshots-start/;',
    '  it has no numbered step and runs first, also before K: node capture.mjs --group S,K), H dated visits (S44, S36; FIRST, on a fresh stack, before any other group),',
    '  J dated visits of the later-added scenarios (S29, S46; right after H, same reason),',
    '  A setup (also photographs the Demo scenario dropdown into screenshots-dropdown/), B core,',
    '  I the other later-added dropdown scenarios (steps 41 and later; after B and before C: S11 and S09 before S10 and S25),',
    '  C clerk fields, D edge statuses, E gap by design,',
    '  G class P extras (module steps and OmniSyn back-office steps: the four Screen 6 task decisions), L the insurer in OmniSyn',
    '  (steps 79 and later: for every fee scenario the claim found on Screen 4 by the patient token read from its printout, then',
    '  OmniSyn\'s claim lifecycle: the clinic finalises the claim (Screen 4 has no finalise control, so the capture sends the request that',
    '  the product sends after an in-page check: POST /api/claims/<ref>/finalise as the finaliser user), OmniSyn proposes and routes it, only a referred claim gets',
    '  a first decision in the web app (OMNISYN_WEB_USER) and, for a decline or a large approval, a second approval by another user;',
    '  the queue and the audit trail afterwards; after G, needs the records of the groups before it and a fresh pair), K the trail from the dropdown to the OmniSyn records',
    '  (steps 68 and later: the saved-sheet toolbar, the printed estimate, the OpenEMR audit row of the print, and the OmniSyn',
    '  Claims, Work Queue and Audit screens, read only), F admin (last, destructive).',
    '  Re-runnable on the same stack state: A, B, D, E. Needs a fresh state first: H, J, I, C, G, L, K, F (L and G post decisions that cannot be repeated; I and J draw CDMP balances,',
    '  the shared accident policy and dated visits on the OmniSyn side; K checks SYN-P01 (three claims: Check, the check before Save, Check on the saved sheet) and SYN-P06, and a',
    '  patient has one visit a day). The groups need no extra variable: I and J use the clerk login only, like B; K needs the',
    '  admin login and the OmniSyn web variables like D and G.',
    '',
    'Options:',
    '  --group <letters>        comma list of groups, same as CAPTURE_GROUPS (default: S and all other groups except K, which runs on its own',
    '                           fresh stacks: node capture.mjs --group K)',
    '  --only <ids>             SMOKE MODE of group L (also CAPTURE_L_ONLY): only the claim steps of these fee scenarios (comma list,',
    '                           e.g. S01,S34); every real action and per-row assertion still runs, the queue and audit steps check',
    '                           only these claims; the run is partial and must not be committed',
    '  --check                  offline: validate scenarios.json against the seeded catalogue, no network, exit 0 or 1',
    '',
    'Environment (values are read from the process environment, never printed or stored):',
    '  OPENEMR_BASE_URL         required, base URL of the throwaway OpenEMR stack',
    '  OPENEMR_DEMO_PASSWORD    optional, password of the demo accounts (default: the documented demo password)',
    '  OPENEMR_ADMIN_USER       required for groups D, K and F, admin login (D creates the site-local code of step 19, K reads the',
    '                           audit log of the printouts, F is the admin group)',
    '  OPENEMR_ADMIN_PASSWORD   required for groups D, K and F, admin password',
    '  OMNISYN_WEB_URL          required for groups S, G, L, K and F, base URL of the OmniSyn web app',
    '  OMNISYN_WEB_USER         required for groups S, G, L, K and F, OmniSyn web demo user (chosen in the demo dropdown if shown)',
    '                           (group K reads the Claims, Work Queue, Audit and e-LOG screens, so the user needs the capabilities',
    '                           of all of them, as the OmniSyn demo user superuser.sg has; group L also gives the first decision of referred claims, which needs s4.adjudicate; finalising uses OMNISYN_WEB_FINALISE_USER, claim.finalise, and the second approval OMNISYN_WEB_SECOND_USER, claim.decide.second)',
    '  OMNISYN_WEB_PASSWORD     needed for groups G, L, K and F only when the login page has no demo dropdown (it covers OMNISYN_WEB_USER only)',
    '  OMNISYN_WEB_FINALISE_USER  group L, the OmniSyn demo user that finalises the claims (default clerk.tan, a clinic clerk); signs in through the',
    '                           demo dropdown only, no password variable. Screen 4 has no finalise control for a claim sent by the module, so the',
    '                           capture sends POST /api/claims/<ref>/finalise (body {}, the CSRF header, this user\'s session) as the product does after an in-page check',
    '  OMNISYN_WEB_SECOND_USER  group L, the OmniSyn demo user that gives the second approval in the web app (default senior.lee, a senior',
    '                           assessor); dropdown only. OmniSyn signs a demo user out after the idle time of the role, so the capture signs the user in',
    '                           again when a session is refused (HTTP 401 or the login page) and records it per step; sign-ins are not counted as writes.',
    '                           The three users (finalise, OMNISYN_WEB_USER, second) must differ',
    '  OMNISYN_BASE_URL, OMNISYN_INTEGRATION_ID, OMNISYN_INTEGRATION_KEY  optional here; if set, the script refuses to',
    '                           screenshot a page that still shows one of them',
    '  CAPTURE_GROUPS           comma list of groups, same as --group',
    '  CAPTURE_OUTBOX_WAIT_S    seconds group F waits for the outbox retry in step 38 (default 420, longer than the 5 minute retry interval)',
    '  CAPTURE_FILL             dropdown (default) or manual: dropdown fills every fee step the Demo scenario dropdown lists through',
    '                           that dropdown (confirm accepted, fill read back and compared with scenarios.json); manual adds',
    '                           the codes through the code search and fills the toolbar by hand, as the earlier captures did',
    '  PLAYWRIGHT_CHROMIUM_PATH optional, path of a Chromium binary',
    '',
    'Exit codes: 0 every step matched, 1 a step failed or differed, 2 missing or wrong configuration.',
].join('\n');

function fail2(message) {
    process.stderr.write(`${message}\n\n${USAGE}\n`);
    process.exit(2);
}

function parseGroups(argv, env) {
    let raw = env.CAPTURE_GROUPS ?? '';
    for (let i = 0; i < argv.length; i++) {
        if (argv[i] === '--group' && i + 1 < argv.length) {
            raw = argv[i + 1];
        } else if (argv[i].startsWith('--group=')) {
            raw = argv[i].slice('--group='.length);
        }
    }
    if (raw.trim() === '') {
        return new Set(DEFAULT_GROUPS);
    }
    const wanted = raw.split(',').map((g) => g.trim().toUpperCase()).filter((g) => g !== '');
    const unknown = wanted.filter((g) => !GROUP_ORDER.includes(g));
    if (unknown.length > 0 || wanted.length === 0) {
        fail2(`Unknown group: ${unknown.join(', ') || raw}. Groups are ${GROUP_ORDER.join(', ')}.`);
    }
    return new Set(wanted);
}

const argv = process.argv.slice(2);
const config = JSON.parse(readFileSync(join(HERE, 'scenarios.json'), 'utf8'));
const steps = config.steps;
steps.forEach((step, index) => {
    step.n = String(index + 1).padStart(2, '0');
});
const VERSION = config.version;
// The module's own list of dropdown scenarios: the ids the fee sheet's dropdown offers (UNPRICED only once the
// site-local code exists).
const demoData = JSON.parse(readFileSync(DEMO_DATA, 'utf8'));
const DEMO_IDS = new Set(demoData.scenarios.map((scenario) => scenario.id));

function validateDropdownDemo() {
    const found = [];
    const demo = config.dropdownDemo;
    if (!demo || typeof demo !== 'object' || !Array.isArray(demo.shots) || demo.shots.length === 0) {
        return ['dropdownDemo is missing in scenarios.json (patient and a list of shots)'];
    }
    if (typeof demo.patient !== 'string' || !/^SYN-P\d\d$/.test(demo.patient)) {
        found.push('dropdownDemo.patient is not a SYN-Pnn token');
    }
    const ids = new Set();
    const files = new Set();
    for (const shotSpec of demo.shots) {
        const label = `dropdownDemo ${shotSpec.id}`;
        if (typeof shotSpec.id !== 'string' || !/^D\d+$/.test(shotSpec.id) || ids.has(shotSpec.id)) {
            found.push(`${label}: the id is missing, not Dn or duplicate`);
        }
        ids.add(shotSpec.id);
        if (!DROPDOWN_ACTIONS.includes(shotSpec.action)) {
            found.push(`${label}: unknown action ${shotSpec.action}`);
        }
        if (typeof shotSpec.file !== 'string' || !/^[\w-]+\.png$/.test(shotSpec.file) || files.has(shotSpec.file)) {
            found.push(`${label}: the file is missing, not a plain .png name or duplicate`);
        }
        files.add(shotSpec.file);
        if (typeof shotSpec.caption !== 'string' || shotSpec.caption === '') {
            found.push(`${label}: no caption`);
        }
        if (shotSpec.action === 'choose' || shotSpec.action === 'busy') {
            const target = steps.find((s) => s.id === shotSpec.scenario);
            if (!target || target.kind !== 'fee') {
                found.push(`${label}: scenario ${shotSpec.scenario} is not a fee step of scenarios.json`);
            } else if (!DEMO_IDS.has(target.id)) {
                found.push(`${label}: scenario ${shotSpec.scenario} is not in the module's demo_scenarios.json`);
            }
            if (shotSpec.replaces !== undefined && !steps.some((s) => s.id === shotSpec.replaces && s.kind === 'fee')) {
                found.push(`${label}: replaces ${shotSpec.replaces}, which is not a fee step`);
            }
        }
        if (shotSpec.action === 'busy' && shotSpec.optional !== true) {
            found.push(`${label}: a busy shot must be optional (it may not be capturable)`);
        }
    }
    return found;
}

const START_SCREENS = [4, 6, 7];

/** Offline checks of the start state (group S): exactly one picture per Screen 4, 6 and 7, each with a plain unique .png name and a caption. */
function validateStartState() {
    const found = [];
    const start = config.startState;
    if (!start || typeof start !== 'object' || !Array.isArray(start.shots)) {
        return ['startState is missing in scenarios.json (a list of shots)'];
    }
    const screens = start.shots.map((shotSpec) => shotSpec.screen);
    if (screens.length !== START_SCREENS.length || START_SCREENS.some((screen) => screens.filter((value) => value === screen).length !== 1)) {
        found.push(`startState needs exactly one shot for each of the screens ${START_SCREENS.join(', ')}`);
    }
    const ids = new Set();
    const files = new Set();
    for (const shotSpec of start.shots) {
        const label = `startState ${shotSpec.id}`;
        if (typeof shotSpec.id !== 'string' || shotSpec.id === '' || ids.has(shotSpec.id)) {
            found.push(`${label}: the id is missing or duplicate`);
        }
        ids.add(shotSpec.id);
        if (typeof shotSpec.file !== 'string' || !/^[\w-]+\.png$/.test(shotSpec.file) || files.has(shotSpec.file)) {
            found.push(`${label}: the file is missing, not a plain .png name or duplicate`);
        }
        files.add(shotSpec.file);
        if (typeof shotSpec.caption !== 'string' || shotSpec.caption === '') {
            found.push(`${label}: no caption`);
        }
    }
    return found;
}

/**
 * Offline checks of group K. A trail step names the scenario it follows (scenario): that must be a fee step of
 * scenarios.json for the same patient, and where the step expects the status of that scenario (expectFrom) the row
 * must have an expected block. A K row carries no expected block and no kind fee of its own, so the pairs that the
 * module's tests hash (id and expected) and the rows they iterate (kind fee) stay as they were.
 */
function validateTrail() {
    const found = [];
    const kRows = steps.filter((s) => s.group === 'K');
    for (const step of kRows) {
        if (step.kind === 'fee' || step.expected !== undefined) {
            found.push(`${step.id}: a group K row is not a fee row and has no expected block (its expectation is read from expectFrom)`);
        }
        if (step.kind === 'trail' && step.scenario !== undefined) {
            const base = steps.find((s) => s.id === step.scenario && s.kind === 'fee');
            if (base === undefined) {
                found.push(`${step.id}: scenario ${step.scenario} is not a fee step of scenarios.json`);
                continue;
            }
            if (base.patient !== step.patient) {
                found.push(`${step.id}: the patient ${step.patient} is not the patient ${base.patient} of scenario ${step.scenario}`);
            }
            if (!DEMO_IDS.has(base.id)) {
                found.push(`${step.id}: scenario ${step.scenario} is not listed by the dropdown (the module's demo_scenarios.json)`);
            }
            if (step.expectFrom !== undefined && (step.expectFrom !== base.id || base.expected === undefined || base.expected === null)) {
                found.push(`${step.id}: expectFrom must name scenario ${base.id}, which needs an expected block`);
            }
        }
    }
    return found;
}

/**
 * Offline checks of the task decisions (group G, Screen 6) and of group L (the insurer in OmniSyn). Every task entry of a
 * Screen 6 answer names its scenario (a fee step with the same accident reference), the task type it expects, the
 * answer, a reason and what it expects afterwards (task state and accident status, with the source of that rule). Group L
 * has one claimview row per fee row, in fee-row order, then the queue and the audit rows; every fee row carries the
 * lifecycle OmniSyn is expected to give its claim (finalise, route, end state, basis); a fee row has a claimDecision exactly
 * when its route is REFERRED, and a secondApproval exactly when the first decision needs one.
 */
function validateInsurerView() {
    const found = [];
    const feeRows = steps.filter((s) => s.kind === 'fee');
    for (const step of steps.filter((s) => s.kind === 'backoffice' && s.screen === 6 && s.group === 'G')) {
        if (!Array.isArray(step.tasks) || step.tasks.length === 0) {
            found.push(`${step.id}: a Screen 6 answer has no tasks`);
            continue;
        }
        for (const task of step.tasks) {
            const label = `${step.id}, task of ${task.accidentRef}`;
            const fee = feeRows.find((f) => f.id === task.scenario);
            if (fee === undefined) {
                found.push(`${label}: scenario ${task.scenario} is not a fee step`);
            } else if (fee.extra?.accident_ref !== task.accidentRef) {
                found.push(`${label}: the accident reference of scenario ${task.scenario} is ${fee.extra?.accident_ref}, not ${task.accidentRef}`);
            }
            for (const key of ['taskType', 'answer', 'reason']) {
                if (typeof task[key] !== 'string' || task[key] === '') {
                    found.push(`${label}: no ${key}`);
                }
            }
            if (typeof task.reason === 'string' && (task.reason.length > 500 || !task.reason.endsWith(SYNTHETIC_TAIL))) {
                found.push(`${label}: the reason must be at most 500 characters and end with ${SYNTHETIC_TAIL}`);
            }
            const after = task.expectAfter;
            if (after === undefined || !TASK_DECISION_STATES.includes(after.taskState) || !ACCIDENT_STATUSES.includes(after.accidentStatus) || typeof after.source !== 'string' || after.source === '') {
                found.push(`${label}: expectAfter needs taskState (${TASK_DECISION_STATES.join(' or ')}), accidentStatus and a source`);
            }
        }
    }
    const lRows = steps.filter((s) => s.group === 'L');
    const views = lRows.filter((s) => s.kind === 'claimview');
    if (views.length !== feeRows.length || views.some((v, i) => v.scenario !== feeRows[i]?.id)) {
        found.push('group L needs one claimview row per fee row, in the order of the fee rows');
    }
    for (const view of views) {
        const fee = feeRows.find((f) => f.id === view.scenario);
        if (fee !== undefined && (view.patient !== fee.patient || view.screen !== 4 || view.system !== 'omnisyn-backoffice' || view.id !== `claim-${fee.id.toLowerCase()}` || view.slug !== `omnisyn-claim-${fee.slug}`)) {
            found.push(`${view.id}: a claimview row must be a Screen 4 row of the back-office with the patient of ${view.scenario} (id claim-<id>, slug omnisyn-claim-<slug of the fee row>)`);
        }
    }
    const tail = lRows.filter((s) => s.kind !== 'claimview').map((s) => s.id);
    if (tail.join() !== 'queue-after-decisions,audit-after-decisions' || lRows.slice(views.length).map((s) => s.id).join() !== tail.join()) {
        found.push('group L ends with queue-after-decisions and audit-after-decisions, after the claimview rows');
    }
    for (const fee of feeRows) {
        const life = fee.lifecycle;
        const decision = fee.claimDecision;
        const refusedStatus = fee.expected?.status === 'BLOCKED' || fee.expected?.status === 'UNPRICED';
        if (life === undefined || typeof life !== 'object' || life === null) {
            found.push(`${fee.id}: a fee row needs a lifecycle object (finalise, route, endState, basis)`);
            continue;
        }
        if (typeof life.finalise !== 'boolean') {
            found.push(`${fee.id}: lifecycle.finalise must be true or false`);
        } else if (refusedStatus && life.finalise) {
            found.push(`${fee.id}: a ${fee.expected.status} claim cannot be finalised, lifecycle.finalise must be false`);
        } else if (!refusedStatus && !life.finalise && !/\S/.test(life.basis ?? '')) {
            found.push(`${fee.id}: lifecycle.finalise is false for a ${fee.expected?.status} claim, the basis must say why`);
        }
        if (typeof life.basis !== 'string' || life.basis.trim() === '') {
            found.push(`${fee.id}: lifecycle.basis must be a non-empty string naming the source of the expectation (status, limit table, task)`);
        } else if (/\bCLM-\d+/.test(life.basis)) {
            found.push(`${fee.id}: lifecycle.basis must not name a claim reference of one run (CLM-nnn)`);
        }
        if (life.finalise === false && life.route !== null) {
            found.push(`${fee.id}: lifecycle.route must be null when the claim is not finalised`);
        }
        if (life.finalise === true && !ROUTES.includes(life.route)) {
            found.push(`${fee.id}: lifecycle.route must be ${ROUTES.join(' or ')} when the claim is finalised`);
        }
        if (!LIFECYCLE_END_STATES.includes(life.endState)) {
            found.push(`${fee.id}: lifecycle.endState ${life.endState} is not ${LIFECYCLE_END_STATES.join(', ')}`);
        }
        if (life.route === null && life.endState !== 'CHECKED') {
            found.push(`${fee.id}: a claim that is not finalised ends in CHECKED`);
        }
        if (life.route === 'STRAIGHT_THROUGH' && life.endState !== 'SETTLEMENT_INSTRUCTED') {
            found.push(`${fee.id}: a straight-through claim ends in SETTLEMENT_INSTRUCTED`);
        }
        if (life.route === 'REFERRED' && decision === undefined) {
            found.push(`${fee.id}: a referred claim needs a claimDecision`);
        }
        if (life.route !== 'REFERRED' && decision !== undefined) {
            found.push(`${fee.id}: only a referred claim has a claimDecision (the route is ${life.route})`);
        }
        const second = fee.secondApproval;
        if (decision === undefined) {
            if (second !== undefined) {
                found.push(`${fee.id}: secondApproval needs a claimDecision`);
            }
            continue;
        }
        if (!Object.keys(CLAIM_DECISIONS).includes(decision.decision)) {
            found.push(`${fee.id}: claimDecision.decision ${decision.decision} is not ${Object.keys(CLAIM_DECISIONS).join(', ')}`);
        }
        if (typeof decision.reason !== 'string' || decision.reason === '' || decision.reason.length > 500 || !decision.reason.endsWith(SYNTHETIC_TAIL)) {
            found.push(`${fee.id}: claimDecision.reason must be 1 to 500 characters and end with ${SYNTHETIC_TAIL}`);
        }
        if (typeof life.secondApprovalExpected !== 'boolean') {
            found.push(`${fee.id}: lifecycle.secondApprovalExpected must be true or false on a decided claim (the live run asserts it against OmniSyn's second_approval_needed)`);
        }
        if ((second !== undefined) !== (life.secondApprovalExpected === true)) {
            found.push(`${fee.id}: secondApproval must exist exactly when lifecycle.secondApprovalExpected is true`);
        }
        if (decision.decision === 'HELD' && second !== undefined) {
            found.push(`${fee.id}: a held claim gets no second approval`);
        }
        if (decision.decision === 'DECLINED' && second === undefined) {
            found.push(`${fee.id}: a decline always needs a second approval`);
        }
        if (second !== undefined) {
            if (second.decision !== SECOND_DECISION) {
                found.push(`${fee.id}: secondApproval.decision must be ${SECOND_DECISION}`);
            }
            if (typeof second.reason !== 'string' || second.reason === '' || second.reason.length > 500 || !second.reason.endsWith(SYNTHETIC_TAIL)) {
                found.push(`${fee.id}: secondApproval.reason must be 1 to 500 characters and end with ${SYNTHETIC_TAIL}`);
            }
        }
        const wantEnd = decision.decision === 'HELD' ? 'AWAITING_ASSESSOR' : decision.decision === 'DECLINED' ? 'REJECTED' : 'SETTLEMENT_INSTRUCTED';
        if (life.endState !== wantEnd) {
            found.push(`${fee.id}: after ${decision.decision} the claim ends in ${wantEnd}, not ${life.endState}`);
        }
    }
    return found;
}

function validateConfig() {
    const problems = [];
    const seen = new Set();
    for (const step of steps) {
        if (seen.has(step.id)) {
            problems.push(`${step.id}: duplicate step id`);
        }
        seen.add(step.id);
        if (!SYSTEMS.includes(step.system)) {
            problems.push(`${step.id}: unknown system ${step.system}`);
        }
        if (!GROUP_ORDER.includes(step.group)) {
            problems.push(`${step.id}: unknown group ${step.group}`);
        }
        if (step.system === 'omnisyn-backoffice' && !BACKOFFICE_SCREENS.includes(step.screen)) {
            problems.push(`${step.id}: screen ${step.screen} is not one of ${BACKOFFICE_SCREENS.join(', ')}`);
        }
        if (step.encounterDate !== undefined && !/^\d{4}-\d{2}-\d{2}$/.test(step.encounterDate)) {
            problems.push(`${step.id}: encounterDate ${step.encounterDate} is not a YYYY-MM-DD date`);
        }
        if ((step.codes ?? []).some((line) => line.siteLocal === true) && !config.siteLocalCode) {
            problems.push(`${step.id}: a site-local code is used but scenarios.json has no siteLocalCode`);
        }
        if (step.kind === 'fee' || step.id === 'replay-late-1') {
            const hasExpected = step.expected !== undefined && step.expected !== null;
            if (hasExpected === (step.reportOnly === true)) {
                problems.push(`${step.id}: a fee step has either an expected block or reportOnly true with expected null, not both and not neither`);
            }
            if (!hasExpected && step.expected !== null) {
                problems.push(`${step.id}: a reportOnly step says expected null`);
            }
            if ((step.group === 'I' || step.group === 'J') && step.reportOnly !== true && (typeof step.expectedSource !== 'string' || step.expectedSource === '')) {
                problems.push(`${step.id}: the expectation has no expectedSource`);
            }
        }
    }
    problems.push(...validateTrail());
    problems.push(...validateInsurerView());
    const provenance = config.lifecycleProvenance;
    if (typeof provenance?.capturedOn !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(provenance.capturedOn) || Number.isNaN(Date.parse(provenance.capturedOn))) {
        problems.push('scenarios.json lifecycleProvenance.capturedOn must be a date YYYY-MM-DD');
    }
    if (typeof provenance?.omnisynCommit !== 'string' || !/^[0-9a-f]{40}$/.test(provenance.omnisynCommit)) {
        problems.push('scenarios.json lifecycleProvenance.omnisynCommit must be a 40-character lowercase hex commit');
    }
    problems.push(...validateDropdownDemo());
    problems.push(...validateStartState());
    const order = steps.filter((s) => !OUT_OF_FILE_ORDER.includes(s.group)).map((s) => FILE_ORDER.indexOf(s.group));
    if (order.some((value, index) => index > 0 && value < order[index - 1])) {
        problems.push(`the steps (leaving out groups ${OUT_OF_FILE_ORDER.join(', ')}) are not in group order ${FILE_ORDER.join(', ')}`);
    }
    // Groups I, J and K are appended after the last original step, so steps 01 to 40 keep their numbers.
    const appended = steps.map((s, index) => ({ s, index })).filter(({ s }) => APPENDED_GROUPS.includes(s.group));
    const firstAppended = appended.length > 0 ? appended[0].index : steps.length;
    if (appended.some(({ index }, i) => index !== firstAppended + i) || firstAppended + appended.length !== steps.length) {
        problems.push(`the steps of groups ${APPENDED_GROUPS.join(', ')} are not the last rows of scenarios.json, in one block`);
    }
    return [...problems, ...checkScenarioCodes(loadCatalogue(config.siteLocalCode ?? null), steps)];
}

if (argv.includes('--check')) {
    const problems = validateConfig();
    if (problems.length > 0) {
        problems.forEach((p) => process.stderr.write(`PROBLEM ${p}\n`));
        process.exit(1);
    }
    process.stdout.write(`scenarios.json is consistent with the catalogue (${steps.length} steps)\n`);
    process.exit(0);
}

const groups = parseGroups(argv, process.env);
// Smoke mode of group L: CAPTURE_L_ONLY=S01,S34 or --only S01,S34 restricts the claim steps to those scenarios.
function parseOnly(args, env) {
    let raw = env.CAPTURE_L_ONLY ?? '';
    for (let i = 0; i < args.length; i++) {
        if (args[i] === '--only' && i + 1 < args.length) {
            raw = args[i + 1];
        } else if (args[i].startsWith('--only=')) {
            raw = args[i].slice('--only='.length);
        }
    }
    const ids = raw.split(',').map((id) => id.trim()).filter((id) => id !== '');
    const unknown = ids.filter((id) => !steps.some((step) => step.kind === 'fee' && step.id === id));
    if (unknown.length > 0) {
        fail2(`--only / CAPTURE_L_ONLY names no fee scenario: ${unknown.join(', ')}.`);
    }
    if (ids.length > 0 && !groups.has('L')) {
        fail2('--only / CAPTURE_L_ONLY restricts group L, which was not requested.');
    }
    return ids.length === 0 ? null : new Set(ids);
}
const onlyScenarios = parseOnly(argv, process.env);
const baseUrl = (process.env.OPENEMR_BASE_URL ?? '').replace(/\/+$/, '');
if (baseUrl === '') {
    fail2('OPENEMR_BASE_URL is not set.');
}
const fillMode = (process.env.CAPTURE_FILL ?? 'dropdown').trim().toLowerCase();
if (!FILL_MODES.includes(fillMode)) {
    fail2(`CAPTURE_FILL must be ${FILL_MODES.join(' or ')}, not ${fillMode === '' ? 'empty' : 'that value'}.`);
}
const demoPassword = process.env.OPENEMR_DEMO_PASSWORD ?? 'demo';
const adminUser = process.env.OPENEMR_ADMIN_USER ?? '';
const adminPassword = process.env.OPENEMR_ADMIN_PASSWORD ?? '';
const webUrl = process.env.OMNISYN_WEB_URL ?? '';
const needsBackoffice = BACKOFFICE_GROUPS.some((g) => groups.has(g));
if (needsBackoffice && webUrl === '') {
    fail2('OMNISYN_WEB_URL is not set, and group S, G, L, K or F was requested (they use the OmniSyn back-office screens).');
}
if (needsBackoffice && (process.env.OMNISYN_WEB_USER ?? '') === '') {
    fail2('OMNISYN_WEB_USER is not set, and group S, G, L, K or F was requested.');
}
if (groups.has('L') && new Set([finaliserUser, process.env.OMNISYN_WEB_USER ?? '', secondUser]).size !== 3) {
    fail2('Group L needs three different OmniSyn users: OMNISYN_WEB_FINALISE_USER, OMNISYN_WEB_USER and OMNISYN_WEB_SECOND_USER must differ (the second approval must come from a different person than the first decision).');
}
if (ADMIN_GROUPS.some((g) => groups.has(g)) && (adminUser === '' || adminPassword === '')) {
    fail2('OPENEMR_ADMIN_USER and OPENEMR_ADMIN_PASSWORD are not both set, and group D, K or F was requested (D creates the site-local code of step 19 as admin, K reads the audit log of the printouts).');
}
const configProblems = validateConfig();
if (configProblems.length > 0) {
    fail2(`scenarios.json is not consistent: ${configProblems.join('; ')}`);
}

const { chromium } = await import('playwright-core');
const catalogue = loadCatalogue(config.siteLocalCode ?? null);
mkdirSync(SHOTS, { recursive: true });
mkdirSync(SHOTS_DROPDOWN, { recursive: true });
mkdirSync(SHOTS_START, { recursive: true });

const problems = [];
let web = null;
// The extra OmniSyn sessions of group L (the finaliser and the second approver), closed with the first one.
const extraWebs = [];

function log(message) {
    process.stdout.write(message + '\n');
}

function record(step, fields) {
    const base = { id: step.id, step: step.n, group: step.group, slug: step.slug, system: step.system };
    if (step.screen) {
        base.screen = step.screen;
    }
    if (step.scenario) {
        base.scenario = step.scenario;
    }
    // observed.json also carries top-level facts that are not step records (dropdownDemo, styling): mergeRecords
    // rewrites the file from the records, so they are put back after it.
    const extras = readExtras();
    mergeRecords(VERSION, [{ ...base, ...fields }]);
    if (Object.keys(extras).length > 0) {
        writeExtras(extras);
    }
}

const RECORD_KEYS = ['captured_on', 'version', 'observed'];
const MERGED_EXTRAS = ['styling'];

/** The top-level keys of observed.json that are not the records, of this capture version only. */
function readExtras() {
    if (!existsSync(OBSERVED_FILE)) {
        return {};
    }
    const file = JSON.parse(readFileSync(OBSERVED_FILE, 'utf8'));
    if (file.version !== VERSION) {
        return {};
    }
    return Object.fromEntries(Object.entries(file).filter(([key]) => !RECORD_KEYS.includes(key)));
}

const isPlainObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);

/** Adds top-level facts to observed.json. A key of MERGED_EXTRAS is merged one level deep, any other key is replaced. */
function writeExtras(patch) {
    let file = { captured_on: new Date().toISOString().slice(0, 10), version: VERSION, observed: [] };
    if (existsSync(OBSERVED_FILE)) {
        const current = JSON.parse(readFileSync(OBSERVED_FILE, 'utf8'));
        if (current.version === VERSION) {
            file = current;
        }
    }
    for (const [key, value] of Object.entries(patch)) {
        file[key] = MERGED_EXTRAS.includes(key) && isPlainObject(value) && isPlainObject(file[key]) ? { ...file[key], ...value } : value;
    }
    writeFileSync(OBSERVED_FILE, JSON.stringify(file, null, 2) + '\n');
}

async function pause(page, ms) {
    await page.waitForTimeout(ms);
}

const secrets = () => secretValues();

/** A screenshot of an OpenEMR page. Pages other than the clerk fee sheet are checked for secret values first. */
async function shot(page, step, kind, fit = false) {
    const file = join(SHOTS, `${step.n}-${step.slug}-${kind}.png`);
    if (step.system !== 'openemr-clerk') {
        await assertNoSecrets(page, secrets(), step.id);
    }
    await takeShot(page, file, fit);
    return file;
}

/**
 * Writes the PNG. With fit the window grows to the height of the fee sheet first, so nothing needs scrolling.
 * beforeShot (optional) runs after that growing and the scroll to the top, right before the screenshot, so a measurement
 * taken there describes what the picture shows.
 */
async function takeShot(page, file, fit, beforeShot = null) {
    if (fit) {
        // Grow the window to the height of the fee sheet so nothing needs scrolling, then restore it.
        const sheet = await frameBy(page, 'fee_sheet');
        const content = await sheet.evaluate(() => document.documentElement.scrollHeight);
        const height = Math.min(3000, Math.max(700, content + FEE_SHEET_OFFSET_PX));
        await page.setViewportSize({ width: VIEWPORT.width, height });
        await page.waitForTimeout(500);
        await sheet.evaluate(() => window.scrollTo(0, 0));
    }
    if (beforeShot !== null) {
        await beforeShot();
    }
    await page.screenshot({ path: file });
    checkPictureSize(file);
    if (fit) {
        await page.setViewportSize(VIEWPORT);
        await page.waitForTimeout(300);
    }
}

/** A picture over the size limit is recompressed losslessly (pixels unchanged); a PROBLEM is recorded when it is still over. */
function checkPictureSize(file) {
    const shrunk = shrinkPngIfLarge(file);
    if (shrunk !== null && shrunk.over) {
        problems.push(`${file.split('/').at(-1)} is ${shrunk.after} bytes after lossless recompression, over the ${MAX_PNG_BYTES} byte limit`);
    }
}

async function frameBy(page, part, timeoutMs = 30000) {
    const end = Date.now() + timeoutMs;
    while (Date.now() < end) {
        const frame = page.frames().find((f) => f.url().includes(part));
        if (frame) {
            await frame.waitForLoadState('load').catch(() => {});
            return frame;
        }
        await page.waitForTimeout(300);
    }
    throw new Error(`frame not found: ${part}`);
}

async function dismissModals(page) {
    for (const frame of page.frames()) {
        await frame.evaluate(() => {
            // The birthday reminder (a demo patient has a birthday today) and the admin's product registration.
            const registration = document.querySelector('.product-registration-modal.show .nothanks');
            if (registration) {
                registration.click();
            }
            const modal = document.querySelector('#bdayreminder.show');
            const close = modal ? modal.querySelector('.close, [data-dismiss="modal"], button') : null;
            if (close) {
                close.click();
            }
        }).catch(() => {});
    }
    await page.waitForTimeout(600);
}

async function login(page, step) {
    await page.goto(`${baseUrl}/interface/login/login.php?site=default`);
    await page.waitForSelector('#omnisyn-demo-login-select', { timeout: 30000 });
    await page.selectOption('#omnisyn-demo-login-select', 'demo_clerk');
    await page.fill('#clearPass', demoPassword);
    if (step) {
        await shot(page, step, 'input');
    }
    await page.click('#login-button, button[type=submit]');
    await page.waitForURL(/main\.php/, { timeout: 60000 });
    await page.waitForTimeout(2500);
    if (step) {
        await shot(page, step, 'output');
    }
}

async function loginAdmin(page) {
    await page.goto(`${baseUrl}/interface/login/login.php?site=default`);
    await page.fill('#authUser', adminUser);
    await page.fill('#clearPass', adminPassword);
    await page.click('#login-button, button[type=submit]');
    await page.waitForURL(/main\.php/, { timeout: 60000 });
    await page.waitForTimeout(2000);
}

async function openPatient(page, token, setupSteps) {
    const searchStep = setupSteps ? setupSteps.search : null;
    await page.fill('input[placeholder^="Search by any"]', token);
    if (searchStep) {
        await shot(page, searchStep, 'input');
    }
    await page.keyboard.press('Enter');
    const finder = await frameBy(page, 'dynamic_finder');
    const label = `P${token.slice(-2)}, Synthetic`;
    await finder.waitForSelector(`text=${label}`, { timeout: 30000 });
    await dismissModals(page);
    if (searchStep) {
        await page.waitForTimeout(800);
        await shot(page, searchStep, 'output');
    }
    await finder.click(`text=${label}`);
    await frameBy(page, 'demographics.php');
    await page.waitForTimeout(2500);
    await dismissModals(page);
}

/**
 * Splits the value of the Date of Service field into its date token, the rest (time) and the order of its parts.
 * The field follows the site's date_display_format: YYYY-MM-DD, MM/DD/YYYY or DD/MM/YYYY. The field is filled with
 * today's date, so a day-first and a month-first value are told apart by comparing it with the browser's date.
 */
function parseDisplayDate(value, today) {
    const iso = /^(\d{4})-(\d{2})-(\d{2})(.*)$/.exec(value);
    if (iso) {
        return { order: 'ymd', rest: iso[4] };
    }
    const slash = /^(\d{2})\/(\d{2})\/(\d{4})(.*)$/.exec(value);
    if (!slash) {
        return null;
    }
    const first = Number.parseInt(slash[1], 10);
    const second = Number.parseInt(slash[2], 10);
    if (first > 12) {
        return { order: 'dmy', rest: slash[4] };
    }
    if (second > 12) {
        return { order: 'mdy', rest: slash[4] };
    }
    if (first === today.month && second === today.day) {
        return { order: 'mdy', rest: slash[4] };
    }
    if (first === today.day && second === today.month) {
        return { order: 'dmy', rest: slash[4] };
    }
    return null;
}

function formatDisplayDate(order, isoDate) {
    const [year, month, day] = isoDate.split('-');
    if (order === 'ymd') {
        return isoDate;
    }
    return order === 'mdy' ? `${month}/${day}/${year}` : `${day}/${month}/${year}`;
}

/**
 * Sets the Date of Service of the New Encounter form (#form_date) to isoDate and keeps the time part and the
 * display format of the field. Returns the date token as the field shows it. Throws when the field cannot be set.
 */
async function setEncounterDate(page, form, isoDate) {
    const field = await form.$('#form_date');
    if (field === null) {
        throw new Error('the New Encounter form has no Date of Service field (#form_date), the visit date cannot be set');
    }
    const current = await form.inputValue('#form_date');
    const now = new Date();
    const parsed = parseDisplayDate(current, { month: now.getMonth() + 1, day: now.getDate() });
    if (parsed === null) {
        throw new Error('the Date of Service field shows a value whose date format is not recognised (the format is not printed here to keep the log short)');
    }
    const token = formatDisplayDate(parsed.order, isoDate);
    await form.fill('#form_date', `${token}${parsed.rest}`);
    // Close an open date picker popup: Escape, then a click on the label of the field, then read the value back.
    await page.keyboard.press('Escape');
    await form.click('label[for=form_date]');
    await page.waitForTimeout(500);
    const after = await form.inputValue('#form_date');
    if (!after.startsWith(token)) {
        throw new Error(`the Date of Service field did not keep the value ${token} (it shows another date after the picker closed)`);
    }
    return token;
}

/** The encounter page must show the visit date: either as the field showed it or as an ISO date. */
async function assertEncounterDateShown(page, frame, token, isoDate) {
    for (const part of [frame, ...page.frames()]) {
        const text = await part.evaluate(() => document.body.innerText).catch(() => '');
        if (text.includes(token) || text.includes(isoDate)) {
            return;
        }
    }
    throw new Error(`the saved encounter does not show the visit date ${isoDate}`);
}

/**
 * Opens the visit of the patient. The first visit of a patient shows the New Encounter form. OpenEMR opens the
 * existing visit instead when the patient already has one today, so the form is waited for only briefly.
 * With encounterDate the form's Date of Service is set first (S36, S44) and the form must show: a dated step
 * never runs on an existing visit. dated receives the date token and the verified date.
 */
async function newEncounter(page, setupSteps, encounterDate = null, dated = null) {
    const encounterStep = setupSteps ? setupSteps.encounter : null;
    await dismissModals(page);
    await page.locator('a[title="New Encounter"]').click();
    const end = Date.now() + NEW_ENCOUNTER_WAIT_MS;
    let formShown = false;
    let token = null;
    while (Date.now() < end) {
        const form = page.frames().find((f) => f.url().includes('newpatient'));
        if (form && (await form.$('#saveEncounter').catch(() => null))) {
            formShown = true;
            try {
                await form.selectOption('select[name=pc_catid]', { label: 'Office Visit', timeout: 10000 });
                await form.fill('textarea[name=reason]', 'OmniSyn walkthrough', { timeout: 10000 });
                if (encounterDate !== null) {
                    token = await setEncounterDate(page, form, encounterDate);
                }
                if (encounterStep) {
                    await shot(page, encounterStep, 'input');
                }
                await form.click('#saveEncounter', { timeout: 10000 });
                break;
            } catch (error) {
                // When the patient already has a visit today, the New Encounter click opens that visit and the form frame
                // goes away while it is being filled. That is not an error for a step that just wants the visit; every
                // other case (a form that must be filled for a screenshot or a dated visit) still fails as before.
                const formGone = /Timeout|detached|destroyed|navigat/i.test(error instanceof Error ? error.message : '');
                if (encounterStep || encounterDate !== null || !formGone) {
                    throw error;
                }
                formShown = false;
                if (page.frames().some((f) => f.url().includes('forms.php'))) {
                    break;
                }
            }
        }
        await page.waitForTimeout(300);
    }
    if ((encounterStep || encounterDate !== null) && !formShown) {
        throw new Error('the New Encounter form did not open: the patient already has a visit today, start from a fresh stack');
    }
    const frame = await frameBy(page, 'forms.php');
    await page.waitForTimeout(2500);
    if (encounterDate !== null) {
        await assertEncounterDateShown(page, frame, token, encounterDate);
        if (dated !== null) {
            dated.token = token;
            dated.date = encounterDate;
        }
    }
    if (encounterStep) {
        await shot(page, encounterStep, 'output');
    }
    return frame;
}

/**
 * A patient has one visit a day, and lines that an earlier run saved on the visit stay on it, so they are deleted
 * first (lines a scenario adds are not stored until Save). The delete goes through requestSubmit, which does not click Save, so no check runs.
 */
async function clearLines(page) {
    let sheet = await feeFrame(page);
    if ((await countLines(sheet)) === 0) {
        return;
    }
    await selectProvider(sheet, config.demoProvider);
    await sheet.$$eval('#fee_sheet_form input[name$="[del]"]', (boxes) => boxes.forEach((box) => {
        box.checked = true;
    }));
    await sheet.evaluate(() => {
        const form = document.getElementById('fee_sheet_form');
        form.requestSubmit(form.querySelector('button[name=bn_save_stay]'));
    });
    await waitFor(page, 'the old lines to be deleted', async (frame) => (await countLines(frame)) === 0 && (await frame.$('#omnisyn-toolbar')) !== null);
    await page.waitForTimeout(800);
    sheet = await feeFrame(page);
}

async function openFeeSheet(page, encounterFrame, toolbarStep, keepLines = false) {
    await encounterFrame.click('text=Administrative');
    await page.waitForTimeout(700);
    if (toolbarStep) {
        await shot(page, toolbarStep, 'input');
    }
    await encounterFrame.click('a.dropdown-item:has-text("Fee Sheet")');
    const sheet = await frameBy(page, 'fee_sheet');
    await sheet.waitForSelector('#omnisyn-toolbar', { timeout: 40000 });
    await page.waitForTimeout(1200);
    if (!keepLines) {
        await clearLines(page);
    }
    if (toolbarStep) {
        await shot(page, toolbarStep, 'output', true);
    }
}

async function feeFrame(page) {
    return frameBy(page, 'fee_sheet');
}

/** Polls the current fee sheet frame until the check returns a truthy value, and returns that value. */
async function waitFor(page, description, check, timeoutMs = 30000) {
    const end = Date.now() + timeoutMs;
    while (Date.now() < end) {
        const frame = await feeFrame(page);
        const value = await check(frame).catch(() => null);
        if (value) {
            return value;
        }
        await page.waitForTimeout(300);
    }
    throw new Error(`timed out waiting for: ${description}`);
}

const countLines = (frame) => frame.$$eval('#fee_sheet_form input[name$="[code]"]', (inputs) => inputs.length);

/** The code lines of the fee sheet with the description and fee the page shows for each. */
const readLines = (frame) => frame.$$eval('#fee_sheet_form input[name$="[code]"]', (inputs) => inputs.map((input) => {
    const row = input.closest('tr');
    const typeInput = row ? row.querySelector('input[name$="[code_type]"]') : null;
    const price = row ? row.querySelector('input[name$="[price]"]') : null;
    const codeCell = input.closest('td') ? input.closest('td').nextElementSibling : null;
    const descriptionCell = codeCell ? codeCell.nextElementSibling : null;
    return {
        type: typeInput ? typeInput.value : '',
        code: input.value,
        description: descriptionCell ? descriptionCell.innerText.replace(/\s+/g, ' ').trim() : '',
        fee: price ? price.value : null,
    };
}));

async function selectProvider(sheet, providerText) {
    const value = await sheet.$$eval(
        'select[name=ProviderID] option',
        (options, text) => {
            const hit = options.find((o) => o.textContent.includes(text));
            return hit ? hit.value : '';
        },
        providerText,
    );
    if (value === '') {
        throw new Error('rendering provider not found in the fee sheet');
    }
    await sheet.selectOption('select[name=ProviderID]', value);
}

const dotless = (code) => String(code).replace(/\./g, '').toUpperCase();

/** Adds one code line through the fee sheet search; returns false when the search finds no such code. */
async function addCode(page, line) {
    let sheet = await feeFrame(page);
    const before = await countLines(sheet);
    await selectProvider(sheet, config.demoProvider);
    await sheet.check(`input[name=search_type][value=${line.type}]`);
    await sheet.fill('input[name=search_term]', line.code);
    await sheet.click('input[name=bn_search]');
    const found = await waitFor(page, `search result ${line.code}`, async (frame) => {
        const hit = await frame.$$eval(
            'select[name=search_results] option',
            (options, wanted) => {
                const strip = (code) => String(code).replace(/\./g, '').toUpperCase();
                const match = options.find((o) => strip(o.value.split('|')[1] ?? '') === wanted);
                return match ? match.value : '';
            },
            dotless(line.code),
        );
        const ready = (await frame.$('#omnisyn-toolbar')) !== null;
        return ready && hit !== '' ? hit : null;
    }, 20000).catch(() => null);
    if (found === null) {
        return false;
    }
    sheet = await feeFrame(page);
    await sheet.selectOption('select[name=search_results]', found);
    await waitFor(page, `line ${line.code} added`, async (frame) => {
        const added = (await countLines(frame)) > before;
        return added && (await frame.$('#omnisyn-toolbar')) !== null;
    });
    await page.waitForTimeout(1200);
    return true;
}

async function fillPanel(sheet, step, extrasOnly = false) {
    // extrasOnly: a saved sheet locks the claim type, care setting and Gross, so only the "More OmniSyn fields" are filled.
    const panel = extrasOnly ? {} : step.panel ?? {};
    const extra = step.extra ?? {};
    const rows = step.oncologyLines ?? [];
    if (panel.claimType) {
        await sheet.selectOption('#omnisyn-claim-type', panel.claimType);
    }
    if (panel.careSetting) {
        await sheet.selectOption('#omnisyn-care-setting', panel.careSetting);
    }
    if (panel.gross) {
        await sheet.fill('#omnisyn-gross', panel.gross);
    }
    const needsMore = Object.keys(extra).length > 0 || rows.length > 0;
    if (needsMore) {
        await sheet.evaluate(() => {
            document.querySelector('.omnisyn-more').open = true;
        });
    }
    for (const [key, value] of Object.entries(extra)) {
        const selector = `[data-omnisyn-key="${key}"]`;
        const tag = await sheet.$eval(selector, (el) => el.tagName);
        if (tag === 'SELECT') {
            await sheet.selectOption(selector, value);
        } else {
            await sheet.fill(selector, value);
        }
    }
    for (let i = 0; i < rows.length; i++) {
        await sheet.click('.omnisyn-add-line');
        const row = `.omnisyn-line-rows .omnisyn-line-row:nth-child(${i + 1})`;
        await sheet.selectOption(`${row} [data-omnisyn-line="type"]`, rows[i].type);
        await sheet.fill(`${row} [data-omnisyn-line="amount"]`, rows[i].amount);
    }
}

/** Reads the answer of the status area: the status word and the text of the panel. */
async function readStatus(sheet) {
    return sheet.evaluate(() => {
        const area = document.getElementById('omnisyn-status');
        const panel = area ? area.querySelector('[data-omnisyn-state]') : null;
        if (!panel) {
            return null;
        }
        const status = panel.getAttribute('data-omnisyn-status') || panel.getAttribute('data-omnisyn-state') || '';
        const fullText = area.innerText.replace(/\s+/g, ' ').trim();
        // The figures as the panel prints them (result_panel.html.twig): one amount cell per payer row, the Bill in the
        // header, the footer row and, only when MAF was applied, the claimable total. null = the element is not there.
        const cell = (selector) => {
            const el = area.querySelector(selector);
            return el === null ? null : el.textContent.replace(/\s+/g, ' ').trim();
        };
        const rows = {};
        area.querySelectorAll('tr.omnisyn-payer-row td.omnisyn-amount').forEach((el) => {
            const key = [...el.classList].map((c) => /^omnisyn-amount--(.+)$/.exec(c)).find((m) => m !== null);
            if (key) {
                rows[key[1]] = el.textContent.replace(/\s+/g, ' ').trim();
            }
        });
        const claimButton = area.querySelector('.omnisyn-refresh-claim');
        const figures = {
            rows,
            bill: cell('.omnisyn-bill'),
            patientPays: cell('.omnisyn-patient-pays'),
            totalAccounted: cell('.omnisyn-total-row .omnisyn-amount'),
            claimable: cell('.omnisyn-claimable-value'),
            claimRef: claimButton === null ? null : claimButton.getAttribute('data-claim-ref'),
        };
        return { status, text: fullText.slice(0, 1500), fullText, figures };
    });
}

async function waitStatus(page, sheetGetter) {
    const end = Date.now() + 45000;
    while (Date.now() < end) {
        const sheet = await sheetGetter();
        const answer = await sheet.evaluate(() => {
            const area = document.getElementById('omnisyn-status');
            return area ? area.querySelector('[data-omnisyn-state]') !== null : false;
        }).catch(() => false);
        if (answer) {
            return readStatus(sheet);
        }
        await page.waitForTimeout(400);
    }
    return null;
}

function errorCodesIn(text) {
    return [...new Set(text.match(/ERR-\d+/g) ?? [])];
}

/**
 * A money text of the panel as a number: "S$3,500" is 3500, "S$-12.5" is -12.5. "Not assessed", an em dash, an empty
 * text and anything else that is not an amount give null (a null amount is never zero).
 */
function moneyNumber(text) {
    const hit = /^\s*S\$\s*(-?)([0-9][0-9,]*(?:\.[0-9]+)?)\s*$/.exec(String(text ?? ''));
    return hit === null ? null : Number.parseFloat(`${hit[1]}${hit[2].replace(/,/g, '')}`);
}

/** The text fallback of a figure: the money (or "Not assessed" / dash) that follows a label of the flattened panel text. */
function moneyAfter(text, label) {
    const hit = new RegExp(`${label}[^$]*?(S\\$-?[0-9][0-9,]*(?:\\.[0-9]+)?|Not assessed|\u2014)`).exec(text);
    return hit === null ? null : hit[1];
}

/** The Bill fallback: the word Bill (case-sensitive, not Billing) directly followed by its amount, as the header prints it. */
function billInHeader(text) {
    const hit = /\bBill\b\s*(S\$-?[0-9][0-9,]*(?:\.[0-9]+)?|Not assessed|\u2014)/.exec(text);
    return hit === null ? null : hit[1];
}

/**
 * The figures of an answer (readStatus): its DOM reads, and where the DOM read is missing the flattened text. rows has
 * the amount of each payer row by key (corp, ip, medisave, cash, ...); bill is the Bill of the header; total is what
 * the settlement calls total, the part the payers claim: the claimable total when MAF was applied (then the Bill is the
 * gross), otherwise the Bill, which is the same number. undefined = the panel shows no Bill at all (layout changed).
 */
function panelFigures(answer) {
    const dom = answer.figures ?? { rows: {}, bill: null, patientPays: null, totalAccounted: null, claimable: null, claimRef: null };
    const text = answer.fullText;
    const billText = dom.bill ?? billInHeader(text);
    const claimableText = dom.claimable ?? moneyAfter(text, 'Claimable total');
    const rowText = (key, label) => dom.rows[key] ?? moneyAfter(text, label);
    const bill = moneyNumber(billText);
    const claimable = moneyNumber(claimableText);
    return {
        claimRef: dom.claimRef ?? (/\bClaim (CLM-[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*)/.exec(text) ?? [])[1] ?? null,
        bill: billText === null ? undefined : bill,
        mafApplied: claimableText !== null,
        total: billText === null ? undefined : (claimableText !== null ? claimable : bill),
        patientPays: moneyNumber(dom.patientPays ?? moneyAfter(text, 'Patient pays')),
        totalAccounted: moneyNumber(dom.totalAccounted ?? moneyAfter(text, 'Total accounted for')),
        corporate: moneyNumber(rowText('corp', 'Employer plan')),
        cash: moneyNumber(rowText('cash', 'Patient cash')),
    };
}

/** The amounts the panel prints in its Employer plan and Patient cash rows, as numbers (null = not assessed or no row). */
function amountsIn(answer) {
    const { corporate, cash } = panelFigures(answer);
    return { corporate, cash };
}

/** Keeps the page from leaving after a Save, and records whether the page tried to submit. */
async function watchSubmit(sheet) {
    await sheet.evaluate(() => {
        window.__walkthroughSubmitted = false;
        document.getElementById('fee_sheet_form').addEventListener('submit', (event) => {
            window.__walkthroughSubmitted = true;
            event.preventDefault();
        }, true);
    });
}

// ---- The Demo scenario dropdown ----

const lineKey = (type, code) => `${type}|${dotless(code)}`;

/**
 * What the fee sheet page shows right now: the dropdown, the busy text, the toolbar values, the oncology rows and
 * the code lines (with the state of their Delete box). One evaluate, so the values belong together.
 */
async function readPageState(sheet) {
    return sheet.evaluate(() => {
        const select = document.getElementById('omnisyn-demo-scenario');
        const toolbar = document.getElementById('omnisyn-toolbar');
        const valueOf = (selector) => {
            const el = document.querySelector(selector);
            return el ? el.value : null;
        };
        const extra = {};
        document.querySelectorAll('#omnisyn-toolbar [data-omnisyn-key]').forEach((el) => {
            extra[el.getAttribute('data-omnisyn-key')] = el.value;
        });
        const oncology = [...document.querySelectorAll('#omnisyn-toolbar .omnisyn-line-rows .omnisyn-line-row')].map((row) => {
            const type = row.querySelector('[data-omnisyn-line="type"]');
            const amount = row.querySelector('[data-omnisyn-line="amount"]');
            return { type: type ? type.value : '', amount: amount ? amount.value : '' };
        });
        const form = document.getElementById('fee_sheet_form');
        const lines = [...document.querySelectorAll('#fee_sheet_form input[name$="[code]"]')].map((input) => {
            const type = form.elements.namedItem(input.name.replace(/\[code\]$/, '[code_type]'));
            const del = form.elements.namedItem(input.name.replace(/\[code\]$/, '[del]'));
            return { type: type ? type.value : '', code: input.value, deleted: del ? del.checked === true : false };
        });
        const busy = document.querySelector('.omnisyn-scenario-busy');
        const placeholder = select ? [...select.options].find((o) => o.value === '') : null;
        return {
            toolbar: toolbar !== null,
            select: select === null ? { present: false } : {
                present: true,
                value: select.value,
                disabled: select.disabled,
                placeholder: placeholder ? placeholder.textContent.trim() : null,
                optionIds: [...select.options].map((o) => o.value).filter((v) => v !== ''),
                optionLabels: [...select.options].filter((o) => o.value !== '').map((o) => o.textContent.replace(/\s+/g, ' ').trim()),
            },
            busyText: busy ? busy.textContent.trim() : null,
            ariaBusy: toolbar !== null && toolbar.getAttribute('aria-busy') === 'true',
            claimType: valueOf('#omnisyn-claim-type'),
            careSetting: valueOf('#omnisyn-care-setting'),
            gross: valueOf('#omnisyn-gross'),
            extra,
            oncology,
            lines,
        };
    });
}

/** The differences between the page (after a dropdown fill) and the scenario of scenarios.json, as key names. */
function diffAgainstStep(state, step) {
    const diffs = [];
    const panel = step.panel ?? {};
    const extra = step.extra ?? {};
    if (state.claimType !== (panel.claimType ?? '')) {
        diffs.push('claimType');
    }
    if (state.careSetting !== (panel.careSetting ?? '')) {
        diffs.push('careSetting');
    }
    if (state.gross !== (panel.gross ?? '')) {
        diffs.push('gross');
    }
    for (const key of new Set([...Object.keys(state.extra), ...Object.keys(extra)])) {
        if ((state.extra[key] ?? '') !== (extra[key] ?? '')) {
            diffs.push(`extra.${key}`);
        }
    }
    const wantRows = (step.oncologyLines ?? []).map((row) => `${row.type}:${row.amount}`).join(',');
    if (state.oncology.map((row) => `${row.type}:${row.amount}`).join(',') !== wantRows) {
        diffs.push('oncologyLines');
    }
    const wantCodes = (step.codes ?? []).map((line) => lineKey(line.type, line.code)).sort().join(',');
    const haveCodes = state.lines.filter((line) => !line.deleted).map((line) => lineKey(line.type, line.code)).sort().join(',');
    if (haveCodes !== wantCodes) {
        diffs.push('codes');
    }
    if (state.lines.some((line) => line.deleted)) {
        diffs.push('linesMarkedForDeletion');
    }
    return diffs;
}

/**
 * Waits for the confirm() dialog of the next scenario choice (or the next print confirm), answers it (accepts it unless
 * accept is false) and returns its type and text.
 */
function acceptNextDialog(page, accept = true) {
    return new Promise((resolve, reject) => {
        const handler = async (dialog) => {
            clearTimeout(timer);
            const info = { type: dialog.type(), message: dialog.message() };
            try {
                await (accept ? dialog.accept() : dialog.dismiss());
                resolve(info);
            } catch (error) {
                reject(error);
            }
        };
        const timer = setTimeout(() => {
            page.off('dialog', handler);
            reject(new Error(`no confirm dialog appeared within ${DIALOG_WAIT_MS / 1000} s after choosing the scenario`));
        }, DIALOG_WAIT_MS);
        page.once('dialog', handler);
    });
}

/**
 * Waits until the dropdown choice is over: the toolbar is there, the busy text and the lock are gone and the
 * dropdown is back on the placeholder. When the choice needs a reload the page must have been replaced first (the
 * marker the capture put on the old page is gone): until then the same old page can look idle after its lock timer.
 */
async function waitScenarioSettled(page, scenarioId, expectReload, savedSheetOk = false) {
    const end = Date.now() + SCENARIO_SETTLE_MS;
    while (Date.now() < end) {
        const state = await (async () => {
            try {
                const sheet = await feeFrame(page);
                const idle = await sheet.evaluate(() => ({
                    marker: window.__walkthroughNav === true,
                    toolbar: document.getElementById('omnisyn-toolbar') !== null,
                    busy: document.querySelector('.omnisyn-scenario-busy') !== null || document.getElementById('omnisyn-toolbar')?.getAttribute('aria-busy') === 'true',
                    select: document.getElementById('omnisyn-demo-scenario') ? { value: document.getElementById('omnisyn-demo-scenario').value, disabled: document.getElementById('omnisyn-demo-scenario').disabled } : null,
                    saved: document.getElementById('omnisyn-toolbar')?.getAttribute('data-saved') === '1',
                }));
                return idle;
            } catch {
                return null;
            }
        })();
        if (state && state.toolbar && !state.busy && state.select && !state.select.disabled && state.select.value === '' && (!expectReload || !state.marker)) {
            return;
        }
        // Group K only: a sheet that counts as saved (lines stored by an earlier Save) has no dropdown in its toolbar.
        // That is accepted here and then judged by the caller from what the page shows, never assumed.
        if (savedSheetOk && state && state.toolbar && !state.busy && state.select === null && state.saved && !state.marker) {
            return;
        }
        await page.waitForTimeout(300);
    }
    throw new Error(`${scenarioId}: the dropdown choice did not finish within ${SCENARIO_SETTLE_MS / 1000} s (a reload was ${expectReload ? '' : 'not '}expected)`);
}

/**
 * Polls until every CPT4 and HCPCS line on the page shows a description (the core page may fill it a moment after
 * the reload); throws naming the lines that never got one. An ICD10 line is not waited for: core's code-adding path
 * (newcodes) adds a diagnosis row without looking its description up, so it stays blank (see judgeFeeLines).
 */
async function waitLineDescriptions(page, scenarioId) {
    const end = Date.now() + LINE_DESCRIPTION_WAIT_MS;
    let empty = [];
    do {
        await page.waitForTimeout(400);
        empty = (await readLines(await feeFrame(page))).filter((line) => line.description === '' && line.type !== 'ICD10');
    } while (empty.length > 0 && Date.now() < end);
    if (empty.length > 0) {
        throw new Error(`${scenarioId}: no description appeared within ${LINE_DESCRIPTION_WAIT_MS / 1000} s for ${empty.map((line) => `${line.type} ${line.code}`).join(', ')}`);
    }
}

/** Polls until the page shows the scenario of scenarios.json; returns the last state read and its differences. */
async function waitFillMatches(page, step) {
    const end = Date.now() + FILL_READBACK_MS;
    let state = null;
    let diffs = [];
    do {
        await page.waitForTimeout(500);
        state = await readPageState(await feeFrame(page));
        diffs = diffAgainstStep(state, step);
    } while (diffs.length > 0 && Date.now() < end);
    return { state, diffs };
}

/**
 * Chooses a scenario in the Demo scenario dropdown like a clerk: selects the option, accepts the native confirm()
 * (its text is returned), waits until the lock is gone (and the reload is over), then reads the page back and
 * compares it with the scenario of scenarios.json. onBusy runs right after the confirm, while the page is locked.
 */
async function chooseScenario(page, step, onBusy = null, options = {}) {
    const sheet = await feeFrame(page);
    const before = await readPageState(sheet);
    if (!before.select.present) {
        throw new Error(`${step.id}: the fee sheet has no Demo scenario dropdown (${DEMO_SELECT})`);
    }
    if (before.select.disabled || before.select.value !== '') {
        throw new Error(`${step.id}: the dropdown was not idle on the placeholder before the choice`);
    }
    if (!before.select.optionIds.includes(step.id)) {
        throw new Error(`${step.id}: the dropdown has no option with this id`);
    }
    const option = await sheet.evaluate((id) => {
        const el = [...document.getElementById('omnisyn-demo-scenario').options].find((o) => o.value === id);
        let codes = [];
        try {
            codes = JSON.parse(el.getAttribute('data-fill') || '{}').codes ?? [];
        } catch {
            codes = [];
        }
        return { label: el.textContent.replace(/\s+/g, ' ').trim(), codes };
    }, step.id);
    const onPage = new Set(before.lines.map((line) => `${line.type}|${line.code}`));
    const expectReload = option.codes.some((item) => !onPage.has(`${item.type}|${item.code}`));
    await sheet.evaluate(() => {
        window.__walkthroughNav = true;
    });
    const dialogPromise = acceptNextDialog(page);
    dialogPromise.catch(() => {});
    const selecting = sheet.selectOption(DEMO_SELECT, step.id).then(() => null, (error) => error);
    const dialog = await dialogPromise;
    if (dialog.type !== 'confirm') {
        throw new Error(`${step.id}: the dialog after the choice is a ${dialog.type}, not a confirm`);
    }
    if (onBusy !== null) {
        await onBusy();
    }
    const selectError = await selecting;
    // A reload that starts right after the click can cut the click's own call short: that is not a failure.
    if (selectError !== null && !/context was destroyed|frame was detached|navigat/i.test(selectError.message)) {
        throw selectError;
    }
    await waitScenarioSettled(page, step.id, expectReload, options.savedSheetOk === true);
    await waitLineDescriptions(page, step.id);
    const { state, diffs } = await waitFillMatches(page, step);
    log(`${step.id}: chosen in the dropdown (${expectReload ? 'page reloaded' : 'filled in place'}), fill ${diffs.length === 0 ? 'matches scenarios.json' : `differs in ${diffs.join(', ')}`}`);
    return { label: option.label, confirmText: scrub(dialog.message), reloaded: expectReload, before, state, diffs };
}

/** True when the fee step is filled through the dropdown; throws when it must be but the page does not offer it. */
async function listedInDropdown(sheet, step) {
    if (fillMode !== 'dropdown' || !DEMO_IDS.has(step.id)) {
        return false;
    }
    const state = await readPageState(sheet);
    if (state.select.present && state.select.optionIds.includes(step.id)) {
        return true;
    }
    if ((step.codes ?? []).some((line) => line.siteLocal === true)) {
        // Listed only once the site-local code exists: said in the log and in the record, never silent.
        log(`${step.id}: not listed in the dropdown (it needs the site-local code), filled by hand`);
        return false;
    }
    throw new Error(`${step.id}: the module's demo scenarios list it, but the fee sheet's dropdown does not offer it${state.select.present ? '' : ' (no dropdown on the page)'}`);
}

/** Computed style of the OmniSyn toolbar parts, to show by data that the page carries the Bootstrap classes. */
async function readToolbarStyling(sheet) {
    return sheet.evaluate(() => {
        const describe = (selector) => {
            const el = document.querySelector(selector);
            if (!el) {
                return null;
            }
            const style = window.getComputedStyle(el);
            return { classes: el.className, backgroundColor: style.backgroundColor, color: style.color, borderRadius: style.borderTopLeftRadius, fontSize: style.fontSize };
        };
        return {
            checkButton: describe('#omnisyn-toolbar .omnisyn-check-button'),
            demoSelect: describe('#omnisyn-demo-scenario'),
            claimTypeSelect: describe('#omnisyn-claim-type'),
            grossInput: describe('#omnisyn-gross'),
        };
    });
}

/** Computed style of the first badge in the result area (the status badge of an answer). */
async function readBadgeStyling(sheet) {
    return sheet.evaluate(() => {
        // The redesigned panel shows the status as a pill in the card head; the skipped and local states keep a Bootstrap badge.
        const el = document.querySelector('#omnisyn-status .omnisyn-pill, #omnisyn-status .badge');
        if (!el) {
            return null;
        }
        const style = window.getComputedStyle(el);
        return { classes: el.className, text: el.textContent.trim(), backgroundColor: style.backgroundColor, color: style.color, borderRadius: style.borderTopLeftRadius, fontSize: style.fontSize };
    });
}

const hasClass = (entry, name) => entry !== null && typeof entry.classes === 'string' && entry.classes.split(/\s+/).includes(name);

/**
 * Photographs the dropdown (group A, on the visit of dropdownDemo.patient, after the toolbar step). Nothing here
 * presses Check, so no OmniSyn usage is drawn. Every shot is described in scenarios.json (dropdownDemo); what the
 * page showed goes to observed.json (dropdownDemo). The confirm text is recorded as text: a native dialog cannot be
 * photographed.
 */
async function runDropdownDemo(page) {
    const demo = config.dropdownDemo;
    const out = { patient: demo.patient, fillMode, shots: [] };
    try {
        const first = await readPageState(await feeFrame(page));
        if (!first.select.present) {
            throw new Error('the fee sheet has no Demo scenario dropdown');
        }
        out.optionCount = first.select.optionIds.length;
        out.optionIds = first.select.optionIds;
        for (const spec of demo.shots) {
            const entry = await takeDropdownShot(page, spec);
            out.shots.push(entry);
            log(`dropdown demo ${spec.id}: ${entry.captured ? 'captured' : `not captured (${entry.reason})`}`);
        }
        const confirms = out.shots.map((entry) => entry.confirmText).filter((text) => typeof text === 'string');
        out.confirmText = confirms.length > 0 ? confirms[0] : null;
        const busyEntry = out.shots.find((entry) => entry.action === 'busy');
        if (busyEntry !== undefined) {
            // busyShot: the locked-state picture exists and shows the busy text and the toolbar (measured, not assumed).
            out.busyShot = busyEntry.captured === true;
            out.busyTextInViewport = busyEntry.busyTextInViewport === true;
            if (busyEntry.captured !== true) {
                out.busyShotReason = busyEntry.reason;
            }
        }
        writeExtras({ dropdownDemo: out });
    } catch (error) {
        out.failed = true;
        out.error = scrub(error instanceof Error ? error.message : 'unknown error');
        writeExtras({ dropdownDemo: out });
        error.stepId = 'dropdown-demo';
        throw error;
    }
}

/**
 * Whether each element of the fee sheet lies inside what a screenshot of the page shows right now: inside the frame's own
 * viewport and, placed by the frame's box, inside the page's viewport. A selector that matches nothing reads as false.
 */
async function measureVisible(page, selectors) {
    const sheet = await feeFrame(page);
    const frameBox = await (await sheet.frameElement()).boundingBox();
    const view = page.viewportSize();
    const rects = await sheet.evaluate((list) => list.map((selector) => {
        const el = document.querySelector(selector);
        if (el === null) {
            return null;
        }
        const r = el.getBoundingClientRect();
        const style = window.getComputedStyle(el);
        return { top: r.top, bottom: r.bottom, left: r.left, right: r.right, shown: r.width > 0 && r.height > 0 && style.visibility !== 'hidden' && style.display !== 'none', frameHeight: window.innerHeight, frameWidth: window.innerWidth };
    }), selectors);
    const result = {};
    selectors.forEach((selector, index) => {
        const r = rects[index];
        const inFrame = r !== null && r.shown && r.top >= 0 && r.bottom <= r.frameHeight && r.left >= 0 && r.right <= r.frameWidth;
        const inPage = r !== null && frameBox !== null && view !== null && frameBox.y + r.top >= 0 && frameBox.y + r.bottom <= view.height && frameBox.x + r.left >= 0 && frameBox.x + r.right <= view.width;
        result[selector] = { visible: inFrame && inPage, rect: r === null ? null : { top: Math.round(r.top), bottom: Math.round(r.bottom) } };
    });
    return { viewport: view, frameBox: frameBox === null ? null : { x: Math.round(frameBox.x), y: Math.round(frameBox.y), width: Math.round(frameBox.width), height: Math.round(frameBox.height) }, elements: result };
}

async function takeDropdownShot(page, spec) {
    const file = join(SHOTS_DROPDOWN, spec.file);
    const entry = { id: spec.id, action: spec.action, file: spec.file, captured: false };
    if (spec.action === 'placeholder') {
        const state = await readPageState(await feeFrame(page));
        const empty = state.claimType === '' && state.careSetting === '' && state.gross === '' && state.oncology.length === 0 && state.lines.length === 0;
        if (state.select.value !== '' || state.select.placeholder !== DEMO_PLACEHOLDER || !empty) {
            throw new Error(`${spec.id}: the dropdown is not closed on the placeholder "${DEMO_PLACEHOLDER}" with an empty toolbar and no lines (placeholder "${state.select.placeholder}", value "${state.select.value}")`);
        }
        await takeShot(page, file, true);
        return { ...entry, captured: true, placeholderText: state.select.placeholder, toolbarEmpty: true, lineCount: 0 };
    }
    if (spec.action === 'open-list') {
        const sheet = await feeFrame(page);
        const count = (await readPageState(sheet)).select.optionIds.length + 1;
        const rows = Math.min(count, OPEN_LIST_MAX_ROWS);
        await sheet.evaluate((size) => {
            document.getElementById('omnisyn-demo-scenario').size = size;
        }, rows);
        await page.waitForTimeout(400);
        await takeShot(page, file, true);
        await (await feeFrame(page)).evaluate(() => document.getElementById('omnisyn-demo-scenario').removeAttribute('size'));
        return { ...entry, captured: true, expandedInPlace: true, rowsShown: rows, optionCount: count - 1 };
    }
    const target = steps.find((s) => s.id === spec.scenario);
    if (spec.action === 'choose') {
        const result = await chooseScenario(page, target);
        const note = checkChoice(spec, target, result);
        await page.waitForTimeout(800);
        await takeShot(page, file, true);
        return { ...entry, ...note, captured: true, scenario: target.id, optionLabel: result.label, confirmText: result.confirmText, reloaded: result.reloaded, fillMatches: result.diffs.length === 0, fillDiff: result.diffs };
    }
    // busy: the form post of the reload is slowed down so the locked state stays on screen long enough to photograph.
    const delayed = async (route) => {
        if (route.request().method() === 'POST') {
            await new Promise((resolve) => setTimeout(resolve, BUSY_DELAY_MS));
        }
        await route.continue();
    };
    const pattern = /fee_sheet/;
    await page.route(pattern, delayed);
    let busy = { seen: false, text: null, measured: null, error: null };
    try {
        const result = await chooseScenario(page, target, async () => {
            const end = Date.now() + BUSY_LOOK_MS;
            while (Date.now() < end) {
                const text = await (async () => {
                    try {
                        return (await readPageState(await feeFrame(page))).busyText;
                    } catch {
                        return null;
                    }
                })();
                if (text) {
                    // The window grows to the height of the page and the frame is at its top, so the toolbar and the
                    // status area below it are both in the picture; what the picture shows is measured right before it.
                    try {
                        let measured = null;
                        await takeShot(page, file, true, async () => {
                            measured = await measureVisible(page, ['.omnisyn-scenario-busy', '#omnisyn-toolbar', '#omnisyn-status']);
                        });
                        busy = { seen: true, text, measured, error: null };
                    } catch (error) {
                        // The reload can arrive while the window is being resized: the shot is then not taken, with the reason recorded.
                        busy = { seen: false, text, measured: null, error: scrub(error instanceof Error ? error.message : 'unknown error') };
                    }
                    return;
                }
                await page.waitForTimeout(150);
            }
        });
        checkChoice(spec, target, result);
        const base = { ...entry, scenario: target.id, optionLabel: result.label, confirmText: result.confirmText, reloaded: result.reloaded, fillMatches: result.diffs.length === 0, fillDiff: result.diffs, delayMs: BUSY_DELAY_MS };
        if (!busy.seen) {
            const why = busy.error !== null ? `the picture could not be taken while the lines were being added (${busy.error})` : `the busy text "Adding scenario lines..." was not visible within ${BUSY_LOOK_MS / 1000} s of the confirm${result.reloaded ? '' : ' (every code was already on the page, so there was no reload to wait for)'}`;
            return { ...base, captured: false, busyTextInViewport: false, reason: why };
        }
        const busyVisible = busy.measured.elements['.omnisyn-scenario-busy'].visible;
        const toolbarVisible = busy.measured.elements['#omnisyn-toolbar'].visible;
        const measured = { busyTextInViewport: busyVisible, toolbarInViewport: toolbarVisible, statusAreaInViewport: busy.measured.elements['#omnisyn-status'].visible, viewport: busy.measured.viewport, frameBox: busy.measured.frameBox, busyRect: busy.measured.elements['.omnisyn-scenario-busy'].rect };
        if (!busyVisible || !toolbarVisible) {
            // A picture that does not show the busy text and the toolbar is no evidence of the locked state: it is removed.
            unlinkSync(file);
            return { ...base, ...measured, captured: false, reason: `the busy text or the toolbar was outside the visible area of the picture (busy text ${busyVisible ? 'inside' : 'outside'}, toolbar ${toolbarVisible ? 'inside' : 'outside'}); the picture was not kept` };
        }
        return { ...base, ...measured, captured: true, busyText: busy.text };
    } finally {
        await page.unroute(pattern, delayed);
    }
}

/**
 * What a choice must have done to the page, besides filling it: no line may be ticked for deletion, a replaced
 * scenario's line must be gone from the page (removed, not struck through), the dropdown is on the placeholder.
 * A difference is a PROBLEM line (exit 1); the shot is still taken so the page can be looked at.
 */
function checkChoice(spec, target, result) {
    const note = {};
    if (result.diffs.length > 0) {
        problems.push(`${spec.id}: the dropdown fill of ${target.id} differs from scenarios.json in ${result.diffs.join(', ')}`);
    }
    note.selectValueAfter = result.state.select.value;
    note.linesAfter = result.state.lines;
    if (spec.replaces !== undefined) {
        const previous = steps.find((s) => s.id === spec.replaces);
        const keep = new Set((target.codes ?? []).map((line) => lineKey(line.type, line.code)));
        const stillThere = result.state.lines.filter((line) => (previous.codes ?? []).some((p) => lineKey(p.type, p.code) === lineKey(line.type, line.code)) && !keep.has(lineKey(line.type, line.code)));
        note.replaced = spec.replaces;
        note.linesBefore = result.before.lines;
        note.replacedLineGone = stillThere.length === 0;
        if (stillThere.length > 0) {
            problems.push(`${spec.id}: after choosing ${target.id} the line(s) of ${spec.replaces} are still on the page: ${stillThere.map((line) => `${line.type} ${line.code}${line.deleted ? ' (ticked for deletion)' : ''}`).join(', ')}`);
        }
    }
    return note;
}

async function runFeeStep(page, step) {
    const started = Date.now();
    let sheet = await feeFrame(page);
    const missing = [];
    const viaDropdown = await listedInDropdown(sheet, step);
    let dropdown = null;
    if (viaDropdown) {
        // The dropdown adds the lines (through the fee sheet's own code search) and fills the toolbar.
        dropdown = await chooseScenario(page, step);
        if (dropdown.diffs.length > 0) {
            problems.push(`${step.id}: the dropdown fill differs from scenarios.json in ${dropdown.diffs.join(', ')}`);
        }
    } else {
        for (const line of step.codes ?? []) {
            if (!(await addCode(page, line))) {
                missing.push(`${line.type} ${line.code}`);
            }
        }
    }
    sheet = await feeFrame(page);
    const shown = judgeFeeLines(step.id, await readLines(sheet), viaDropdown);
    if (!viaDropdown) {
        await fillPanel(sheet, step);
    }
    const save = step.action === 'save';
    if (save) {
        await selectProvider(sheet, config.demoProvider);
        await watchSubmit(sheet);
    }
    await shot(page, step, 'input', true);
    if (save) {
        await sheet.click('button[name=bn_save]');
    } else {
        await sheet.click('.omnisyn-check-button');
    }
    const answer = await waitStatus(page, () => feeFrame(page));
    await page.waitForTimeout(800);
    await shot(page, step, 'output', true);
    sheet = await feeFrame(page);
    await recordBadgeStyling(sheet, step, answer);
    const submitted = save ? await sheet.evaluate(() => window.__walkthroughSubmitted === true).catch(() => null) : null;
    const panelFacts = await readTrailPanel(sheet);
    const figures = answer ? panelFigures(answer) : null;
    const result = {
        klass: step.klass,
        patient: step.patient,
        expected: step.expected,
        ...(step.reportOnly === true ? { reportOnly: true } : {}),
        ...(typeof step.expectedSource === 'string' ? { expectedSource: step.expectedSource } : {}),
        recordedLive: step.recordedLive ?? null,
        observedStatus: answer ? answer.status : null,
        panelPrintButton: panelFacts.printButton,
        // What the insurer view (group L) and the task decisions (group G) need from this check: the claim the panel
        // names, the patient token of the panel and the figures of the panel (the Bill and the settlement total).
        claimRef: figures === null ? null : figures.claimRef,
        claimRefSource: figures === null || figures.claimRef === null ? null : 'panel',
        patientToken: panelFacts.patientToken,
        panelBill: figures === null || figures.bill === undefined ? null : figures.bill,
        panelTotal: figures === null || figures.total === undefined ? null : figures.total,
        // The amount of each payer row of the panel (null = not assessed): where the panel has no Bill (UNPRICED), the
        // Known total of Screen 4 is the sum of these known amounts.
        panelRows: answer && answer.figures ? Object.fromEntries(Object.entries(answer.figures.rows).map(([key, text]) => [key, moneyNumber(text)])) : null,
        observedErrors: answer ? errorCodesIn(answer.fullText) : [],
        observedText: answer ? answer.text : null,
        observedAmounts: answer ? amountsIn(answer) : null,
        saveSubmitted: submitted,
        lines: shown.lines,
        codesNotFound: missing,
        filledBy: viaDropdown ? 'dropdown' : 'manual',
        ...(viaDropdown ? {
            dropdownOption: dropdown.label,
            dropdownConfirmText: dropdown.confirmText,
            dropdownReloaded: dropdown.reloaded,
            dropdownFillMatches: dropdown.diffs.length === 0,
            dropdownFillDiff: dropdown.diffs,
        } : {}),
        seconds: Math.round((Date.now() - started) / 1000),
    };
    judge(step, result, shown.problems, answer ? answer.fullText : '');
    log(`${step.id}: ${step.reportOnly === true ? 'no recorded expectation (reported, not asserted)' : `expected ${step.expected.status}`}, observed ${result.observedStatus ?? 'no answer'}`);
    await pause(page, PAUSE_BETWEEN_CHECKS_MS);
    return result;
}

/**
 * judgeLines for the lines read from the fee sheet. On the dropdown path an ICD10 line with an empty description is
 * accepted and marked descriptionBlank: core's newcodes path adds a diagnosis row without a description lookup (the
 * manual search fills it from the picked result). Everything else, a non-empty ICD10 description included, is judged
 * as before: the seeded description and fee.
 */
function judgeFeeLines(stepId, read, viaDropdown) {
    const blank = (line) => viaDropdown && line.type === 'ICD10' && line.description === '';
    // The dropdown fills the fee its scenario declares (demo_scenarios.json); that fee, not the catalogue price, is expected.
    const overrides = new Map();
    if (viaDropdown) {
        const scenario = demoData.scenarios.find((item) => item.id === stepId);
        for (const code of scenario?.codes ?? []) {
            if (typeof code.fee === 'string' && code.fee !== '') {
                overrides.set(`${code.type}|${code.code}`, code.fee);
            }
        }
    }
    const judged = judgeLines(catalogue, stepId, read.filter((line) => !blank(line)), overrides);
    const queue = [...judged.lines];
    const lines = read.map((line) => (blank(line) ? { ...line, descriptionOk: null, feeOk: null, descriptionBlank: true } : queue.shift()));
    return { lines, problems: judged.problems };
}

let badgeStylingRecorded = false;

/** Once per capture process: the computed style of the status badge of the first answer, for observed.json styling. */
async function recordBadgeStyling(sheet, step, answer) {
    if (answer === null) {
        return;
    }
    const badge = await readBadgeStyling(sheet);
    if (badge === null) {
        problems.push(`${step.id}: the answer panel shows no badge`);
        return;
    }
    if (!badgeStylingRecorded) {
        badgeStylingRecorded = true;
        writeExtras({ styling: { badge: { step: step.id, ...badge, hasBadgeClass: hasClass(badge, 'badge'), hasPillClass: hasClass(badge, 'omnisyn-pill') } } });
    }
}

function judge(step, result, lineProblems, fullText) {
    for (const problem of lineProblems) {
        problems.push(problem);
    }
    if (step.reportOnly === true) {
        // No expectation is recorded anywhere for this step: the observed status is reported, nothing is asserted.
        result.matchesExpectation = null;
        if (result.codesNotFound.length > 0) {
            problems.push(`${step.id}: the code search found nothing for ${result.codesNotFound.join(', ')}`);
        }
        if (result.lines.length < (step.codes ?? []).length) {
            problems.push(`${step.id}: ${(step.codes ?? []).length} code lines expected on the fee sheet, ${result.lines.length} found`);
        }
        return;
    }
    const want = step.expected;
    const statusOk = result.observedStatus === want.status;
    const saveOk = want.saveBlocked === undefined || result.saveSubmitted === !want.saveBlocked;
    const wantAmounts = want.amounts ?? {};
    const amountsOk = Object.entries(wantAmounts).every(([key, value]) => result.observedAmounts !== null && result.observedAmounts[key] === value);
    result.matchesExpectation = statusOk && saveOk && amountsOk;
    if (result.codesNotFound.length > 0) {
        problems.push(`${step.id}: the code search found nothing for ${result.codesNotFound.join(', ')}`);
    }
    if (result.lines.length < (step.codes ?? []).length) {
        problems.push(`${step.id}: ${(step.codes ?? []).length} code lines expected on the fee sheet, ${result.lines.length} found`);
    }
    if (step.divergent) {
        result.divergenceConfirmed = result.observedStatus === step.recordedLive.status;
        return;
    }
    if (!result.matchesExpectation) {
        problems.push(`${step.id}: expected ${want.status}${amountsText(wantAmounts)}, observed ${result.observedStatus ?? 'no answer'}${result.observedAmounts ? amountsText(result.observedAmounts) : ''}`);
    }
    if (typeof step.requireTextShown === 'string') {
        // The panel prints the message of REFERRED and ADVISORY answers, not the error code.
        if (!fullText.includes(step.requireTextShown)) {
            problems.push(`${step.id}: the panel text does not contain "${step.requireTextShown}"`);
        }
    }
}

function amountsText(amounts) {
    const parts = Object.entries(amounts).filter(([, value]) => value !== null && value !== undefined).map(([key, value]) => `${key} ${value}`);
    return parts.length > 0 ? ` (${parts.join(', ')})` : '';
}

async function runGapStep(page, step) {
    let sheet = await feeFrame(page);
    await shot(page, step, 'input', true);
    await sheet.selectOption('#omnisyn-claim-type', 'SOC_OUTPATIENT');
    await sheet.evaluate(() => {
        document.querySelector('.omnisyn-more').open = true;
    });
    await page.waitForTimeout(600);
    sheet = await feeFrame(page);
    const names = await sheet.$$eval('#omnisyn-toolbar input, #omnisyn-toolbar select', (els) => els.map((e) => e.id));
    const identity = names.filter((n) => /(^|[-_])name([-_]|$)|nric|identity/i.test(n));
    await shot(page, step, 'output', true);
    if (identity.length > 0) {
        problems.push(`${step.id}: an identity input exists in the panel`);
    }
    log(`${step.id}: identity inputs found in the panel: ${identity.length}`);
    return { klass: step.klass, patient: step.patient, identityInputs: identity, inputCount: names.length, filledBy: 'manual' };
}

/**
 * The value of the option of a code type select whose label starts with the code type: the Codes screen labels are
 * "CPT4 Procedure/Service", "ICD10 Diagnosis" and so on, not the bare type.
 */
async function codeTypeOption(page, selector, type) {
    const options = await page.$$eval(`${selector} option`, (els) => els.map((e) => ({ value: e.value, label: e.textContent.trim() })));
    const match = options.find((o) => o.label === type || o.label.startsWith(`${type} `));
    if (!match) {
        throw new Error(`the Codes screen has no code type option starting with ${type}; its options are ${options.map((o) => o.label).join(', ')}`);
    }
    return { value: match.value };
}

/**
 * Creates the site-local code of scenarios.json (siteLocalCode) as admin through Administration > Practice > Codes,
 * unless it exists. The capture does this before the step that uses it; it is a preparation and not screenshotted.
 * Returns 'created' or 'existing'. Every failure names the step and stops the capture.
 */
async function ensureSiteLocalCode(browser, step) {
    const wanted = config.siteLocalCode;
    const context = await browser.newContext({ viewport: VIEWPORT });
    const page = await context.newPage();
    const alerts = [];
    page.on('dialog', (dialog) => {
        alerts.push(dialog.message());
        dialog.accept().catch(() => {});
    });
    const listed = async () => {
        await page.goto(`${baseUrl}${CODES_PATH}`);
        await page.waitForSelector('select[name="filter[]"]', { timeout: 30000 });
        await page.selectOption('select[name="filter[]"]', await codeTypeOption(page, 'select[name="filter[]"]', wanted.type));
        await page.fill('input[name=search]', wanted.code);
        await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('input[name=go]')]);
        const codes = await page.$$eval('tr', (rows) => rows.map((row) => {
            const cell = row.querySelector('td');
            return cell ? cell.innerText.trim() : '';
        }));
        return codes.includes(wanted.code);
    };
    try {
        await loginAdmin(page);
        if (await listed()) {
            log(`${step.id}: site-local code ${wanted.code} exists`);
            return 'existing';
        }
        await page.goto(`${baseUrl}${CODES_PATH}`);
        await page.waitForSelector('#code_type', { timeout: 30000 });
        await page.selectOption('#code_type', await codeTypeOption(page, '#code_type', wanted.type));
        await page.fill('input[name=code]', wanted.code);
        await page.fill('input[name=code_text]', wanted.text);
        await page.check('input[name=active]');
        const levels = await page.$$eval('input[name^="fee["]', (inputs) => inputs.map((input) => input.name));
        const levelName = `fee[${PRICE_LEVEL_OPTION}]`;
        if (levels.length === 0) {
            throw new Error('the Codes form shows no price level input (fee[...])');
        }
        if (!levels.includes(levelName)) {
            throw new Error(`the Codes form has no standard price level input; its price levels are ${levels.join(', ')}`);
        }
        await page.fill(`input[name="${levelName}"]`, String(wanted.fee));
        await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.evaluate(() => window.submitAdd())]);
        await page.waitForTimeout(1000);
        // The verdict is whether the code is listed; an alert (often with an empty message) does not fail the step.
        if (!(await listed())) {
            const messages = alerts.map((message) => message.trim()).filter((message) => message !== '');
            throw new Error(`the code ${wanted.code} is not listed after Add as New; alerts: ${messages.length > 0 ? messages.join(' | ') : '(none)'}`);
        }
        log(`${step.id}: site-local code ${wanted.code} created as admin`);
        return 'created';
    } finally {
        await context.close();
    }
}

/** The claim reference and patient token of the Check of each fee step run by this process (the task decisions of group G use them). */
const checkClaims = new Map();

/** One fresh browser session per step: a clean fee sheet (lines saved by an earlier run are deleted first). */
async function runInSession(browser, step) {
    const prepared = {};
    if ((step.codes ?? []).some((line) => line.siteLocal === true)) {
        prepared.siteLocalCode = await ensureSiteLocalCode(browser, step);
    }
    const context = await browser.newContext({ viewport: VIEWPORT });
    const page = await context.newPage();
    try {
        await login(page, null);
        await openPatient(page, step.patient, null);
        const dated = {};
        const encounterFrame = await newEncounter(page, null, step.encounterDate ?? null, dated);
        await openFeeSheet(page, encounterFrame, null);
        const fields = step.kind === 'gap' ? await runGapStep(page, step) : await runFeeStep(page, step);
        if (step.encounterDate !== undefined) {
            fields.encounterDate = dated.date;
        }
        if (step.kind === 'fee') {
            Object.assign(fields, await runPrintoutAfterSave(browser, step, fields));
            checkClaims.set(step.id, { claimRef: fields.claimRef, patientToken: fields.patientToken });
        }
        record(step, { ...fields, ...prepared });
    } finally {
        await context.close();
    }
}


// Answers that must show the Print button; any other answer is printed after Save too when its panel offers the button.
const PRINT_STATUSES = ['CLEARED', 'ADVISORY'];

/**
 * After the output picture of a fee step whose panel offers "Print patient cost estimate" (whatever the status): the same scenario is
 * filled on a fresh visit of the same patient, the sheet is Saved (a real save), the visit is reopened in a new
 * session (the saved-sheet toolbar), Check is pressed again and Print is pressed. The printout is photographed as
 * `<n>-<slug>-printout.png`. After a Save the printout must list the saved items and must not ask the total-only
 * confirm. The saved lines are deleted again at the end, so a later step on the same patient starts from an empty sheet.
 * Returns the fields recorded in observed.json. A step that cannot do this says why in printoutSkipReason.
 * The printout is also where the token is read that the insurer uses in group L (tokenOnPrintout, printoutToken,
 * tokenSource printout); a step without a printout records tokenOnPrintout null and tokenSource panel.
 */
async function runPrintoutAfterSave(browser, step, first) {
    const printout = await takePrintoutAfterSave(browser, step, first);
    // The token link of the insurer view: with a printout, the token read from it; without one, the token of the panel.
    if (typeof printout.printoutShot === 'string') {
        return printout;
    }
    return { ...printout, tokenOnPrintout: null, printoutToken: null, tokenSource: 'panel' };
}

async function takePrintoutAfterSave(browser, step, first) {
    const printable = PRINT_STATUSES.includes(first.observedStatus);
    if (printable && first.panelPrintButton !== true) {
        problems.push(`${step.id}: the ${first.observedStatus} panel shows no "Print patient cost estimate" button`);
    }
    if (first.panelPrintButton !== true) {
        return { printButtonPresent: false, printoutSkipReason: `the panel of the ${first.observedStatus ?? 'missing'} answer offers no Print button` };
    }
    if (step.encounterDate !== undefined) {
        return { printButtonPresent: true, printoutSkipReason: 'the step uses a dated visit (a second save and reopen would need a second visit on that date)' };
    }
    const fileName = `${step.n}-${step.slug}-printout.png`;
    const context = await newTrailContext(browser);
    let second = null;
    let stage = 'login';
    try {
        const page = await context.newPage();
        await login(page, null);
        stage = 'open the visit';
        await openPatient(page, step.patient, null);
        await openFeeSheet(page, await newEncounter(page, null), null);
        stage = 'fill the scenario';
        let sheet = await feeFrame(page);
        if (await listedInDropdown(sheet, step)) {
            await chooseScenario(page, step);
        } else {
            for (const line of step.codes ?? []) {
                if (!(await addCode(page, line))) {
                    problems.push(`${step.id}: the code search found nothing for ${line.type} ${line.code} (printout visit)`);
                }
            }
            await fillPanel(await feeFrame(page), step);
        }
        sheet = await feeFrame(page);
        const toSave = await readLines(sheet);
        stage = 'save';
        const saved = await saveTrailSheet(page, step, false);
        await context.close();
        stage = 'reopen';
        second = await newTrailContext(browser);
        const reopened = await openTrailSheet(second, step.patient, step, true);
        const { read, lines } = await readSavedToolbar(reopened);
        const feeCents = sumFeeCents(lines);
        const bad = (text) => problems.push(`${step.id}: printout visit: ${text}`);
        if (read.savedMarker !== true) {
            bad('the reopened sheet does not count as saved');
        }
        if (lines.length !== toSave.length) {
            bad(`${toSave.length} line(s) were saved, the reopened sheet shows ${lines.length}`);
        }
        stage = 'check on the saved sheet';
        // The saved sheet keeps its lines and locks the claim type, care setting and Gross; the "More OmniSyn fields" are not
        // stored, so the clerk fills them again, as the first Check had them.
        await fillPanel(await feeFrame(reopened), step, true);
        const checked = await pressTrailCheck(reopened, step, false, true);
        // The saved sheet locks its Gross to the sum of the saved fees. When the scenario's lines do not add up to its
        // Gross, that is another claim and OmniSyn may answer another status: it is recorded, not hidden.
        const statusAfterSave = checked.status;
        if (!checked.printButton || checked.claimRef === null || checked.bill === undefined) {
            return {
                printButtonPresent: true,
                printoutFirstStatus: first.observedStatus,
                printoutSavedStatus: statusAfterSave,
                printoutSavedFeeCents: feeCents,
                printoutGrossAfterSave: read.grossValue,
                printoutSkipReason: `after the Save the Check on the reopened sheet (Gross locked to ${read.grossValue}, the sum of the saved fees) answered ${statusAfterSave}, a panel without a Print button or without figures, so there is no printout to photograph`,
            };
        }
        if (statusAfterSave !== first.observedStatus) {
            bad(`the Check on the saved sheet answered ${statusAfterSave}, the first Check ${first.observedStatus}`);
        }
        stage = 'print';
        const billable = lines.filter((line) => line.type !== 'ICD10');
        const checkedPanel = checkedFacts(checked);
        // The module lists the saved items only when their fees add up to the OmniSyn Bill (FeeTotalMatcher); otherwise it
        // asks first and then prints the total only. Which of the two applies is derived from the page: the saved fees
        // against the Bill of the panel, both read from the reopened sheet.
        const billableCents = sumFeeCents(billable);
        const panelCents = centsOfNumber(checkedPanel.bill);
        const feesAddUp = billableCents !== null && panelCents !== null && billableCents === panelCents && billable.length > 0;
        const printed = await pressPrint(reopened, second, step, checkedPanel, !feesAddUp, { inputShot: false, file: join(SHOTS, fileName), savedSheet: true });
        const itemsListed = printed.itemsListed === true && printed.printoutItems.length === billable.length && printed.itemSumCents === printed.printoutTotalCents;
        const totalEquals = printed.printoutTotalCents === printed.panelTotalCents;
        if (feesAddUp && !itemsListed) {
            bad(`the printout lists ${printed.printoutItems.length} item row(s) for ${billable.length} saved fee sheet line(s) (not diagnoses), or their sum differs from its total`);
        }
        if (!feesAddUp && (printed.itemsListed || printed.printoutItems.length > 0)) {
            bad('the saved fees do not add up to the Bill, yet the printout lists items');
        }
        if (!totalEquals) {
            bad('the total of the printout differs from the Bill of the panel');
        }
        stage = 'the token on the bill';
        // The bill carries the patient token in a box labelled "Patient token"; the insurer finds the claim by it. It must
        // be there, and equal the token of the panel of the Check that produced the printout and of the first Check.
        const tokenOnPrintout = typeof printed.printoutToken === 'string' && printed.printoutToken !== '';
        if (!tokenOnPrintout) {
            bad('the printout shows no patient token (.omnisyn-est-token code.omnisyn-est-token-value is missing or empty)');
        } else {
            if (printed.printoutTokenLabel !== TOKEN_LABEL) {
                bad(`the token box of the printout is labelled "${printed.printoutTokenLabel}", not "${TOKEN_LABEL}"`);
            }
            if (printed.printoutToken !== checked.patientToken) {
                bad('the token of the printout differs from the patient token of the panel of the Check that produced it');
            }
            if (first.patientToken !== null && printed.printoutToken !== first.patientToken) {
                bad('the token of the printout differs from the patient token of the panel of the first Check');
            }
        }
        stage = 'clear the saved lines';
        await clearLines(reopened);
        log(`${step.id}: printout after Save, ${printed.printoutItems.length} item row(s), saved fee sum ${feeCents}, patient token on the bill: ${tokenOnPrintout}`);
        return {
            printButtonPresent: true,
            printoutShot: fileName,
            printoutItemsListed: itemsListed,
            printoutTotalEqualsPanel: totalEquals,
            printoutConfirmShown: !feesAddUp,
            printoutItemsWithheld: !feesAddUp,
            ...(feesAddUp ? {} : { printoutWithheldBecause: 'the saved fee sheet lines do not add up to the Bill of the panel, so the module asks first and prints the total only', printoutSavedFeeSumCents: billableCents, printoutPanelTotalCents: panelCents /* the Bill of the panel in cents; the key name is read by the acceptance checks */, printoutConfirmText: printed.confirmText }),
            printoutFirstStatus: first.observedStatus,
            printoutSavedStatus: statusAfterSave,
            printoutSameStatusAsCheck: statusAfterSave === first.observedStatus,
            printoutGrossAfterSave: read.grossValue,
            printoutSavedLineCount: lines.length,
            printoutSavedFeeCents: feeCents,
            printoutItemCount: printed.printoutItems.length,
            printoutTotal: printed.printoutTotal,
            printoutSaveClaimRef: saved.saveCheck.claimRef,
            printoutClaimRef: printed.claimRef,
            printoutPhotographedFrom: printed.printoutPhotographedFrom,
            tokenOnPrintout,
            printoutToken: tokenOnPrintout ? printed.printoutToken : null,
            printoutTokenLabel: printed.printoutTokenLabel,
            tokenSource: 'printout',
        };
    } catch (error) {
        // The error is rethrown with the stage of the printout visit it came from.
        throw new Error(`printout visit, stage "${stage}": ${error instanceof Error ? error.message : 'unknown error'}`, { cause: error });
    } finally {
        await context.close().catch(() => {});
        if (second !== null) {
            await second.close().catch(() => {});
        }
    }
}

/** Group A: log in, find the patient, open the visit and the fee sheet, once, with SYN-P01. */
async function runSetupGroup(browser, setupSteps) {
    const bySlug = Object.fromEntries(setupSteps.map((s) => [s.slug, s]));
    const setup = {
        login: bySlug['login-picker'],
        search: bySlug['patient-search'],
        encounter: bySlug['new-encounter'],
        toolbar: bySlug['fee-sheet-toolbar'],
    };
    const patient = config.dropdownDemo.patient;
    const context = await browser.newContext({ viewport: VIEWPORT });
    const page = await context.newPage();
    let current = setup.login;
    try {
        await login(page, setup.login);
        record(setup.login, { patient, pickerShown: true });
        current = setup.search;
        await openPatient(page, patient, setup);
        record(setup.search, { patient, found: true });
        current = setup.encounter;
        const encounterFrame = await newEncounter(page, setup);
        record(setup.encounter, { patient, formShown: true });
        current = setup.toolbar;
        await openFeeSheet(page, encounterFrame, setup.toolbar);
        record(setup.toolbar, { patient, toolbarShown: true });
        log('group A: 4 steps captured');
        current = { id: 'dropdown-demo' };
        const styling = await readToolbarStyling(await feeFrame(page));
        writeExtras({ styling: { toolbar: { ...styling, checkButtonHasBtnClass: hasClass(styling.checkButton, 'btn'), demoSelectHasFormControlClass: hasClass(styling.demoSelect, 'form-control') } } });
        if (!hasClass(styling.checkButton, 'btn') || !hasClass(styling.demoSelect, 'form-control')) {
            problems.push('styling: the Check button lacks the class btn or the dropdown lacks form-control');
        }
        await runDropdownDemo(page);
        log(`dropdown demo: ${config.dropdownDemo.shots.length} shots handled`);
    } catch (error) {
        error.stepId = current.id;
        throw error;
    } finally {
        await context.close();
    }
}

// ---- OmniSyn back-office steps (screens 2, 3, 6 and 7) ----

async function getWeb(browser) {
    if (web === null) {
        web = new OmniSynWeb(browser, { baseUrl: webUrl, user: process.env.OMNISYN_WEB_USER ?? '', password: process.env.OMNISYN_WEB_PASSWORD ?? '', viewport: VIEWPORT });
        await web.start();
    }
    return web;
}

const stepFile = (step, kind) => join(SHOTS, `${step.n}-${step.slug}-${kind}.png`);

/**
 * The claim reference of the Check of a fee step: from this process, else from the record that an earlier run of the
 * same group left in observed.json. There is no other way to find the task: a task is the one the Check created.
 */
function claimRefOfCheck(scenarioId, stepId) {
    const ref = checkClaims.get(scenarioId)?.claimRef ?? readObserved(VERSION).find((r) => r.id === scenarioId && r.failed !== true)?.claimRef ?? null;
    if (typeof ref !== 'string' || ref === '') {
        throw new Error(`${stepId}: the Check of ${scenarioId} left no claim reference, so its task cannot be found (run group G as a whole: the task to decide is the one that Check created)`);
    }
    return ref;
}

/**
 * The task a Check created, from the page of its claim: the task reference the stored answer carries (detail.hitl_task_ref,
 * or hitl_task.task_ref); where neither is there, the newest pending task of the expected type on that page (task
 * references are HITL-<date>-<sequence>, so they sort in creation order). Returns null when there is none.
 */
function taskOfClaim(detail, wanted) {
    const fromDetail = detail.response?.detail?.hitl_task_ref;
    if (typeof fromDetail === 'string' && fromDetail !== '') {
        return { taskRef: fromDetail, from: 'detail.hitl_task_ref of the claim' };
    }
    const fromTask = detail.response?.hitl_task?.task_ref;
    if (typeof fromTask === 'string' && fromTask !== '') {
        return { taskRef: fromTask, from: 'hitl_task.task_ref of the claim' };
    }
    const newest = (detail.tasks ?? []).filter((task) => task.state === 'PENDING' && task.task_type === wanted.taskType).map((task) => task.task_ref).sort().at(-1);
    return newest === undefined ? null : { taskRef: newest, from: 'the newest pending task of the type on the claim page' };
}

/** The tasks of a Screen 6 answer step. Each is the task that the Check of its scenario created, found through that Check's claim. */
async function runQueueStep(site, step) {
    site.beginReadOnly();
    const results = [];
    let inputTaken = false;
    for (const wanted of step.tasks) {
        const label = `${step.id}, ${wanted.scenario}`;
        const claimRef = claimRefOfCheck(wanted.scenario, step.id);
        // The page of the claim of the Check names its own task and the accident as it is now (no picture).
        const before = await site.openClaim(claimRef);
        const own = taskOfClaim(before, wanted);
        if (own === null) {
            throw new Error(`${label}: the claim ${claimRef} names no task, and no pending ${wanted.taskType} task is on its page`);
        }
        const ownRow = (before.tasks ?? []).find((task) => task.task_ref === own.taskRef);
        if (ownRow === undefined || ownRow.state !== 'PENDING' || ownRow.task_type !== wanted.taskType) {
            throw new Error(`${label}: the task ${own.taskRef} of the claim ${claimRef} is ${ownRow === undefined ? 'not listed on the claim page' : `${ownRow.task_type} ${ownRow.state}`}, expected a pending ${wanted.taskType} task (nothing was decided)`);
        }
        const accidentBefore = before.accident?.status ?? null;
        await site.openQueue();
        const found = await site.findTask(wanted.accidentRef, 30000, own.taskRef);
        if (found === null) {
            throw new Error(`${label}: the task ${own.taskRef} of the claim ${claimRef} is not in the pending queue for ${wanted.accidentRef} (nothing was decided)`);
        }
        // The database has no demo history, so the only pending task of the accident is the one the Check created (OmniSyn lifecycle.ts:241-251 reads
        // any pending task of the accident; nothing else writes tasks). Anything else listed here is a problem, and is recorded.
        const siblings = (site.queueSnapshots.at(-1) ?? []).filter((task) => task.accident_ref === wanted.accidentRef && task.task_ref !== own.taskRef).map((task) => ({ taskRef: task.task_ref, taskType: task.task_type }));
        for (const other of siblings) {
            problems.push(`${label}: the queue holds the task ${other.taskRef} (${other.taskType}) of ${wanted.accidentRef} besides the task of the Check; the database is not a no-history one (with no demo history only the task of the Check is pending on the accident)`);
        }
        await site.selectTask(found.taskRef);
        if (!(await site.canDecide(found.taskRef))) {
            throw new Error(`the OmniSyn web role may not decide the ${found.taskType} task of ${wanted.accidentRef}`);
        }
        await site.writeReason(found.taskRef, wanted.reason);
        if (!inputTaken) {
            await site.shot(stepFile(step, 'input'), step.id);
            inputTaken = true;
        }
        const notice = await site.decide(found.taskRef, wanted.answer);
        const state = new RegExp(`Recorded: (\\w+) on ${found.taskRef.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`).exec(notice);
        if (state === null) {
            throw new Error(`the notice after the decision does not record a state for ${found.taskRef}`);
        }
        // The claim page again: the task state and the accident status as OmniSyn holds them now.
        const after = await site.openClaim(claimRef);
        const afterRow = (after.tasks ?? []).find((task) => task.task_ref === found.taskRef);
        const accidentAfter = after.accident?.status ?? null;
        const want = wanted.expectAfter;
        if (state[1] !== want.taskState) {
            problems.push(`${label}: the task ${found.taskRef} was recorded ${state[1]}, expected ${want.taskState}`);
        }
        if (afterRow === undefined || afterRow.state !== want.taskState) {
            problems.push(`${label}: the claim page shows the task ${found.taskRef} as ${afterRow === undefined ? 'missing' : afterRow.state}, expected ${want.taskState}`);
        }
        if (accidentAfter !== want.accidentStatus) {
            problems.push(`${label}: the accident ${wanted.accidentRef} is ${accidentAfter} after the decision, expected ${want.accidentStatus} (${want.source})`);
        }
        results.push({
            scenario: wanted.scenario,
            accidentRef: wanted.accidentRef,
            claimRef,
            taskRef: found.taskRef,
            taskRefFrom: own.from,
            taskType: found.taskType,
            patient: found.patient,
            accidentStatus: found.accidentStatus,
            accidentStatusBefore: accidentBefore,
            answer: wanted.answer,
            reason: wanted.reason,
            decision: state[1],
            notice: scrub(notice),
            claimPageTaskState: afterRow === undefined ? null : afterRow.state,
            decidedBy: afterRow === undefined || typeof afterRow.decided_by !== 'string' ? null : scrub(afterRow.decided_by),
            accidentStatusAfter: accidentAfter,
            expectAfter: want,
            otherPendingTasksOfAccident: siblings,
        });
        log(`${step.id}: ${found.taskType} task ${found.taskRef} of the Check of ${wanted.scenario} (${own.from}) recorded as ${state[1]}, accident ${accidentAfter}`);
    }
    // The picture of the result: the queue as it is after the decision(s).
    await site.openQueue();
    const pending = await site.pendingTasks();
    const pendingRefs = (pending ?? []).map((task) => task.task_ref);
    for (const result of results) {
        if (pendingRefs.includes(result.taskRef)) {
            problems.push(`${step.id}: the decided task ${result.taskRef} is still in the pending queue`);
        }
        const gone = result.otherPendingTasksOfAccident.filter((sibling) => !pendingRefs.includes(sibling.taskRef));
        if (gone.length > 0) {
            problems.push(`${step.id}: a task that this step did not decide left the pending queue: ${gone.map((sibling) => sibling.taskRef).join(', ')}`);
        }
        result.otherPendingTasksOfAccidentAfter = result.otherPendingTasksOfAccident.filter((sibling) => pendingRefs.includes(sibling.taskRef)).length;
    }
    await site.page.evaluate(() => window.scrollTo(0, 0));
    await site.page.waitForTimeout(800);
    await site.shot(stepFile(step, 'output'), step.id);
    const decisionsPosted = site.decisionsSince();
    const otherWrites = site.writesSince().filter((write) => !DECISION_PATH.test(write)).length;
    if (decisionsPosted !== step.tasks.length || otherWrites !== 0) {
        problems.push(`${step.id}: ${decisionsPosted} decision request(s) and ${otherWrites} other write(s) were sent, expected ${step.tasks.length} and 0${otherWrites === 0 ? '' : ` (${site.writesSince().filter((write) => !DECISION_PATH.test(write)).join(', ')})`}`);
    }
    return { tasks: results, decisionsPosted, otherWrites, pendingTasksAfter: pendingRefs.length };
}

async function runRegistryStep(site, step) {
    await site.openRegistries(step.patient);
    await site.page.evaluate(() => window.scrollTo(0, 0));
    await site.shot(stepFile(step, 'input'), step.id);
    await site.scrollTo('#s2-acc-h');
    await site.shot(stepFile(step, 'output'), step.id);
    const records = await site.accidentRecords();
    const refs = records.map((r) => r.ref);
    const missing = (step.expectRefs ?? []).filter((ref) => !refs.includes(ref));
    for (const ref of missing) {
        problems.push(`${step.id}: accident record ${ref} is not shown on Screen 2 for ${step.patient}`);
    }
    log(`${step.id}: ${records.length} accident records shown, missing ${missing.length}`);
    return { patient: step.patient, accidentRecords: records, missingRefs: missing };
}

async function runElogStep(site, step) {
    await site.openElog();
    await site.page.evaluate(() => window.scrollTo(0, 0));
    await site.shot(stepFile(step, 'input'), step.id);
    await site.scrollTo('#s7-episodes-h');
    await site.shot(stepFile(step, 'output'), step.id);
    const pending = await site.text('[data-testid=s7-pending]');
    const episodes = await site.page.locator('#s7-episodes-h').locator('xpath=ancestor::section[1]').locator('tbody tr').count();
    const text = await site.maskedText('#s7-episodes-h >> xpath=ancestor::section[1]', 800);
    log(`${step.id}: pending requests ${pending || 'unknown'}, episode rows ${episodes}`);
    return { pendingRequests: pending, episodeRows: episodes, episodesText: text };
}

async function runAuditStep(site, step) {
    await site.openAudit();
    await site.page.evaluate(() => window.scrollTo(0, 0));
    await site.shot(stepFile(step, 'input'), step.id);
    const events = await site.page.locator('#s3-skip-h').count();
    if (events > 0) {
        await site.scrollTo('#s3-skip-h');
    } else {
        await site.page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    }
    await site.shot(stepFile(step, 'output'), step.id);
    const items = events > 0 ? await site.page.locator('#s3-skip-h').locator('xpath=ancestor::section[1]').locator('li').count() : 0;
    const chain = await site.maskedText('#s3-chain-h', 120);
    const text = events > 0 ? await site.maskedText('#s3-skip-h >> xpath=ancestor::section[1]', 800) : null;
    log(`${step.id}: chain "${chain}", checks that did not run listed: ${items}`);
    return { chain, notCheckedListed: events > 0, notCheckedItems: items, notCheckedText: text };
}

async function runBackofficeStep(browser, step) {
    const site = await getWeb(browser);
    let fields;
    if (step.screen === 6) {
        fields = await runQueueStep(site, step);
    } else if (step.screen === 2) {
        fields = await runRegistryStep(site, step);
    } else if (step.screen === 7) {
        fields = await runElogStep(site, step);
    } else {
        fields = await runAuditStep(site, step);
    }
    record(step, fields);
}

// ---- Group F: OpenEMR admin ----

async function maskSettings(page) {
    return page.evaluate((text) => {
        const saved = {};
        for (const id of ['base_url', 'integration_id']) {
            const field = document.getElementById(id);
            if (field) {
                saved[id] = field.value;
                field.value = text;
            }
        }
        window.__walkthroughSaved = saved;
    }, MASK_TEXT);
}

async function unmaskSettings(page) {
    await page.evaluate(() => {
        const saved = window.__walkthroughSaved ?? {};
        for (const [id, value] of Object.entries(saved)) {
            document.getElementById(id).value = value;
        }
    });
}

async function maskedShot(page, step, kind) {
    await maskSettings(page);
    await shot(page, step, kind);
    await unmaskSettings(page);
}

async function setBaseUrl(page, settingsUrl, value) {
    await page.goto(settingsUrl);
    await page.waitForSelector('#base_url', { timeout: 60000 });
    await page.fill('#base_url', value);
    await Promise.all([
        page.waitForLoadState('load'),
        page.click('#omnisyn-settings-form button[type=submit]'),
    ]);
    await page.waitForSelector('#base_url', { timeout: 60000 });
    return page.locator('.alert-success').count();
}

/** Puts the stored base URL back, with up to three attempts, and says plainly when it could not. */
async function restoreBaseUrl(page, settingsUrl, original) {
    for (let attempt = 1; attempt <= 3; attempt++) {
        try {
            const saved = await setBaseUrl(page, settingsUrl, original);
            if (saved > 0 && (await page.inputValue('#base_url')) === original) {
                return true;
            }
        } catch {
            process.stderr.write(`restore attempt ${attempt} failed\n`);
        }
        await page.waitForTimeout(3000);
    }
    process.stderr.write('ERROR: the stored OmniSyn base URL could not be restored; restore it on the settings page now.\n');
    return false;
}

async function pressTestConnection(page) {
    await page.evaluate(() => document.getElementById('omnisyn-test-connection').scrollIntoView({ block: 'center' }));
    await page.click('#omnisyn-test-connection');
    await page.waitForFunction(() => document.getElementById('omnisyn-test-result').textContent.trim() !== '', null, { timeout: 30000 }).catch(() => {});
    const text = (await page.locator('#omnisyn-test-result').innerText()).replace(/\s+/g, ' ').trim();
    const ok = !/could not|fault|fail|error/i.test(text) && text !== '';
    return { text: scrub(text), ok };
}

/** The number the settings page prints after "Events waiting to be recorded", read from the freshly loaded page. */
async function readEventsWaiting(page) {
    await page.waitForFunction(() => /Events waiting to be recorded\D*\d+/.test(document.body.innerText), null, { timeout: 30000 });
    const text = await page.evaluate(() => document.body.innerText);
    const hit = /Events waiting to be recorded\D*(\d+)/.exec(text);
    if (hit === null) {
        throw new Error('the settings page does not show "Events waiting to be recorded"');
    }
    return Number.parseInt(hit[1], 10);
}

async function runGroupF(browser, adminSteps) {
    const byId = Object.fromEntries(adminSteps.map((s) => [s.id, s]));
    const context = await browser.newContext({ viewport: { width: VIEWPORT.width, height: 1000 } });
    const page = await context.newPage();
    page.on('dialog', (dialog) => dialog.accept());
    await loginAdmin(page);
    // OpenEMR runs its background services (the outbox retry) from the logged-in main page. That page stays open in
    // its own browser context with its own admin login: a second tab in the settings context makes settings.php
    // answer 400.
    const driverContext = await browser.newContext({ viewport: VIEWPORT });
    const driverPage = await driverContext.newPage();
    await loginAdmin(driverPage);
    const settingsUrl = `${baseUrl}${MODULE_PATH}settings.php`;
    let current = byId.settings;
    let baseChanged = false;
    let original = '';
    try {
        // 35: settings page
        await page.bringToFront();
        await page.goto(settingsUrl);
        await page.waitForSelector('#base_url');
        const keyHint = await page.locator('#integration_key').evaluate((el) => el.value);
        await page.evaluate(() => window.scrollTo(0, 0));
        await maskedShot(page, current, 'input');
        await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
        await maskedShot(page, current, 'output');
        record(current, { keyFieldEmpty: keyHint === '', baseUrlHidden: true, integrationIdHidden: true });
        if (keyHint !== '') {
            problems.push('settings: the integration key field is not empty');
        }

        // 36: test connection
        current = byId['test-connection'];
        await page.evaluate(() => document.getElementById('omnisyn-test-connection').scrollIntoView({ block: 'center' }));
        await maskedShot(page, current, 'input');
        const connection = await pressTestConnection(page);
        await maskedShot(page, current, 'output');
        record(current, { text: connection.text, ok: connection.ok });
        log(`test-connection: ${connection.ok ? 'ok' : 'not ok'}: ${connection.text}`);
        if (!connection.ok) {
            problems.push('test-connection: the connection test did not succeed');
        }

        // 37: REPLAY part 1, OmniSyn unreachable
        current = byId['replay-late-1'];
        await page.goto(settingsUrl);
        await page.waitForSelector('#base_url', { timeout: 60000 });
        original = await page.inputValue('#base_url');
        if (original === '') {
            throw new Error('no base URL is stored, nothing to restore');
        }
        const saved = await setBaseUrl(page, settingsUrl, CLOSED_PORT_URL);
        if (saved === 0) {
            throw new Error('the closed-port URL was not saved');
        }
        baseChanged = true;
        // A second admin session for the fee sheet keeps the settings session untouched for the restore below.
        const feeContext = await browser.newContext({ viewport: VIEWPORT });
        try {
            const feePage = await feeContext.newPage();
            await loginAdmin(feePage);
            await openPatient(feePage, current.patient, null);
            const encounterFrame = await newEncounter(feePage, null);
            await openFeeSheet(feePage, encounterFrame, null);
            const fields = await runFeeStep(feePage, { ...current, action: 'save', slug: current.slug });
            await page.goto(settingsUrl);
            await page.waitForSelector('#base_url', { timeout: 60000 });
            fields.pageEventsWaiting = await readEventsWaiting(page);
            log(`replay-late-1: the settings page shows ${fields.pageEventsWaiting} events waiting`);
            record(current, { ...fields, printButtonPresent: false, printoutSkipReason: 'OmniSyn is unreachable on purpose, so the check is skipped and queued: the panel is the "not checked" badge and offers no Print button', outboxCountsRecordedBy: 'record-outbox.mjs (orchestrator SQL, counts only)' });
        } finally {
            await feeContext.close();
        }

        // 38: REPLAY part 2, base URL restored, the outbox retry delivers the skipped check
        current = byId['replay-late-2'];
        await page.bringToFront();
        if (!(await restoreBaseUrl(page, settingsUrl, original))) {
            throw new Error('the base URL was not restored');
        }
        baseChanged = false;
        await page.evaluate(() => window.scrollTo(0, 0));
        await maskedShot(page, current, 'input');
        const waitSeconds = Number.parseInt(process.env.CAPTURE_OUTBOX_WAIT_S ?? '', 10) || DEFAULT_OUTBOX_WAIT_S;
        log(`replay-late-2: waiting ${waitSeconds}s for the outbox retry (the main page in its own browser context drives the background service)`);
        await page.waitForTimeout(waitSeconds * 1000);
        // The settings page was loaded before the wait: reload it so the counter and the screenshot are current.
        await page.goto(settingsUrl);
        await page.waitForSelector('#base_url', { timeout: 60000 });
        const pageEventsWaiting = await readEventsWaiting(page);
        log(`replay-late-2: the settings page shows ${pageEventsWaiting} events waiting after the wait`);
        const retried = await pressTestConnection(page);
        await maskedShot(page, current, 'output');
        record(current, { waitedSeconds: waitSeconds, pageEventsWaiting, text: retried.text, ok: retried.ok, outboxCountsRecordedBy: 'record-outbox.mjs (orchestrator SQL, counts only)' });
        if (!retried.ok) {
            problems.push('replay-late-2: the connection did not work again after the base URL was restored');
        }

        // 39: OmniSyn Screen 3
        current = byId['replay-audit'];
        await runBackofficeStep(browser, current);

        // 40: reset demo
        current = byId['reset-demo'];
        await page.bringToFront();
        await page.goto(settingsUrl);
        await page.waitForSelector('#omnisyn-reset-confirm', { timeout: 30000 });
        await page.fill('#omnisyn-reset-confirm', RESET_PHRASE);
        await page.evaluate(() => document.getElementById('omnisyn-reset-confirm').scrollIntoView({ block: 'center' }));
        await maskedShot(page, current, 'input');
        await Promise.all([
            page.waitForLoadState('load'),
            page.click('#omnisyn-reset-demo-form button[type=submit]'),
        ]);
        await page.waitForTimeout(2500);
        await page.evaluate(() => window.scrollTo(0, 0));
        await shot(page, current, 'output');
        const resetText = (await page.locator('body').innerText()).replace(/\s+/g, ' ').trim().slice(0, 400);
        record(current, { text: scrub(resetText) });
        log('reset-demo: done');
    } catch (error) {
        error.stepId = current.id;
        throw error;
    } finally {
        if (baseChanged) {
            if (!(await restoreBaseUrl(page, settingsUrl, original))) {
                problems.push('the stored base URL was not restored');
            }
        }
        await driverContext.close();
        await context.close();
    }
}

// ---- Group K: one check from the dropdown to its records ----

/**
 * Facts handed from one trail step to the next. Group K runs as a whole in one process, so a later step never reads a
 * value from an earlier run: when a fact is missing the step stops and says which step must run before it.
 */
const trail = {};

const trailBase = (step) => {
    const base = steps.find((s) => s.id === step.scenario && s.kind === 'fee');
    if (base === undefined) {
        throw new Error(`${step.id}: scenario ${step.scenario} is not a fee step of scenarios.json`);
    }
    return base;
};

function needTrail(key, stepId) {
    if (trail[key] === undefined) {
        throw new Error(`${stepId}: it needs the facts of an earlier trail step ("${key}"); run group K as a whole`);
    }
    return trail[key];
}

/** Whole cents of a plain decimal text, or null (the same rule as the module's FeeTotalMatcher::cents). */
function centsOf(text) {
    const hit = /^(\d{1,12})(?:\.(\d+))?$/.exec(String(text ?? '').replace(/,/g, '').trim());
    if (hit === null) {
        return null;
    }
    const fraction = (hit[2] ?? '').replace(/0+$/, '');
    if (fraction.length > 2) {
        return null;
    }
    return Number.parseInt(hit[1], 10) * 100 + Number.parseInt(fraction.padEnd(2, '0'), 10);
}

/** The cents of a number as the panel or the API gives it (a number, or null for "not assessed"). */
const centsOfNumber = (value) => (value === null || value === undefined ? null : centsOf(String(value)));

/** The sum, in cents, of the saved fee-sheet lines; null when a line has no readable fee. */
function sumFeeCents(lines) {
    let sum = 0;
    for (const line of lines) {
        const cents = centsOf(line.fee);
        if (cents === null) {
            return null;
        }
        sum += cents;
    }
    return sum;
}

/**
 * The figures of an answer as numbers (null when "Not assessed"): the claim reference and total (what the old panel
 * called Total: the settlement total, see panelFigures; the Bill of the header is the gross when MAF applies, then
 * bill differs from total). The old "Known total" is not on the panel any more.
 */
function parsePanelText(answer) {
    const { claimRef, total, bill, mafApplied } = panelFigures(answer);
    return { claimRef, total, bill, mafApplied };
}

/** What the result panel offers beyond its text: the Print button and its confirm text, the patient token. */
async function readTrailPanel(sheet) {
    return sheet.evaluate(() => {
        const area = document.getElementById('omnisyn-status');
        const button = area ? area.querySelector('.omnisyn-print-estimate') : null;
        const token = area ? area.querySelector('.omnisyn-appbar-token') : null;
        const note = area ? area.querySelector('.omnisyn-print-status') : null;
        return {
            printButton: button !== null,
            printConfirm: button === null ? null : button.getAttribute('data-omnisyn-print-confirm') ?? '',
            patientToken: token === null ? null : token.textContent.replace(/^\s*patient token\s*/i, '').trim(),
            printNote: note === null ? null : note.textContent.replace(/\s+/g, ' ').trim(),
        };
    });
}

/**
 * Presses Check on the open fee sheet like trailing steps 69, 72 and 74 do and returns what the panel answered. With
 * shots the input picture (before the press) and the output picture (the answer) are taken for the step.
 */
async function pressTrailCheck(page, step, shots, lenient = false) {
    let sheet = await feeFrame(page);
    const toolbar = await readPageState(sheet);
    const lines = await readLines(sheet);
    if (shots) {
        await shot(page, step, 'input', true);
    }
    await sheet.click('.omnisyn-check-button');
    const answer = await waitStatus(page, () => feeFrame(page));
    if (answer === null) {
        throw new Error(`${step.id}: OmniSyn gave no answer to the check`);
    }
    await page.waitForTimeout(800);
    if (shots) {
        await shot(page, step, 'output', true);
    }
    sheet = await feeFrame(page);
    const panel = await readTrailPanel(sheet);
    const parsed = parsePanelText(answer);
    if (!lenient && (parsed.claimRef === null || parsed.total === undefined)) {
        throw new Error(`${step.id}: the panel shows no claim reference or no Bill (the panel layout changed?)`);
    }
    await pause(page, PAUSE_BETWEEN_CHECKS_MS);
    return { toolbar, lines, status: answer.status, errors: errorCodesIn(answer.fullText), ...parsed, ...panel };
}

/** The checked facts of a trail Check that the later steps compare with, without the page text. */
const checkedFacts = (checked) => ({
    claimRef: checked.claimRef,
    status: checked.status,
    total: checked.total,
    bill: checked.bill,
    patientToken: checked.patientToken,
    claimType: checked.toolbar.claimType,
    careSetting: checked.toolbar.careSetting,
    gross: checked.toolbar.gross,
    lines: checked.lines.map((line) => ({ type: line.type, code: line.code, description: line.description, fee: line.fee })),
});

/**
 * Listens to the print requests of the page. A request carries require_items when the browser asks first whether
 * the printout would list the items; the answer is kept as the JSON the module returned. Nothing is changed in the
 * traffic: the capture only reads it.
 */
function watchPrints(page) {
    const log = { exchanges: [], dialogs: [] };
    page.on('response', (response) => {
        const request = response.request();
        if (request.method() !== 'POST' || !new URL(response.url()).pathname.endsWith('/print.php')) {
            return;
        }
        const sent = (request.postDataBuffer() ?? Buffer.alloc(0)).toString('latin1');
        const entry = { requireItems: sent.includes('name="require_items"'), status: response.status(), body: null };
        log.exchanges.push(entry);
        response.json().then((body) => {
            entry.body = body;
        }).catch(() => {});
    });
    return log;
}

/** Waits until the print exchanges satisfy the predicate; returns the matching exchange or throws naming the step. */
async function waitExchange(page, log, stepId, description, predicate) {
    const end = Date.now() + 20000;
    while (Date.now() < end) {
        const hit = log.exchanges.find((entry) => entry.body !== null && predicate(entry));
        if (hit !== undefined) {
            return hit;
        }
        await page.waitForTimeout(250);
    }
    throw new Error(`${stepId}: no print answer ${description} within 20 s`);
}

/**
 * Renders the printout HTML of the module in a page of the same browser context and photographs it. The real printout
 * goes to a hidden frame and to the printer dialog, which a screenshot cannot show, so this is a re-render of the same
 * document (with its own stylesheet from the stack); the capture states that in the README. The secret guards run on it.
 */
async function photographPrintout(context, html, step, file) {
    const printPage = await context.newPage();
    try {
        await printPage.setViewportSize({ width: 900, height: 1200 });
        const url = `${baseUrl}${PRINTOUT_URL_PATH}`;
        await printPage.route(url, (route) => route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html }));
        await printPage.goto(url);
        await printPage.waitForLoadState('load');
        await printPage.waitForTimeout(600);
        const facts = await printPage.evaluate(() => {
            const text = (selector) => {
                const el = document.querySelector(selector);
                return el === null ? null : el.textContent.replace(/\s+/g, ' ').trim();
            };
            return {
                total: text('.omnisyn-est-total .omnisyn-est-money'),
                pay: text('.omnisyn-est-pay-amount'),
                items: [...document.querySelectorAll('.omnisyn-est-item')].map((row) => ({
                    description: row.children[0].textContent.replace(/\s+/g, ' ').trim(),
                    fee: row.children[1].textContent.replace(/\s+/g, ' ').trim(),
                })),
                payers: [...document.querySelectorAll('.omnisyn-est-payer, .omnisyn-est-you')].length,
                stylesheetLinked: document.querySelector('link[rel=stylesheet]') !== null,
                forLine: text('.omnisyn-est-for'),
                // The patient token box of the bill (the insurer finds the claim by it): label and value.
                token: text('.omnisyn-est-token code.omnisyn-est-token-value'),
                tokenLabel: text('.omnisyn-est-token .omnisyn-est-token-label'),
            };
        });
        const values = secrets();
        await maskAndAssertNoSecrets(printPage, values, step.id);
        await printPage.screenshot({ path: file, fullPage: true });
        checkPictureSize(file);
        const { forLine, ...rest } = facts;
        // The patient name is synthetic; only whether the printout carries a name is recorded, never the name itself.
        // The token is a pseudonym that OmniSyn already knows, and is recorded.
        return { ...rest, nameShown: forLine !== null && /Synthetic/.test(forLine) };
    } finally {
        await printPage.close();
    }
}

const moneyCents = (text) => (text === null ? null : centsOf(String(text).replace(/[^0-9.]/g, '')));

/** Opens a clerk session on a patient's visit and fee sheet (new sheet, lines cleared) and returns the page. */
async function openTrailSheet(context, patient, step, keepLines = false) {
    const page = await context.newPage();
    await login(page, null);
    await openPatient(page, patient, null);
    // A reopen (keepLines) is for a patient that has a visit today: that visit is opened from the Visit History list.
    // The New Encounter form is never touched then, so it cannot be submitted and create a second, empty visit.
    const encounterFrame = keepLines ? await openExistingEncounter(page) : await newEncounter(page, null);
    await openFeeSheet(page, encounterFrame, null, keepLines);
    return page;
}

/**
 * Opens the newest visit of the open patient from Patient > Visits > Visit History, without the New Encounter form.
 * The list is sorted by date, newest first, and a patient has one visit a day, so the first row is today's visit.
 * It fails when the list has no visit: a reopen must never create one.
 */
async function openExistingEncounter(page) {
    await dismissModals(page);
    const section = page.locator('.menuSection', { has: page.locator('.menuLabel:text-is("Patient")') });
    await section.locator('.menuLabel:text-is("Patient")').click();
    await section.locator('.menuLabel:text-is("Visits")').click();
    await section.locator('.menuLabel:text-is("Visit History")').click();
    const list = await frameBy(page, 'encounters.php');
    const rows = list.locator('tr.encrow');
    try {
        await rows.first().waitFor({ state: 'visible', timeout: 15000 });
    } catch (error) {
        if (error instanceof Error && /Timeout/i.test(error.message)) {
            throw new Error('the Visit History of the patient lists no visit: a reopen needs the visit that was saved, and it must not create a new one');
        }
        throw error;
    }
    // The row is visible before its click handler is bound, so a click can do nothing: click again when no visit
    // frame follows. The list frame is looked up again each time, in case it was replaced.
    const attempts = 3;
    for (let attempt = 1; attempt <= attempts; attempt += 1) {
        if (attempt > 1) {
            await page.waitForTimeout(1000);
        }
        const current = page.frames().find((f) => f.url().includes('encounters.php'));
        if (current) {
            await current.locator('tr.encrow').first().click();
        }
        const end = Date.now() + 6000;
        while (Date.now() < end) {
            const visit = page.frames().find((f) => f.url().includes('forms.php'));
            if (visit) {
                await visit.waitForLoadState('load').catch(() => {});
                return visit;
            }
            await page.waitForTimeout(300);
        }
    }
    throw new Error(`the visit row of the Visit History did not open the visit after ${attempts} clicks: a reopen must not create a new one`);
}

async function newTrailContext(browser) {
    const context = await browser.newContext({ viewport: VIEWPORT });
    // The printout is printed from a hidden frame with window.print(); the stub only keeps a headless browser from
    // waiting on a print dialog. The answer of the module is never touched.
    await context.addInitScript(() => {
        window.print = () => {};
    });
    return context;
}

// Steps 68 to 70: one page, SYN-P01, S01

async function runTrailDropdown(page, step) {
    const base = trailBase(step);
    const sheet = await feeFrame(page);
    const before = await readPageState(sheet);
    if (!before.select.present) {
        throw new Error(`${step.id}: a new fee sheet shows no Demo scenario dropdown (${DEMO_SELECT})`);
    }
    if (!before.select.optionIds.includes(base.id)) {
        throw new Error(`${step.id}: the dropdown of a new sheet does not list ${base.id}`);
    }
    if (before.lines.length !== 0) {
        throw new Error(`${step.id}: the sheet is not new, it already has ${before.lines.length} code line(s)`);
    }
    // The list is photographed expanded in place, like shot D2 of the dropdown pictures (a headless browser cannot
    // photograph the native pop-up).
    const rows = Math.min(before.select.optionIds.length + 1, OPEN_LIST_MAX_ROWS);
    await sheet.evaluate((size) => {
        document.getElementById('omnisyn-demo-scenario').size = size;
    }, rows);
    await page.waitForTimeout(400);
    await shot(page, step, 'input', true);
    await (await feeFrame(page)).evaluate(() => document.getElementById('omnisyn-demo-scenario').removeAttribute('size'));
    const result = await chooseScenario(page, base, null, { savedSheetOk: true });
    const after = await feeFrame(page);
    const lines = await readLines(after);
    const savedToolbar = await after.evaluate(() => document.getElementById('omnisyn-toolbar')?.getAttribute('data-saved') === '1');
    if (result.diffs.length > 0) {
        // The choice added the lines and reloaded the page, and the toolbar did not come back filled: the dropdown does not
        // fill after its own reload. That is a product question (plan R1), not something the capture papers over.
        throw new Error(`${step.id}: after the choice the page differs from scenario ${base.id} in ${result.diffs.join(', ')} (sheet ${savedToolbar ? 'saved, dropdown ' + (result.state.select.present ? 'present' : 'gone') : 'not saved'}); see risk R1 of the plan`);
    }
    await shot(page, step, 'output', true);
    return {
        patient: step.patient,
        dropdownPresentOnNewSheet: true,
        dropdownOptionIds: before.select.optionIds,
        dropdownOptionLabels: before.select.optionLabels,
        dropdownOptionCount: before.select.optionIds.length,
        filledBy: 'dropdown',
        dropdownOption: result.label,
        dropdownConfirmText: result.confirmText,
        dropdownReloaded: result.reloaded,
        dropdownFillMatches: result.diffs.length === 0,
        dropdownFillDiff: result.diffs,
        sheetSavedAfter: savedToolbar,
        dropdownPresentAfter: result.state.select.present,
        claimType: result.state.claimType,
        careSetting: result.state.careSetting,
        gross: result.state.gross,
        lines,
    };
}

async function runTrailCheck(page, step) {
    const base = trailBase(step);
    const checked = await pressTrailCheck(page, step, true);
    const want = base.expected.status;
    if (checked.status !== want) {
        problems.push(`${step.id}: expected ${want} (the status of ${base.id} in scenarios.json), observed ${checked.status}`);
    }
    if (!checked.printButton) {
        problems.push(`${step.id}: the result panel shows no "Print patient cost estimate" button`);
    }
    trail.check = checkedFacts(checked);
    trail.checkPageToolbar = checked.toolbar;
    log(`${step.id}: expected ${want}, observed ${checked.status}, claim reference found on the panel`);
    return {
        expectedStatus: want,
        observedStatus: checked.status,
        observedErrors: checked.errors,
        claimRef: checked.claimRef,
        total: checked.total,
        bill: checked.bill,
        patientToken: checked.patientToken,
        printButtonPresent: checked.printButton,
        matchesExpectation: checked.status === want,
        // What the Check actually sent: the claim type and care setting of the toolbar at the moment of the press.
        claimTypeSent: checked.toolbar.claimType,
        careSettingSent: checked.toolbar.careSetting,
        savedFeeCents: sumFeeCents(checked.lines),
        // Same fields as steps 68 and 71 (type, code, description, fee).
        lines: checked.lines.map((line) => ({ type: line.type, code: line.code, description: line.description, fee: line.fee })),
    };
}

/**
 * Presses Print on the open result panel and follows what the module answers. With expectConfirm the saved fee-sheet
 * lines do not add up to the Bill (nothing is saved yet), so the browser asks first: the confirm is accepted and
 * the printout has the total only. Without it no confirm box may appear and the printout lists the items. The
 * printout is photographed as the output picture of the step; the input picture is the panel with the button.
 */
async function pressPrint(page, context, step, facts, expectConfirm, options = {}) {
    const inputShot = options.inputShot !== false;
    const printoutFile = options.file ?? stepFile(step, 'output');
    const prints = watchPrints(page);
    const sheet = await feeFrame(page);
    const panel = await readTrailPanel(sheet);
    if (!panel.printButton) {
        throw new Error(`${step.id}: the result panel shows no Print button`);
    }
    if (expectConfirm && (panel.printConfirm === null || panel.printConfirm === '')) {
        throw new Error(`${step.id}: the Print button carries no confirm text`);
    }
    const lines = await readLines(sheet);
    const toolbarSaved = await sheet.evaluate(() => document.getElementById('omnisyn-toolbar')?.getAttribute('data-saved') === '1');
    if (inputShot) {
        await shot(page, step, 'input', true);
    }
    const dialogs = [];
    let accepted = null;
    let onDialog = null;
    if (expectConfirm) {
        accepted = acceptNextDialog(page, true);
        accepted.catch(() => {});
    } else {
        onDialog = (dialog) => {
            dialogs.push(dialog.message());
            dialog.dismiss().catch(() => {});
        };
        page.on('dialog', onDialog);
    }
    await sheet.click('.omnisyn-print-estimate');
    let dialog = null;
    if (expectConfirm) {
        dialog = await accepted;
    }
    const produced = await waitExchange(page, prints, step.id, 'with a printout', (entry) => typeof entry.body.html === 'string');
    // A confirm box, if the page asked for one, would open within a moment of the answer.
    await page.waitForTimeout(1500);
    if (onDialog !== null) {
        page.off('dialog', onDialog);
    }
    if (!expectConfirm && dialogs.length > 0) {
        throw new Error(`${step.id}: a confirm box appeared, so the saved lines do not add up to the total; this step expects the printout with items`);
    }
    if (expectConfirm && dialog.type !== 'confirm') {
        throw new Error(`${step.id}: the dialog after Print is a ${dialog.type}, not a confirm`);
    }
    const noteShown = (await readTrailPanel(await feeFrame(page))).printNote;
    const printout = await photographPrintout(context, produced.body.html, step, printoutFile);
    const itemCents = printout.items.map((item) => moneyCents(item.fee));
    const itemSum = itemCents.some((cents) => cents === null) ? null : itemCents.reduce((a, b) => a + b, 0);
    const totalCents = moneyCents(printout.total);
    const panelCents = centsOfNumber(facts.bill);
    const bad = (text) => problems.push(`${step.id}: ${text}`);
    if (totalCents !== panelCents) {
        bad('the total of the printout differs from the Bill of the panel');
    }
    if (expectConfirm) {
        if (dialog.message !== panel.printConfirm) {
            bad('the confirm text differs from the data-omnisyn-print-confirm text of the button');
        }
        if (produced.body.items_listed !== false || printout.items.length !== 0) {
            bad('the printout before saving lists items, it must show the total only');
        }
        if (noteShown === null || noteShown === '') {
            bad('the note under the Print button is empty after the printout without items');
        }
        if (toolbarSaved && options.savedSheet !== true) {
            bad('the sheet already counts as saved before Print, the step expects lines that are not stored yet');
        }
    } else {
        if (produced.body.items_listed !== true) {
            bad('print.php did not answer items_listed true');
        }
        if (printout.items.length === 0) {
            bad('the printout lists no item');
        }
        if (itemSum === null || itemSum !== totalCents) {
            bad('the item amounts of the printout do not add up to its total');
        }
    }
    trail.printsProduced = (trail.printsProduced ?? 0) + 1;
    trail.printedRefs = [...(trail.printedRefs ?? []), facts.claimRef];
    log(`${step.id}: confirm box ${expectConfirm ? 'shown' : 'not shown'}, ${printout.items.length} item row(s) printed, total equals the panel Bill: ${totalCents === panelCents}`);
    return {
        claimRef: facts.claimRef,
        confirmShown: expectConfirm,
        ...(expectConfirm ? {
            confirmType: dialog.type,
            confirmText: scrub(dialog.message),
            confirmTextEqualsButtonAttribute: dialog.message === panel.printConfirm,
        } : {}),
        sheetSavedBeforePrint: toolbarSaved,
        linesOnPageBeforePrint: lines.length,
        // The saved billing lines are not read from the database. The toolbar says whether the sheet counts as saved:
        // before Save it does not, so no line is stored yet (0).
        savedLineCount: toolbarSaved ? null : 0,
        printRequests: prints.exchanges.length,
        itemsListed: produced.body.items_listed === true,
        noteShown: noteShown === null ? null : scrub(noteShown),
        printoutTotal: printout.total,
        printoutPay: printout.pay,
        printoutItems: printout.items,
        printoutPayerRows: printout.payers,
        printoutNameShown: printout.nameShown,
        printoutToken: printout.token,
        printoutTokenLabel: printout.tokenLabel,
        printoutStylesheetLinked: printout.stylesheetLinked,
        itemSumCents: itemSum,
        printoutTotalCents: totalCents,
        // The key keeps its old name (the acceptance checks read it); the value is the Bill of the panel, in cents.
        panelTotalCents: panelCents,
        printoutPhotographedFrom: 'the html of the print.php answer, re-rendered in a page of the same browser context',
    };
}

const HTML_ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', nbsp: ' ', mdash: '\u2014', ndash: '\u2013' };

/** The text of a piece of html: tags dropped, the few entities of the panel decoded, white space collapsed. */
function textOfHtml(html) {
    return html
        .replace(/<[^>]*>/g, ' ')
        .replace(/&(?:#(\d+)|#x([0-9a-f]+)|([a-z]+));/gi, (all, dec, hex, name) => {
            if (dec !== undefined) {
                return String.fromCodePoint(Number(dec));
            }
            if (hex !== undefined) {
                return String.fromCodePoint(Number.parseInt(hex, 16));
            }
            return HTML_ENTITIES[name.toLowerCase()] ?? all;
        })
        .replace(/\s+/g, ' ')
        .trim();
}

/**
 * The elements of an html string that carry a class (a whole class token, not a part of one): a small tag scanner,
 * because the check answer comes as a string and this script has no DOM for it. Returns the tag name, the classes and
 * the inner html of each match; nested elements of the same tag name are balanced.
 */
function elementsByClass(rawHtml, className) {
    const found = [];
    // Comments first (a commented-out element is not on the page); a quoted attribute value may hold a literal ">".
    const html = rawHtml.replace(/<!--[\s\S]*?(?:-->|$)/g, '');
    const attrs = String.raw`(?:[^>"']|"[^"]*"|'[^']*')*`;
    const open = new RegExp(String.raw`<([a-zA-Z][a-zA-Z0-9]*)\b(${attrs})>`, 'g');
    let hit;
    while ((hit = open.exec(html)) !== null) {
        const classAttr = /\bclass\s*=\s*(?:"([^"]*)"|'([^']*)')/.exec(hit[2]);
        const classes = classAttr === null ? [] : (classAttr[1] ?? classAttr[2]).split(/\s+/).filter((c) => c !== '');
        if (!classes.includes(className) || hit[2].trimEnd().endsWith('/')) {
            continue;
        }
        const tag = hit[1].toLowerCase();
        const scan = new RegExp(String.raw`<(/?)${tag}\b${attrs}>`, 'gi');
        scan.lastIndex = open.lastIndex;
        let depth = 1;
        let inner = null;
        let step;
        while ((step = scan.exec(html)) !== null) {
            depth += step[1] === '/' ? -1 : (step[0].trimEnd().endsWith('/>') ? 0 : 1);
            if (depth === 0) {
                inner = html.slice(open.lastIndex, step.index);
                break;
            }
        }
        if (inner !== null) {
            found.push({ tag, classes, inner });
        }
    }
    return found;
}

/**
 * The figures of the panel markup of a check answer, read from the elements by class the way readStatus reads them
 * from the page (result_panel.html.twig): the Bill, the patient pays cell, the footer total, the claimable total, one
 * amount cell per payer row and the claim reference of the Refresh button. null = the element is not in the markup.
 */
function figuresOfHtml(html) {
    const textOf = (selectorClass, within = html) => {
        const first = elementsByClass(within, selectorClass)[0];
        return first === undefined ? null : textOfHtml(first.inner);
    };
    const rows = {};
    for (const row of elementsByClass(html, 'omnisyn-payer-row').filter((el) => el.tag === 'tr')) {
        for (const cell of elementsByClass(row.inner, 'omnisyn-amount').filter((el) => el.tag === 'td')) {
            const key = cell.classes.map((c) => /^omnisyn-amount--(.+)$/.exec(c)).find((m) => m !== null);
            if (key) {
                rows[key[1]] = textOfHtml(cell.inner);
            }
        }
    }
    const totalRow = elementsByClass(html, 'omnisyn-total-row')[0];
    const claimRef = /<[^>]*\bomnisyn-refresh-claim\b[^>]*>/.exec(html);
    return {
        rows,
        bill: textOf('omnisyn-bill'),
        patientPays: textOf('omnisyn-patient-pays'),
        totalAccounted: totalRow === undefined ? null : textOf('omnisyn-amount', totalRow.inner),
        claimable: textOf('omnisyn-claimable-value'),
        claimRef: claimRef === null ? null : (/\bdata-claim-ref="([^"]+)"/.exec(claimRef[0]) ?? [])[1] ?? null,
    };
}

/** The claim reference, status and figures of a check answer (the JSON of check.php), read from its html. */
function factsOfCheckAnswer(body) {
    const html = String(body.html ?? '');
    const status = (/data-omnisyn-status="([A-Z_]+)"/.exec(html) ?? [])[1] ?? null;
    const figures = figuresOfHtml(html);
    // A claim reference anywhere in the markup (the Refresh button carries it); the text fallbacks of panelFigures are
    // word-bounded and only reach a figure that has no element.
    figures.claimRef ??= (/\bdata-claim-ref="([^"]+)"/.exec(html) ?? [])[1] ?? null;
    return { ...parsePanelText({ fullText: textOfHtml(html), figures }), status };
}

/** Listens to the check requests of the page (a click on Check or the check that runs before a Save). */
function watchChecks(page) {
    const log = { exchanges: [] };
    page.on('response', (response) => {
        if (response.request().method() !== 'POST' || !new URL(response.url()).pathname.endsWith('/check.php')) {
            return;
        }
        const entry = { status: response.status(), body: null };
        log.exchanges.push(entry);
        response.json().then((body) => {
            entry.body = body;
        }).catch(() => {});
    });
    return log;
}

/**
 * Step 71, first part: Save the sheet of the dropdown. The module checks before it saves (the same content returns the same claim, so it adds none); when
 * the panel asks for a confirmation (an advisory) the capture ticks it and presses Continue and says so. Nothing
 * here cancels the submit: the lines become billing lines, so the sheet is a saved sheet afterwards.
 */
async function saveTrailSheet(page, step, withShot = true) {
    const checks = watchChecks(page);
    let sheet = await feeFrame(page);
    await selectProvider(sheet, config.demoProvider);
    await sheet.evaluate(() => {
        window.__walkthroughNav = true;
    });
    if (withShot) {
        await shot(page, step, 'input', true);
    }
    await sheet.click('button[name=bn_save]');
    const end = Date.now() + 60000;
    let continuePressed = false;
    while (Date.now() < end) {
        const frame = page.frames().find((f) => f.url().includes('fee_sheet'));
        const gone = frame === undefined;
        const marker = gone ? false : await frame.evaluate(() => window.__walkthroughNav === true).catch(() => null);
        if (gone || marker === false) {
            break;
        }
        const waiting = marker === null ? false : await frame.evaluate(() => {
            const box = document.querySelector('#omnisyn-status .omnisyn-confirm');
            const button = document.querySelector('#omnisyn-status .omnisyn-continue');
            return box !== null && button !== null && !button.hidden;
        }).catch(() => false);
        if (waiting && !continuePressed) {
            await frame.check('#omnisyn-status .omnisyn-confirm');
            await frame.click('#omnisyn-status .omnisyn-continue');
            continuePressed = true;
        }
        await page.waitForTimeout(400);
    }
    if (Date.now() >= end) {
        throw new Error(`${step.id}: the Save did not go through within 60 s (the check before Save may have blocked it)`);
    }
    await page.waitForTimeout(1500);
    const answered = checks.exchanges.filter((entry) => entry.body !== null && typeof entry.body.html === 'string');
    if (answered.length === 0) {
        throw new Error(`${step.id}: no check before Save was seen, so there is no claim reference for the Save`);
    }
    const saveCheck = factsOfCheckAnswer(answered.at(-1).body);
    if (saveCheck.claimRef === null) {
        throw new Error(`${step.id}: the check before Save shows no claim reference`);
    }
    return { saveCheck, continuePressed, checkRequests: checks.exchanges.length };
}

/**
 * Steps 68 to 71 on one page (the Save), then the visit is opened again in a new session for 71 (output) and 72.
 * Returns what the reopened sheet shows.
 */
async function readSavedToolbar(page) {
    const sheet = await feeFrame(page);
    const read = await sheet.evaluate(() => {
        const el = (id) => document.getElementById(id);
        const claimType = el('omnisyn-claim-type');
        const careSetting = el('omnisyn-care-setting');
        const gross = el('omnisyn-gross');
        return {
            toolbarPresent: el('omnisyn-toolbar') !== null,
            savedMarker: el('omnisyn-toolbar')?.getAttribute('data-saved') === '1',
            claimTypeValue: claimType === null ? null : claimType.value,
            claimTypeDisabled: claimType === null ? null : claimType.disabled,
            careSettingValue: careSetting === null ? null : careSetting.value,
            careSettingDisabled: careSetting === null ? null : careSetting.disabled,
            grossValue: gross === null ? null : gross.value,
            grossReadOnly: gross === null ? null : gross.readOnly,
            demoDropdownPresent: el('omnisyn-demo-scenario') !== null,
        };
    });
    return { read, lines: await readLines(sheet) };
}

async function runTrailSaveReopen(page, context, browser, step) {
    const facts = needTrail('check', step.id);
    const saved = await saveTrailSheet(page, step);
    await context.close();
    trail.saveCheck = { ...saved.saveCheck, patientToken: facts.patientToken };
    const second = await newTrailContext(browser);
    try {
        const reopened = await openTrailSheet(second, step.patient, step, true);
        const { read, lines } = await readSavedToolbar(reopened);
        if (!read.toolbarPresent) {
            throw new Error(`${step.id}: the reopened fee sheet shows no OmniSyn toolbar`);
        }
        const feeCents = sumFeeCents(lines);
        const same = (label, ok) => {
            if (!ok) {
                problems.push(`${step.id}: ${label}`);
            }
        };
        same('the lines are not saved (the sheet does not count as saved after reopening)', read.savedMarker === true);
        same('the claim type is not disabled', read.claimTypeDisabled === true);
        same('the care setting is not disabled', read.careSettingDisabled === true);
        same('the Gross field is not read only', read.grossReadOnly === true);
        same('the Demo scenario dropdown is still offered on the saved sheet', read.demoDropdownPresent === false);
        same('the claim type differs from the one the Check used', read.claimTypeValue === facts.claimType);
        same('the care setting differs from the one the Check used', read.careSettingValue === facts.careSetting);
        same('the Gross field differs from the sum of the saved fees', feeCents !== null && centsOf(read.grossValue) === feeCents);
        same('the check before Save answered another status than the Check of step 69', saved.saveCheck.status === facts.status);
        // OmniSyn answers the same content with the same claim: re-checking is idempotent, so no new claim is expected.
        same('the check before Save returned another claim reference than the Check of step 69 (the same content must return the same claim)', saved.saveCheck.claimRef === facts.claimRef);
        await shot(reopened, step, 'output', true);
        log(`${step.id}: saved, claim type, care setting and gross locked, dropdown ${read.demoDropdownPresent ? 'STILL present' : 'gone'}`);
        return {
            fields: {
                patient: step.patient,
                saveSubmitted: true,
                saveClaimRef: saved.saveCheck.claimRef,
                sameClaimAsStep69: saved.saveCheck.claimRef === facts.claimRef,
                saveCheckStatus: saved.saveCheck.status,
                saveCheckTotal: saved.saveCheck.total ?? null,
                saveCheckBill: saved.saveCheck.bill ?? null,
                saveCheckRequests: saved.checkRequests,
                continuePressed: saved.continuePressed,
                ...read,
                claimTypeOfCheck: facts.claimType,
                careSettingOfCheck: facts.careSetting,
                savedFeeCents: feeCents,
                lines,
            },
            page: reopened,
            context: second,
        };
    } catch (error) {
        await second.close();
        throw error;
    }
}

/** Step 72: on the saved sheet press Check again (the locked values are posted), then Print: no confirm box. */
async function runTrailCheckPrintSaved(page, context, step) {
    const first = needTrail('check', step.id);
    const saveCheck = needTrail('saveCheck', step.id);
    const checked = await pressTrailCheck(page, step, false);
    if (checked.status !== first.status) {
        problems.push(`${step.id}: the status ${checked.status} differs from the status ${first.status} of step 69`);
    }
    // The same fee-sheet content is the same claim for OmniSyn: the claim reference must equal that of step 69 and of the Save.
    if (checked.claimRef !== first.claimRef || checked.claimRef !== saveCheck.claimRef) {
        problems.push(`${step.id}: the claim reference differs from that of step 69 or of the Save (re-checking the same content must return the same claim)`);
    }
    if (checked.total !== first.total) {
        problems.push(`${step.id}: the Total differs from the Total of step 69`);
    }
    trail.second = checkedFacts(checked);
    const printed = await pressPrint(page, context, step, trail.second, false);
    return {
        ...printed,
        observedStatus: checked.status,
        observedErrors: checked.errors,
        total: checked.total,
        bill: checked.bill,
        patientToken: checked.patientToken,
        claimTypeUsed: checked.toolbar.claimType,
        careSettingUsed: checked.toolbar.careSetting,
        claimRefOfStep69: first.claimRef,
        saveClaimRef: saveCheck.claimRef,
        sameClaimAsStep69: checked.claimRef === first.claimRef,
        sameClaimAsSave: checked.claimRef === saveCheck.claimRef,
        savedLines: trail.second.lines,
    };
}

// Step 73: the OpenEMR audit log of the printouts

async function runTrailAuditLog(browser, step) {
    const printedRefs = needTrail('printedRefs', step.id);
    // Printouts per distinct claim reference: the same content is one claim, so its printouts share a reference.
    const expectedRefs = [...new Set(printedRefs)];
    const expectedCounts = Object.fromEntries(expectedRefs.map((ref) => [ref, printedRefs.filter((printed) => printed === ref).length]));
    const produced = needTrail('printsProduced', step.id);
    // The Names of Events list of the log viewer shows an event without its last dash part (the type), so the option of
    // the print event is its name minus that part; the viewer matches events that start with it.
    const filter = PRINT_EVENT.split('-').slice(0, -1).join('-');
    const context = await browser.newContext({ viewport: { width: VIEWPORT.width, height: 1000 } });
    const page = await context.newPage();
    try {
        await loginAdmin(page);
        await page.goto(`${baseUrl}${LOG_VIEW_PATH}`);
        await page.waitForSelector('#eventname', { timeout: 30000 });
        const options = await page.$$eval('#eventname option', (list) => list.map((o) => o.value));
        if (!options.includes(filter)) {
            throw new Error(`the Logs viewer lists no event "${filter}" (no printout was audited?); its events are ${options.filter((o) => o !== '').join(', ') || 'none'}`);
        }
        await page.selectOption('#eventname', filter);
        await shot(page, step, 'input');
        await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('a.btn-save')]);
        await page.waitForSelector('#eventname', { timeout: 30000 });
        const rows = await page.$$eval('table', (tables) => {
            const out = [];
            for (const table of tables) {
                const heads = [...table.querySelectorAll('thead th')].map((th) => th.textContent.replace(/\s+/g, ' ').trim());
                if (!heads.includes('Event') || !heads.includes('Comments')) {
                    continue;
                }
                for (const tr of [...table.querySelectorAll('tr')].filter((row) => row.querySelector('td') !== null)) {
                    const cells = [...tr.children].map((td) => td.textContent.replace(/\s+/g, ' ').trim());
                    if (cells.length === heads.length) {
                        out.push(Object.fromEntries(heads.map((head, i) => [head, cells[i]])));
                    }
                }
            }
            return out;
        });
        const mine = rows.filter((row) => (row.Event ?? '').startsWith(PRINT_EVENT)).map((row) => ({ event: row.Event, user: row.User, success: row.Success, comment: row.Comments }));
        const printRows = mine.filter((row) => row.event === PRINT_EVENT);
        const refusedRows = mine.filter((row) => row.event === PRINT_REFUSED_EVENT);
        const count = (ref) => printRows.filter((row) => row.comment === `claim_ref=${ref}`).length;
        const problemsHere = [];
        for (const ref of expectedRefs) {
            if (count(ref) !== expectedCounts[ref]) {
                problemsHere.push(`${count(ref)} audit row(s) for the printout of ${ref}, expected ${expectedCounts[ref]}`);
            }
        }
        if (printRows.length !== produced) {
            problemsHere.push(`${printRows.length} print audit row(s), ${produced} printout(s) were produced by this run`);
        }
        if (printRows.some((row) => !/^claim_ref=CLM-\d+$/.test(row.comment))) {
            problemsHere.push('a print audit row has a comment other than claim_ref=<claim reference>');
        }
        if (refusedRows.length > 0) {
            problemsHere.push(`${refusedRows.length} "${PRINT_REFUSED_EVENT}" row(s) exist`);
        }
        for (const text of problemsHere) {
            problems.push(`${step.id}: ${text}`);
        }
        await page.evaluate(() => {
            const row = [...document.querySelectorAll('tbody tr')].find((tr) => tr.textContent.includes('omnisyn-estimate'));
            if (row) {
                row.scrollIntoView({ block: 'center' });
            }
        });
        await page.waitForTimeout(500);
        await shot(page, step, 'output');
        log(`${step.id}: ${printRows.length} print audit row(s) for ${produced} printout(s), ${refusedRows.length} refused row(s)`);
        return {
            eventFilter: filter,
            printoutsProduced: produced,
            expectedClaimRefs: expectedRefs,
            expectedRowsPerClaim: expectedCounts,
            printRows,
            refusedRows: refusedRows.length,
            otherEventRows: mine.length - printRows.length - refusedRows.length,
            auditRowsMatch: problemsHere.length === 0,
        };
    } finally {
        await context.close();
    }
}

// Step 74: a held claim

async function runTrailHeld(browser, step) {
    const base = trailBase(step);
    const context = await newTrailContext(browser);
    try {
        const page = await openTrailSheet(context, step.patient, step);
        const filled = await chooseScenario(page, base, null, { savedSheetOk: true });
        if (filled.diffs.length > 0) {
            throw new Error(`${step.id}: after the choice the page differs from scenario ${base.id} in ${filled.diffs.join(', ')}; see risk R1 of the plan`);
        }
        const checked = await pressTrailCheck(page, step, true);
        const want = base.expected.status;
        if (checked.status !== want) {
            problems.push(`${step.id}: expected ${want} (the status of ${base.id} in scenarios.json), observed ${checked.status}`);
        }
        trail.held = { ...checkedFacts(checked), accidentRef: (base.extra ?? {}).accident_ref ?? null };
        log(`${step.id}: expected ${want}, observed ${checked.status}`);
        return {
            expectedStatus: want,
            observedStatus: checked.status,
            observedErrors: checked.errors,
            claimRef: checked.claimRef,
            total: checked.total,
            bill: checked.bill,
            patientToken: checked.patientToken,
            printButtonPresent: checked.printButton,
            matchesExpectation: checked.status === want,
            claimTypeSent: checked.toolbar.claimType,
            careSettingSent: checked.toolbar.careSetting,
            accidentRef: trail.held.accidentRef,
        };
    } finally {
        await context.close();
    }
}

/** Steps 68 to 74 on the OpenEMR side, then the OmniSyn records (75 to 78), read only. */
async function runGroupK(browser, kSteps) {
    const byId = Object.fromEntries(kSteps.map((s) => [s.id, s]));
    let current = byId['trail-dropdown'];
    let context = null;
    try {
        // 68 to 70 on one page: choose, Check, Print before anything is saved (the lines of the dropdown are not stored yet).
        context = await newTrailContext(browser);
        const page = await openTrailSheet(context, current.patient, null);
        record(current, await runTrailDropdown(page, current));
        current = byId['trail-check'];
        record(current, await runTrailCheck(page, current));
        current = byId['trail-print-before-save'];
        record(current, await pressPrint(page, context, current, needTrail('check', current.id), true));
        // 71: Save (check before save, then the stored lines), reopen the visit. 72: Check again and Print on the saved sheet.
        current = byId['trail-save-reopen'];
        const reopened = await runTrailSaveReopen(page, context, browser, current);
        context = reopened.context;
        record(current, reopened.fields);
        current = byId['trail-check-print-saved'];
        record(current, await runTrailCheckPrintSaved(reopened.page, context, current));
        await context.close();
        context = null;
        current = byId['trail-print-audit-log'];
        record(current, await runTrailAuditLog(browser, current));
        current = byId['trail-held-s34'];
        record(current, await runTrailHeld(browser, current));
        const site = await getWeb(browser);
        site.beginReadOnly();
        for (const id of ['omnisyn-claims-list', 'omnisyn-claim-detail-held', 'omnisyn-queue-held', 'omnisyn-audit-validations']) {
            current = byId[id];
            record(current, await runTrailRecordStep(site, current));
        }
    } catch (error) {
        error.stepId = current.id;
        throw error;
    } finally {
        if (context !== null) {
            await context.close().catch(() => {});
        }
    }
}

// Steps 75 to 78: where the same checks are recorded in OmniSyn (Screens 4, 6 and 3). Nothing is decided or submitted.

/**
 * The distinct claims of the trail. Checks of the same fee-sheet content (steps 69, 71 and 72) return the same claim
 * reference, so they are one claim and one audit row; each entry lists the steps whose checks it answers.
 */
const trailChecks = (stepId) => {
    const all = [
        { stepId: 'trail-check', facts: needTrail('check', stepId) },
        { stepId: 'trail-save-reopen', facts: needTrail('saveCheck', stepId) },
        { stepId: 'trail-check-print-saved', facts: needTrail('second', stepId) },
        { stepId: 'trail-held-s34', facts: needTrail('held', stepId) },
    ];
    const distinct = [];
    for (const entry of all) {
        const known = distinct.find((d) => d.facts.claimRef === entry.facts.claimRef);
        if (known === undefined) {
            distinct.push({ ...entry, fromSteps: [entry.stepId] });
        } else {
            known.fromSteps.push(entry.stepId);
        }
    }
    return distinct;
};

/** Equal as numbers; "not assessed" is null on both sides, never 0. */
const sameNumber = (a, b) => a === b;

async function runClaimsListStep(site, step) {
    const checks = trailChecks(step.id);
    trail.elogBefore = await site.elogFigures();
    await site.openClaims();
    await site.page.evaluate(() => window.scrollTo(0, 0));
    await site.shot(stepFile(step, 'input'), step.id);
    await site.filterClaims('Source', 'OPENEMR');
    const listed = site.latestClaims();
    const claims = [];
    for (const { stepId, fromSteps, facts } of checks) {
        const hit = listed.find((claim) => claim.claim_ref === facts.claimRef);
        if (hit === undefined) {
            throw new Error(`${step.id}: the claim ${facts.claimRef} of step ${stepId} is not on the page of the claim queue filtered by Source OPENEMR (${listed.length} row(s) shown)`);
        }
        const settlement = hit.settlement ?? {};
        const checkedAgainst = {
            member: facts.patientToken === null || hit.patient_token === facts.patientToken,
            status: hit.status === facts.status,
            total: sameNumber(settlement.total ?? null, facts.total ?? null),
            knownTotal: sameNumber(settlement.known_total_sgd ?? null, facts.bill ?? null),
            source: hit.source === 'OPENEMR',
        };
        for (const [key, ok] of Object.entries(checkedAgainst)) {
            if (!ok) {
                problems.push(`${step.id}: the claim ${facts.claimRef} on Screen 4 differs from the panel in ${key}`);
            }
        }
        claims.push({
            fromStep: stepId,
            fromSteps,
            claimRef: facts.claimRef,
            member: hit.patient_token,
            claimType: hit.claim_type,
            status: hit.status,
            source: hit.source,
            claimableTotal: settlement.total ?? null,
            knownTotal: settlement.known_total_sgd ?? null,
            panelStatus: facts.status,
            panelTotal: facts.total,
            panelBill: facts.bill,
            matchesPanel: Object.values(checkedAgainst).every(Boolean),
        });
    }
    // The OmniSyn database has no history: the list filtered by Source OPENEMR holds the claims of this trail and no other row.
    if (listed.length !== claims.length) {
        problems.push(`${step.id}: the claim queue filtered by Source OPENEMR shows ${listed.length} row(s), the trail has ${claims.length} distinct claim(s); on a database with no demo history no other claim is listed`);
    }
    await site.scrollTo('.dt');
    await site.shot(stepFile(step, 'output'), step.id);
    log(`${step.id}: ${claims.length} trail claims found on Screen 4, all matching the panel: ${claims.every((claim) => claim.matchesPanel)}`);
    return { claims, rowsOnPage: listed.length, elogBefore: trail.elogBefore };
}

async function runClaimDetailStep(site, step) {
    const held = needTrail('held', step.id);
    const detail = await site.openClaim(held.claimRef);
    await site.page.evaluate(() => window.scrollTo(0, 0));
    await site.shot(stepFile(step, 'input'), step.id);
    const owed = site.page.locator('ul[aria-label="Open decisions"]');
    if ((await owed.count()) > 0) {
        await site.scrollTo('ul[aria-label="Open decisions"]');
    } else {
        await site.scrollTo('#s4-claim-h');
    }
    await site.shot(stepFile(step, 'output'), step.id);
    const tasks = (detail.tasks ?? []).map((task) => ({ taskRef: task.task_ref, taskType: task.task_type, state: task.state }));
    const confirm = tasks.filter((task) => task.taskType === 'CONFIRM_ACCIDENT' && task.state === 'PENDING');
    if (confirm.length === 0) {
        problems.push(`${step.id}: the claim ${held.claimRef} has no pending CONFIRM_ACCIDENT task`);
    }
    // On a database with no demo history the Check of step 74 created the only pending CONFIRM_ACCIDENT task of the claim (no other
    // source writes tasks). It is still picked as the newest by reference (HITL-<date>-<sequence>, fixed width, creation order).
    if (confirm.length > 1) {
        problems.push(`${step.id}: the claim ${held.claimRef} has ${confirm.length} pending CONFIRM_ACCIDENT tasks, expected exactly one (the one the Check of step 74 created)`);
    }
    const created = [...confirm].sort((a, b) => (a.taskRef < b.taskRef ? 1 : a.taskRef > b.taskRef ? -1 : 0))[0] ?? null;
    if (created === null) {
        throw new Error(`${step.id}: no task created by the check of step 74 can be selected`);
    }
    trail.heldTask = created;
    const accidentRef = detail.accident === null || detail.accident === undefined ? null : detail.accident.accident_ref;
    if (held.accidentRef !== null && accidentRef !== held.accidentRef) {
        problems.push(`${step.id}: the accident of the claim is not the accident reference of scenario ${step.scenario}`);
    }
    const listedOnPage = await owed.count() > 0 ? (await owed.innerText()).includes(created.taskRef) : false;
    trail.heldTasks = tasks;
    log(`${step.id}: ${tasks.length} task(s) on the claim, ${confirm.length} pending CONFIRM_ACCIDENT`);
    return {
        claimRef: held.claimRef,
        claimStatus: detail.response === undefined ? null : detail.response.status ?? null,
        source: detail.source,
        accidentRef,
        accidentStatus: detail.accident === null || detail.accident === undefined ? null : detail.accident.status,
        tasks,
        createdTask: created,
        olderPendingTasks: confirm.filter((task) => task.taskRef !== created.taskRef),
        taskListedOnPage: listedOnPage,
        decisionRecorded: detail.adjudication !== null && detail.adjudication !== undefined,
    };
}

async function runQueueHeldStep(site, step) {
    const held = needTrail('held', step.id);
    if (held.accidentRef === null) {
        throw new Error(`${step.id}: scenario ${step.scenario} carries no accident reference`);
    }
    await site.openQueue();
    const createdTask = needTrail('heldTask', step.id);
    const found = await site.findTask(held.accidentRef, 30000, createdTask.taskRef);
    if (found === null) {
        throw new Error(`the task ${createdTask.taskRef} created by the check of step 74 is not in the pending queue for the accident ${held.accidentRef}`);
    }
    await site.page.evaluate(() => window.scrollTo(0, 0));
    await site.shot(stepFile(step, 'input'), step.id);
    // Selecting a task only shows its evidence. The decision form is never touched.
    await site.selectTask(found.taskRef);
    await site.shot(stepFile(step, 'output'), step.id);
    const claimTasks = needTrail('heldTasks', step.id);
    const sameTask = claimTasks.some((task) => task.taskRef === found.taskRef);
    if (!sameTask) {
        problems.push(`${step.id}: the task found in the queue is not a task of the held claim on Screen 4`);
    }
    const pending = site.queueSnapshots.at(-1) ?? [];
    const patients = [...new Set(trailChecks(step.id).map(({ facts }) => facts.patientToken).filter((token) => token !== null))];
    // Only the held claim's patient has a pending task from group K's pair: the Check of step 74. The other trail patients have none.
    for (const token of patients) {
        const wanted = token === found.patient ? 1 : 0;
        const have = pending.filter((task) => task.patient_token === token).length;
        if (have !== wanted) {
            problems.push(`${step.id}: ${have} pending task(s) for ${token} in the queue, expected ${wanted} (no demo history: only the task of the held claim is pending)`);
        }
    }
    log(`${step.id}: task ${found.taskType} of the held claim found, decisions sent so far ${site.decisionsSince()}`);
    return {
        accidentRef: held.accidentRef,
        taskRef: found.taskRef,
        taskType: found.taskType,
        patient: found.patient,
        accidentStatus: found.accidentStatus,
        sameTaskAsScreen4: sameTask,
        pendingTasksByPatient: Object.fromEntries(patients.map((token) => [token, pending.filter((task) => task.patient_token === token).length])),
        decisionsPosted: site.decisionsSince(),
    };
}

async function runAuditValidationsStep(site, step) {
    const checks = trailChecks(step.id);
    await site.openAudit();
    await site.page.evaluate(() => window.scrollTo(0, 0));
    await site.shot(stepFile(step, 'input'), step.id);
    await site.filterAudit('Action', 'VALIDATED');
    const rows = site.latestAuditRows();
    const found = [];
    const usedRows = new Set();
    for (const { stepId, fromSteps, facts } of checks) {
        // One row per distinct claim: checks of the same content are one claim and one audit row, whatever their number.
        const matching = rows.filter((row) => !usedRows.has(row.audit_id) && row.action === 'VALIDATED' && row.patient_token === facts.patientToken
            && row.validated !== null && row.validated.status === facts.status
            && sameNumber(row.settlement === null ? null : row.settlement.total, facts.total ?? null));
        const hit = matching[0];
        if (matching.length > 1) {
            problems.push(`${step.id}: ${matching.length} VALIDATED rows match the claim of step ${stepId}, expected one (checks of the same content are one audit row)`);
        }
        if (hit !== undefined) {
            usedRows.add(hit.audit_id);
        }
        if (hit === undefined) {
            problems.push(`${step.id}: no VALIDATED row of the audit trail matches the claim of step ${stepId} (patient, status and total of the panel)`);
        }
        found.push({
            fromStep: stepId,
            fromSteps,
            claimRef: facts.claimRef,
            checksOfThisClaim: fromSteps.length,
            matchingRows: matching.length,
            found: hit !== undefined,
            patient: facts.patientToken,
            action: hit === undefined ? null : hit.action,
            validationResult: hit === undefined ? null : hit.validated.status,
            split: hit === undefined || hit.settlement === null ? null : hit.settlement.total,
            // The integration id is part of the "via" value and stays out of the record: only whether the row came through an integration.
            viaIntegration: hit === undefined ? null : typeof hit.via === 'string' && hit.via.startsWith('integration:'),
            actorUser: hit === undefined || typeof hit.actor_user !== 'string' ? null : scrub(hit.actor_user),
            actorRole: hit === undefined || typeof hit.actor_role !== 'string' ? null : scrub(hit.actor_role),
            auditRef: hit === undefined ? null : hit.audit_ref,
        });
    }
    await site.scrollTo('[role=region][aria-label="audit log table"]');
    await site.shot(stepFile(step, 'output'), step.id);
    const chain = await site.maskedText('#s3-chain-h', 120);
    const access = site.latestAccessLog();
    const refs = checks.map(({ facts }) => facts.claimRef);
    const accessLog = access === null
        ? { listed: false, rowsRead: 0, rowsNamingTrailClaims: 0 }
        : { listed: true, rowsRead: access.length, rowsNamingTrailClaims: access.filter((row) => refs.some((ref) => String(row.resource).includes(ref))).length };
    const elogAfter = await site.elogFigures();
    const elogBefore = needTrail('elogBefore', step.id);
    const decisionsPosted = site.decisionsSince();
    if (decisionsPosted !== 0) {
        problems.push(`${step.id}: ${decisionsPosted} decision request(s) were sent by group K, which must be read only`);
    }
    if (site.writesSince().length !== 0) {
        problems.push(`${step.id}: group K must be read only but the page sent ${site.writesSince().join(', ')}`);
    }
    if (elogBefore.pendingRequests !== elogAfter.pendingRequests || elogBefore.episodeRows !== elogAfter.episodeRows) {
        problems.push(`${step.id}: the e-LOG desk changed during group K`);
    }
    log(`${step.id}: ${found.filter((row) => row.found).length} of ${found.length} validation rows found, chain "${chain}", decisions posted ${decisionsPosted}`);
    return {
        chain,
        validations: found,
        accessLog,
        elogBefore,
        elogAfter,
        elogUnchanged: elogBefore.pendingRequests === elogAfter.pendingRequests && elogBefore.episodeRows === elogAfter.episodeRows,
        decisionsPosted,
        otherWrites: site.writesSince().length,
    };
}

async function runTrailRecordStep(site, step) {
    if (step.id === 'omnisyn-claims-list') {
        return runClaimsListStep(site, step);
    }
    if (step.id === 'omnisyn-claim-detail-held') {
        return runClaimDetailStep(site, step);
    }
    if (step.id === 'omnisyn-queue-held') {
        return runQueueHeldStep(site, step);
    }
    return runAuditValidationsStep(site, step);
}

// ---- Group L: the insurer in OmniSyn (steps 79 and later) ----
//
// Story: the patient takes the printed bill and the ID to the insurer; the bill shows the patient token; the insurer looks
// the claim up on Screen 4 by that token. Most claims are a visual check; where a person is needed the insurer decides on
// the claim. A claim decision is audit only in OmniSyn (one sealed ADJUDICATION_<decision> audit row): it changes neither
// the stored claim, nor the accident, nor a task, so the capture asserts that too. The functions here are separate from
// the read only functions of group K, which never use the decision form.

/** A figure of a claim or a panel as a number, null staying null (a "not assessed" amount is never 0). */
const figure = (value) => (value === null || value === undefined ? null : Number(value));

/**
 * What the claim JSON says about the lifecycle: the state, what the signed-in user may do next (by action) and the recorded
 * events. Throws when the answer carries no lifecycle block (an OmniSyn without the claim lifecycle).
 */
function lifecycleOf(detail, claimRef) {
    const life = detail?.lifecycle;
    if (life === undefined || life === null || typeof life.state !== 'string' || !Array.isArray(life.events) || !Array.isArray(life.allowed_next)) {
        throw new Error(`the claim ${claimRef} carries no lifecycle block: this OmniSyn has no claim lifecycle (nothing was posted)`);
    }
    return {
        state: life.state,
        allowed: Object.fromEntries(life.allowed_next.map((entry) => [entry.action, { enabled: entry.enabled === true, reason: typeof entry.reason === 'string' ? scrub(entry.reason) : null }])),
        events: life.events.map((event) => ({ type: event.event_type, actor: scrub(String(event.actor_user)), role: event.actor_role, stateAfter: event.state_after, auditRef: event.audit_ref })),
        firstDecision: life.first_decision ?? null,
        instruction: life.instruction ?? null,
    };
}

/** The event types a claim must carry at the end of its step, from the row's expectation and whether a second approval was given. */
function expectedEventTypes(life, hasDecision, secondDone) {
    if (life.finalise !== true) {
        return [];
    }
    const types = ['FINALISED', 'PROPOSED'];
    if (life.route === 'STRAIGHT_THROUGH') {
        return [...types, 'SETTLEMENT_INSTRUCTED'];
    }
    if (!hasDecision) {
        return types;
    }
    types.push('FIRST_DECISION');
    if (secondDone) {
        types.push('SECOND_APPROVAL');
    }
    if (life.endState === 'SETTLEMENT_INSTRUCTED') {
        types.push('SETTLEMENT_INSTRUCTED');
    }
    return types;
}

/**
 * Before anything is posted: every claimview row has a usable record of its fee step (written by the groups before L on
 * this pair), with the token the insurer reads (from the printout where the step has one, else from the panel), and no two
 * rows that post something resolve to the same claim, because a claim is finalised once and takes one first decision.
 */
function planInsurerView(views) {
    const recorded = new Map(readObserved(VERSION).map((record) => [record.id, record]));
    const plan = [];
    for (const view of views) {
        const fee = steps.find((candidate) => candidate.id === view.scenario);
        const rec = recorded.get(fee.id);
        if (rec === undefined || rec.failed === true) {
            throw new Error(`${view.id}: the fee step ${fee.id} has no usable record in observed.json (run the groups before L, H J A B I C D E G, on this pair first)`);
        }
        const absent = ['claimRef', 'patientToken', 'panelBill', 'panelTotal', 'observedStatus'].filter((key) => !(key in rec));
        if (absent.length > 0) {
            throw new Error(`${view.id}: the record of ${fee.id} lacks ${absent.join(', ')}: it was captured by an older capture.mjs; recapture the groups before L`);
        }
        if (typeof rec.patientToken !== 'string' || rec.patientToken === '') {
            throw new Error(`${view.id}: the record of ${fee.id} holds no patient token of the panel`);
        }
        const printed = typeof rec.printoutShot === 'string';
        if (printed && (rec.tokenOnPrintout !== true || typeof rec.printoutToken !== 'string' || rec.printoutToken === '')) {
            throw new Error(`${view.id}: ${fee.id} has a printout picture but its record holds no token read from the bill (tokenOnPrintout ${rec.tokenOnPrintout})`);
        }
        if (!printed && (rec.tokenOnPrintout !== null || rec.tokenSource !== 'panel' || typeof rec.printoutSkipReason !== 'string' || rec.printoutSkipReason === '')) {
            throw new Error(`${view.id}: ${fee.id} has no printout, so its record must say tokenOnPrintout null, tokenSource panel and why there is no printout`);
        }
        const token = printed ? rec.printoutToken : rec.patientToken;
        if (token !== rec.patientToken) {
            throw new Error(`${view.id}: the token read from the bill of ${fee.id} differs from the patient token of its panel`);
        }
        plan.push({ view, fee, rec, token, tokenSource: printed ? 'printout' : 'panel', life: fee.lifecycle, decision: fee.claimDecision ?? null, second: fee.secondApproval ?? null });
    }
    const byClaim = new Map();
    for (const item of plan.filter((entry) => entry.life.finalise === true && typeof entry.rec.claimRef === 'string')) {
        const prior = byClaim.get(item.rec.claimRef);
        if (prior !== undefined) {
            throw new Error(`${item.view.id}: the rows of ${prior} and ${item.fee.id} resolve to the same claim ${item.rec.claimRef}; a claim is finalised and decided once, so the plan is wrong (nothing was posted)`);
        }
        byClaim.set(item.rec.claimRef, item.fee.id);
    }
    return plan;
}

/**
 * Before the first write (GET only): every claim of the plan is still CHECKED, carries no decision, and the finaliser may
 * finalise it exactly when its row says so. A mismatch stops the run and posts nothing. A row whose panel showed no claim
 * reference is checked in its own step, before its own first write (the reference is found in the list there).
 */
async function preflightLifecycle(sites, plan) {
    const wrong = [];
    let checked = 0;
    for (const item of plan) {
        const claimRef = item.rec.claimRef;
        if (typeof claimRef !== 'string') {
            continue;
        }
        const detail = await sites.clerk.readClaimRecord(claimRef);
        const life = lifecycleOf(detail, claimRef);
        checked += 1;
        if (life.state !== 'CHECKED') {
            wrong.push(`${item.fee.id} (${claimRef}) is ${life.state}, not CHECKED (a second run of group L needs a fresh pair)`);
        }
        if (detail.adjudication !== null && detail.adjudication !== undefined) {
            wrong.push(`${item.fee.id} (${claimRef}) already carries a decision (${detail.adjudication.decision})`);
        }
        const finalise = life.allowed.FINALISE;
        if (finalise === undefined) {
            wrong.push(`${item.fee.id} (${claimRef}): the claim lists no FINALISE action`);
        } else if (finalise.enabled !== item.life.finalise) {
            wrong.push(`${item.fee.id} (${claimRef}): finalise is ${finalise.enabled ? 'allowed' : `refused (${finalise.reason})`}, scenarios.json expects ${item.life.finalise ? 'allowed' : 'refused'}`);
        }
    }
    if (wrong.length > 0) {
        throw new Error(`the lifecycle of the claims differs from scenarios.json, nothing was posted: ${wrong.join('; ')}`);
    }
    log(`pre-flight: ${checked} claim(s) are CHECKED with no decision and the finalise rule of scenarios.json holds for each (nothing posted)`);
}

/**
 * The input picture of a claim step: the claim queue with the search box and the claim's own row, which is outlined. The row
 * can lie below the first screen (a patient has many claims), so the window is grown to take it in, up to 1600 px; beyond that
 * the picture is taken with the row scrolled into view instead (the search box is then above the picture). Returns which of
 * the two framings was used.
 */
async function shotClaimRow(site, claimRef, file, stepId) {
    const link = site.page.locator(`a[href="/claims/${encodeURIComponent(claimRef)}"]`).first();
    if ((await link.count()) === 0) {
        throw new Error(`${stepId}: the row of ${claimRef} has no link on the page (the list changed?)`);
    }
    await link.evaluate((anchor) => {
        const row = anchor.closest('tr');
        if (row) {
            row.style.outline = '3px solid #0a7a8c';
        }
    });
    await site.page.evaluate(() => window.scrollTo(0, 0));
    const box = await link.boundingBox();
    const bottom = box === null ? 0 : box.y + box.height + 50;
    let framing = 'top of the list';
    if (bottom > VIEWPORT.height && bottom <= 1600) {
        await site.page.setViewportSize({ width: VIEWPORT.width, height: Math.ceil(bottom) });
        await site.page.waitForTimeout(400);
        framing = 'window grown to the row';
    } else if (bottom > 1600) {
        await link.scrollIntoViewIfNeeded();
        await site.page.evaluate(() => window.scrollBy(0, 200));
        framing = 'row scrolled into view';
    }
    try {
        await site.shot(file, stepId);
    } finally {
        await site.page.setViewportSize(VIEWPORT);
    }
    return framing;
}

/**
 * One claimview step, following OmniSyn's claim lifecycle. Input picture: the Claims list (Screen 4) with the Source filter
 * OPENEMR and the search box holding the token read from the bill, the row of the claim outlined. Then, as the product works:
 * the clinic finalises the claim (the finaliser's session, by the request the product sends after an in-page check: the claim page has no finalise control),
 * OmniSyn proposes and routes it, only a REFERRED claim gets a first decision in the web app (the first decider's session)
 * and a second approval by another user where OmniSyn asks for one. A claim that cannot be finalised (BLOCKED, UNPRICED) gets
 * nothing. Output picture: the claim page in its final state, framed on the "Lifecycle" card. The route and every state are
 * asserted against scenarios.json; a mismatch is a PROBLEM and posts no later action on that claim. The claim is picked among
 * the rows by its claim reference.
 */
async function runClaimViewStep(sites, item, decidedClaims) {
    const { view, fee, rec, token, tokenSource, life, decision, second } = item;
    const site = sites.first;
    const started = Date.now();
    const bad = (text) => problems.push(`${view.id}: ${text}`);
    for (const each of [sites.first, sites.clerk, sites.second]) {
        each.beginReadOnly();
    }
    // The screen shows 10 rows a page by default; the largest page (100 rows) keeps a patient's claims on one page.
    await site.openClaims(100);
    await site.filterClaims('Source', 'OPENEMR');
    await site.searchClaim(token);
    let listed = site.latestClaims();
    const panelType = fee.panel?.claimType ?? null;
    let claimRef = rec.claimRef;
    let claimRefSource = rec.claimRefSource ?? null;
    if (claimRef === null) {
        // The panel named no claim reference: the only claim of this token with the type, status and Bill of the panel.
        const candidates = listed.filter((claim) => claim.patient_token === token && claim.claim_type === panelType && claim.status === rec.observedStatus && figure(claim.settlement?.known_total_sgd) === figure(rec.panelBill));
        if (candidates.length !== 1) {
            throw new Error(`${view.id}: the panel of ${fee.id} showed no claim reference and ${candidates.length} row(s) of the list match its token, type, status and Bill, so the claim cannot be told apart (nothing was posted)`);
        }
        claimRef = candidates[0].claim_ref;
        claimRefSource = 'list';
        mergeRecords(VERSION, [{ id: fee.id, claimRef, claimRefSource }], true);
        log(`${view.id}: the panel showed no claim reference; the claim ${claimRef} was found in the list by token, type, status and Bill`);
    }
    let hit = listed.find((claim) => claim.claim_ref === claimRef);
    let narrowedByType = false;
    if (hit === undefined && panelType !== null) {
        // The list shows one page (100 rows, newest first). A patient with more claims: narrow by the claim type.
        await site.filterClaims('Type', panelType);
        narrowedByType = true;
        listed = site.latestClaims();
        hit = listed.find((claim) => claim.claim_ref === claimRef);
    }
    if (hit === undefined) {
        throw new Error(`${view.id}: the claim ${claimRef} of ${fee.id} is not on the page of the claim queue searched for ${token}${narrowedByType ? ` and narrowed to the type ${panelType}` : ''} (${listed.length} row(s) shown, total ${site.claimsSnapshots.at(-1)?.total ?? 'unknown'}); nothing was posted`);
    }
    const rowPosition = listed.indexOf(hit) + 1;
    const framing = await shotClaimRow(site, claimRef, stepFile(view, 'input'), view.id);

    // The page of the claim, before anything is posted: it must still be CHECKED, and the finaliser's rule must be the row's.
    const before = await site.openClaim(claimRef);
    if (before.adjudication !== null && before.adjudication !== undefined) {
        throw new Error(`${view.id}: the claim ${claimRef} already carries a decision (${before.adjudication.decision}); the walkthrough gives one decision per claim and posted nothing (a second run of group L needs a fresh pair)`);
    }
    const lifeBefore = lifecycleOf(before, claimRef);
    if (lifeBefore.state !== 'CHECKED') {
        throw new Error(`${view.id}: the claim ${claimRef} is ${lifeBefore.state}, not CHECKED: a second run of group L needs a fresh pair (nothing was posted)`);
    }
    const clerkView = lifecycleOf(await sites.clerk.readClaimRecord(claimRef), claimRef);
    const finaliseOffer = clerkView.allowed.FINALISE ?? { enabled: false, reason: null };
    if (finaliseOffer.enabled !== life.finalise) {
        throw new Error(`${view.id}: finalise of ${claimRef} is ${finaliseOffer.enabled ? 'allowed' : `refused (${finaliseOffer.reason})`} for ${finaliserUser}, scenarios.json expects ${life.finalise ? 'allowed' : 'refused'} (nothing was posted)`);
    }
    const settlement = hit.settlement ?? {};
    const pageSettlement = before.response?.settlement ?? {};
    const statusBefore = before.response?.status ?? null;
    // Known total: the Bill of the panel. An answer with no Bill (UNPRICED shows "Not assessed") has only the known part of the
    // settlement: Screen 4 then holds the sum of the known amounts of the panel's payer rows (and no claimable total, which the
    // claimable comparison below keeps), never a total the panel does not show.
    const knownRows = rec.panelRows ?? (rec.observedAmounts === null || rec.observedAmounts === undefined ? null : { corporate: rec.observedAmounts.corporate, cash: rec.observedAmounts.cash });
    if (rec.panelBill === null && knownRows === null) {
        throw new Error(`${view.id}: the panel of ${fee.id} showed no Bill and its record holds no payer rows to compare the Known total with (nothing was posted)`);
    }
    const wantKnown = rec.panelBill !== null ? figure(rec.panelBill) : Object.values(knownRows).filter((value) => typeof value === 'number').reduce((sum, value) => sum + value, 0);
    const matches = {
        member: hit.patient_token === token && before.patient_token === token,
        status: hit.status === rec.observedStatus && statusBefore === rec.observedStatus,
        claimType: hit.claim_type === panelType && before.claim_type === panelType,
        source: hit.source === 'OPENEMR' && before.source === 'OPENEMR',
        claimableTotal: figure(settlement.total) === figure(rec.panelTotal) && figure(pageSettlement.total) === figure(rec.panelTotal),
        knownTotal: figure(settlement.known_total_sgd) === wantKnown && figure(pageSettlement.known_total_sgd) === wantKnown,
    };
    const mismatches = Object.entries(matches).filter(([, ok]) => !ok).map(([key]) => key);
    for (const key of mismatches) {
        bad(`the claim ${claimRef} on Screen 4 differs from the panel of ${fee.id} in ${key} (Known total expected ${wantKnown}, the panel Bill is ${rec.panelBill ?? 'not assessed'})`);
    }
    if (mismatches.length > 0 && life.finalise) {
        throw new Error(`${view.id}: the claim ${claimRef} differs from the panel of ${fee.id} in ${mismatches.join(', ')}, so nothing was finalised or decided`);
    }
    const accidentBefore = before.accident?.status ?? null;
    const fields = {
        patient: fee.patient,
        searchedBy: token,
        tokenSource,
        tokenOnPrintout: rec.tokenOnPrintout ?? null,
        claimRef,
        claimRefSource,
        rowPosition,
        inputFraming: framing,
        rowsOnPage: listed.length,
        listTotal: site.claimsSnapshots.at(-1)?.total ?? null,
        narrowedByType,
        memberToken: before.patient_token,
        source: before.source,
        claimType: before.claim_type,
        expectedStatus: fee.expected.status,
        panelStatus: rec.observedStatus,
        statusStored: statusBefore,
        claimableTotal: pageSettlement.total ?? null,
        knownTotal: pageSettlement.known_total_sgd ?? null,
        expectedKnownTotal: wantKnown,
        panelTotal: rec.panelTotal,
        panelBill: rec.panelBill,
        matchesPanel: mismatches.length === 0,
        mismatches,
        adjudicationBefore: null,
        accidentStatusBefore: accidentBefore,
        statusBefore,
        lifecycleBefore: { state: lifeBefore.state, finaliseAllowed: finaliseOffer.enabled, finaliseReason: finaliseOffer.reason },
        expectedLifecycle: { finalise: life.finalise, route: life.route, endState: life.endState, secondApprovalExpected: life.secondApprovalExpected ?? null },
    };

    // 1. Finalise: the clinic's step. Not offered for a BLOCKED or UNPRICED check, so nothing is posted for those.
    let finalisesPosted = 0;
    let routeOk = true;
    let finalise = null;
    if (life.finalise) {
        finalisesPosted = 1;
        const answer = await sites.clerk.finaliseClaimByApi(claimRef);
        if (answer.status !== 200 || answer.body === null || typeof answer.body.audit_ref !== 'string' || answer.body.audit_ref === '') {
            throw new Error(`${view.id}: OmniSyn refused or did not answer the finalise of ${claimRef} for ${finaliserUser} (HTTP ${answer.status}${typeof answer.body?.code === 'string' ? `, ${answer.body.code}` : ''})`);
        }
        const body = answer.body;
        finalise = {
            user: finaliserUser,
            role: null,
            state: body.state,
            route: body.route,
            routeReason: typeof body.route_reason === 'string' ? scrub(body.route_reason) : null,
            proposedOutcome: body.proposed_outcome ?? null,
            stampAuditRef: body.audit_ref,
            patientShareSgd: body.patient_share_sgd ?? null,
            instructed: body.instruction === null || body.instruction === undefined ? null : { siTemplate: body.instruction.si_template ?? null, instructedAmountSgd: body.instruction.instructed_amount_sgd ?? null },
        };
        if (body.route !== life.route) {
            routeOk = false;
            bad(`OmniSyn routed ${claimRef} ${body.route}, scenarios.json expects ${life.route} (${finalise.routeReason}); no decision is posted on it`);
        }
        const wantState = life.route === 'STRAIGHT_THROUGH' ? 'SETTLEMENT_INSTRUCTED' : 'AWAITING_ASSESSOR';
        if (body.state !== wantState) {
            routeOk = false;
            bad(`the finalise of ${claimRef} answered the state ${body.state}, expected ${wantState}`);
        }
        if (life.route === 'STRAIGHT_THROUGH' && (finalise.instructed === null || typeof finalise.instructed.instructedAmountSgd !== 'number')) {
            bad(`the straight-through claim ${claimRef} carries no settlement instruction with an amount in the finalise answer`);
        }
    }

    // 2. First decision in the web app, only on a claim that OmniSyn referred to an assessor.
    let current = await site.openClaim(claimRef);
    let lifeNow = lifecycleOf(current, claimRef);
    let decisionsExpected = 0;
    let secondPosted = 0;
    let stateAfterFirst = null;
    let secondApprovalNeeded = null;
    let secondRecord = null;
    let lastSite = site;
    let decisionOk = false;
    if (decision !== null && routeOk) {
        decisionsExpected = 1;
        const liveAccident = accidentBefore ?? before.response?.detail?.accident_status ?? null;
        if (decision.decision === 'APPROVED' && UNRESOLVED_ACCIDENT_STATUSES.includes(liveAccident)) {
            throw new Error(`${view.id}: Approve is not available on ${claimRef}: its accident is ${liveAccident}; the planned decision cannot be given`);
        }
        if (decidedClaims.has(claimRef)) {
            throw new Error(`${view.id}: the claim ${claimRef} was already decided by an earlier row of this run`);
        }
        if (lifeNow.state !== 'AWAITING_ASSESSOR' || !(await site.hasVerdictControls())) {
            const decide = lifeNow.allowed.DECIDE;
            throw new Error(`${view.id}: the page of ${claimRef} offers no decision form: the claim is ${lifeNow.state}${decide === undefined ? '' : `, DECIDE is ${decide.enabled ? 'enabled' : `disabled (${decide.reason})`} for ${site.user}`}`);
        }
        const verdict = await site.payerVerdictOnClaim(claimRef, CLAIM_DECISIONS[decision.decision], decision.reason);
        decidedClaims.add(claimRef);
        // Reload the page data: the recorded decision, the stored claim and the accident as OmniSyn holds them now.
        current = await site.openClaim(claimRef);
        lifeNow = lifecycleOf(current, claimRef);
        const adjudication = current.adjudication ?? null;
        if (adjudication === null || adjudication.decision !== decision.decision || adjudication.reason !== decision.reason || adjudication.audit_ref !== verdict.auditRef) {
            bad(`the claim page shows ${adjudication === null ? 'no decision' : `${adjudication.decision} (${adjudication.audit_ref})`} after the decision ${decision.decision} (${verdict.auditRef})`);
        }
        const recorded = scrub(await site.text('[data-testid=s4-recorded]'));
        if (!recorded.includes(verdict.auditRef)) {
            bad(`the recorded decision on the page does not show the audit reference ${verdict.auditRef}`);
        }
        secondApprovalNeeded = lifeNow.firstDecision?.second_approval_needed === true;
        if (secondApprovalNeeded !== life.secondApprovalExpected) {
            bad(`OmniSyn says second_approval_needed ${secondApprovalNeeded} for ${claimRef}, scenarios.json expects ${life.secondApprovalExpected}`);
        }
        stateAfterFirst = lifeNow.state;
        const wantAfterFirst = decision.decision === 'HELD' ? 'AWAITING_ASSESSOR' : secondApprovalNeeded ? 'AWAITING_SECOND_APPROVAL' : 'SETTLEMENT_INSTRUCTED';
        if (stateAfterFirst !== wantAfterFirst) {
            bad(`after ${decision.decision} the claim ${claimRef} is ${stateAfterFirst}, expected ${wantAfterFirst}`);
        }
        decisionOk = true;
        Object.assign(fields, {
            claimDecision: { decision: decision.decision, button: CLAIM_DECISIONS[decision.decision], reason: decision.reason },
            adjudicationAfter: { decision: adjudication?.decision ?? null, reason: adjudication?.reason ?? null, decidedBy: typeof adjudication?.decided_by === 'string' ? scrub(adjudication.decided_by) : null, decidedAt: adjudication?.decided_at ?? null },
            auditRef: adjudication?.audit_ref ?? null,
            recordedText: recorded,
        });
    }

    // 3. Second approval by another user in the web app, where OmniSyn asks for one.
    if (decisionOk && second !== null && secondApprovalNeeded === true && lifeNow.state === 'AWAITING_SECOND_APPROVAL') {
        const approver = sites.second;
        const secondView = await approver.openClaim(claimRef);
        const secondLife = lifecycleOf(secondView, claimRef);
        const firstDecider = scrub(String(secondLife.firstDecision?.decided_by ?? ''));
        if (!(await approver.hasSecondApprovalCard()) || secondLife.state !== 'AWAITING_SECOND_APPROVAL') {
            throw new Error(`${view.id}: the page of ${claimRef} shows no Second approval card to ${approver.user}: the claim is ${secondLife.state}`);
        }
        if ((await approver.firstDeciderShown()) !== firstDecider || firstDecider === '' || firstDecider === approver.user) {
            throw new Error(`${view.id}: the Second approval card names "${await approver.firstDeciderShown()}" as first decider, the claim says "${firstDecider}", and the approver is ${approver.user}; a different person is needed`);
        }
        const answered = await approver.secondApprovalOnClaim(claimRef, second.reason);
        secondPosted = 1;
        current = await approver.openClaim(claimRef);
        lifeNow = lifecycleOf(current, claimRef);
        lastSite = approver;
        const wantAfterSecond = decision.decision === 'DECLINED' ? 'REJECTED' : 'SETTLEMENT_INSTRUCTED';
        if (answered.decision !== second.decision || answered.decidedBy !== secondUser || lifeNow.state !== wantAfterSecond) {
            bad(`the second approval of ${claimRef} by ${answered.decidedBy} answered ${answered.decision} and left the claim ${lifeNow.state}, expected ${second.decision} by ${secondUser} and ${wantAfterSecond}`);
        }
        secondRecord = { user: scrub(String(answered.decidedBy)), decision: answered.decision, reason: second.reason, stateAfter: lifeNow.state, auditRef: answered.auditRef, firstDecider };
    }

    // The page in its final state: statuses unchanged, the lifecycle as the row says, the Lifecycle card in the picture.
    const statusAfter = current.response?.status ?? null;
    const accidentAfter = current.accident?.status ?? null;
    if (statusAfter !== statusBefore) {
        bad(`the stored status of ${claimRef} changed from ${statusBefore} to ${statusAfter}; no lifecycle action changes the check`);
    }
    if (accidentAfter !== accidentBefore) {
        bad(`the accident of ${claimRef} changed from ${accidentBefore} to ${accidentAfter}; no lifecycle action changes the accident`);
    }
    if (routeOk && lifeNow.state !== life.endState) {
        bad(`the claim ${claimRef} ends ${lifeNow.state}, scenarios.json expects ${life.endState}`);
    }
    const eventTypes = lifeNow.events.map((event) => event.type);
    const wantEvents = expectedEventTypes(life, decision !== null, secondRecord !== null);
    if (routeOk && eventTypes.join() !== wantEvents.join()) {
        bad(`the events of ${claimRef} are ${eventTypes.join(', ') || 'none'}, expected ${wantEvents.join(', ') || 'none'}`);
    }
    if (finalise !== null) {
        finalise.role = lifeNow.events[0]?.role ?? null;
        if (lifeNow.events[0]?.actor !== finaliserUser) {
            bad(`the first event of ${claimRef} names ${lifeNow.events[0]?.actor ?? 'nobody'}, not the finaliser ${finaliserUser}`);
        }
        if (life.route === 'STRAIGHT_THROUGH' && lifeNow.events.at(-1)?.role !== 'SYSTEM') {
            bad(`the settlement of the straight-through claim ${claimRef} was not instructed by SYSTEM (role ${lifeNow.events.at(-1)?.role ?? 'none'})`);
        }
    }
    const decideUnavailable = life.finalise ? null : scrub(await lastSite.text('[data-testid=s4-decide-unavailable]'));
    if (decision !== null && decisionOk && (await lastSite.page.locator('[data-testid=s4-recorded]').count()) === 0) {
        bad(`the page of ${claimRef} shows no "Recorded decision" block after the decision`);
    }
    await lastSite.scrollTo('#s4-timeline-h');
    await lastSite.shot(stepFile(view, 'output'), view.id);

    const decisionsPosted = sites.first.decisionsSince();
    const reLogins = [sites.first, sites.clerk, sites.second].flatMap((each) => Array.from({ length: each.reLoginsSince() }, () => each.user));
    const secondApprovalsPosted = sites.second.secondApprovalsSince();
    const otherWriteList = [
        ...sites.first.writesSince().filter((write) => !DECISION_PATH.test(write)).map((write) => `${sites.first.user}: ${write}`),
        ...sites.clerk.writesSince().map((write) => `${sites.clerk.user}: ${write}`),
        ...sites.second.writesSince().filter((write) => !/\/second-approval$/.test(write)).map((write) => `${sites.second.user}: ${write}`),
    ];
    const otherWrites = otherWriteList.length;
    const signOuts = [sites.first, sites.clerk, sites.second].flatMap((each) => each.signOutsSince());
    if (decisionsPosted !== decisionsExpected || secondApprovalsPosted !== secondPosted || otherWrites !== 0) {
        bad(`${decisionsPosted} decision request(s), ${secondApprovalsPosted} second approval(s) and ${otherWrites} other write(s) were sent, expected ${decisionsExpected}, ${secondPosted} and 0${otherWrites === 0 ? '' : ` (${otherWriteList.join(', ')})`}`);
    }
    Object.assign(fields, {
        statusAfter,
        accidentStatusAfter: accidentAfter,
        finalise,
        stateAfterFirst,
        secondApprovalNeeded,
        secondApproval: secondRecord,
        lifecycleAfter: { state: lifeNow.state, events: lifeNow.events.map(({ type, actor, role, auditRef }) => ({ type, actor, role, auditRef })) },
        decideUnavailableText: decideUnavailable,
        outputFraming: 'the Lifecycle card (state chip and recorded events)',
        outputSession: secondRecord !== null ? 'second approver' : 'first decider',
        finalisesPosted,
        decisionsPosted,
        secondApprovalsPosted,
        otherWrites,
        // Sessions OmniSyn ended after idle time and the capture re-established (the sign-in request is not counted as a write).
        reLogins,
        // Sign-outs that the idle guard of the page sent (not writes to a claim).
        signOuts,
    });
    log(`${view.id}: claim ${claimRef} found by ${tokenSource} token (row ${rowPosition} of ${listed.length}), status ${statusBefore}, equals the panel: ${mismatches.length === 0}, ${life.finalise ? `finalised, route ${finalise.route}` : 'not finalisable'}${decisionOk ? `, ${decision.decision} recorded as ${fields.auditRef}` : ''}${secondRecord === null ? '' : `, second approval ${secondRecord.auditRef}`}, now ${lifeNow.state}`);
    return { ...fields, seconds: Math.round((Date.now() - started) / 1000) };
}

/** The record of a step of this run that group L reads; a missing or failed record stops the step. */
function needRecord(stepId, id) {
    const record = readObserved(VERSION).find((candidate) => candidate.id === id);
    if (record === undefined || record.failed === true) {
        throw new Error(`${stepId}: the record of ${id} is missing or failed in observed.json; run the groups before it on this pair first`);
    }
    return record;
}

/** The four decided tasks of steps 22, 29 and 31, from their records: [{ stepId, scenario, taskRef, taskType, decision, decidedBy, otherPendingTasksOfAccident }]. */
function decidedTasks(stepId) {
    return steps.filter((candidate) => candidate.kind === 'backoffice' && candidate.screen === 6 && candidate.group === 'G').flatMap((candidate) => {
        const record = needRecord(stepId, candidate.id);
        return (record.tasks ?? []).map((task) => ({ stepId: candidate.id, scenario: task.scenario, taskRef: task.taskRef, taskType: task.taskType, decision: task.decision, decidedBy: task.decidedBy ?? null, otherPendingTasksOfAccident: task.otherPendingTasksOfAccident ?? [] }));
    });
}

const QUEUE_EMPTY_MESSAGE = 'Nothing is waiting on a person.';

/**
 * Step queue-after-decisions: the work queue after the four task decisions (read only). OmniSyn lists only pending tasks and the
 * database holds no task but the ones this run created (no demo history), all of which steps 22, 29 and 31 decided, so the queue is
 * empty: no pending task, the pending tile 0, the held value breakdown empty and the "Decided, last N days" tile equal to the number
 * of tasks decided (OmniSyn packages/db/sql/migrations/022_s56_read_models.sql:164-183, apps/web/src/screens/s6/HitlKpis.tsx:36-44, 74-83).
 */
async function runQueueAfterStep(site, step) {
    const decided = decidedTasks(step.id);
    if (decided.length === 0 || decided.some((task) => typeof task.taskRef !== 'string')) {
        throw new Error(`${step.id}: the records of the task decisions hold no task reference; recapture group G with the current capture.mjs`);
    }
    site.beginReadOnly();
    await site.openQueue();
    const pending = await site.pendingTasks();
    if (pending === null) {
        throw new Error(`${step.id}: the work queue was not loaded`);
    }
    const pendingRefs = pending.map((task) => task.task_ref);
    const kpis = await site.queueKpis();
    const emptyMessage = await site.emptyNote(QUEUE_EMPTY_MESSAGE);
    await site.page.evaluate(() => window.scrollTo(0, 0));
    await site.shot(stepFile(step, 'input'), step.id);
    // The Pending queue card exists whenever the queue loaded (OmniSyn QueueScreen.tsx:495-497); here it holds the empty message.
    await site.scrollTo('#s6-list-h');
    await site.shot(stepFile(step, 'output'), step.id);
    const decidedStillPending = decided.filter((task) => pendingRefs.includes(task.taskRef)).map((task) => task.taskRef);
    for (const ref of decidedStillPending) {
        problems.push(`${step.id}: the decided task ${ref} is still pending`);
    }
    if (pending.length !== 0) {
        problems.push(`${step.id}: ${pending.length} task(s) are pending (${pendingRefs.join(', ')}); on a database with no demo history every task of this run is decided, so the queue is empty`);
    }
    if (kpis.pendingDecisions !== '0') {
        problems.push(`${step.id}: the "Pending decisions" tile reads "${kpis.pendingDecisions}", expected "0"`);
    }
    if (kpis.decidedInWindow !== decided.length) {
        problems.push(`${step.id}: the "${kpis.decidedLabel}" tile reads "${kpis.decidedInWindow}", expected "${decided.length}" (the tasks decided in steps 22, 29 and 31)`);
    }
    if (kpis.heldBreakdown !== 'Nothing is held.') {
        problems.push(`${step.id}: the "Held claim value" tile says "${kpis.heldBreakdown}", expected "Nothing is held."`);
    }
    if (emptyMessage === '') {
        problems.push(`${step.id}: the page does not show "${QUEUE_EMPTY_MESSAGE}"`);
    }
    const decisionsPosted = site.decisionsSince();
    const otherWrites = site.writesSince().length;
    if (decisionsPosted !== 0 || otherWrites !== 0) {
        problems.push(`${step.id}: this read only step sent ${decisionsPosted} decision request(s) and ${otherWrites} other write(s) (${site.writesSince().join(', ')})`);
    }
    log(`${step.id}: ${decided.length} decided tasks, none pending: ${decidedStillPending.length === 0}; ${pending.length} pending, tiles pending ${kpis.pendingDecisions}, decided ${kpis.decidedInWindow}`);
    return {
        decidedTasks: decided.map((task) => ({ stepId: task.stepId, scenario: task.scenario, taskRef: task.taskRef, taskType: task.taskType, decision: task.decision, decidedBy: task.decidedBy })),
        decidedStillPending,
        pendingTasks: pending.length,
        pendingTaskRefs: pendingRefs,
        kpis: { pendingDecisions: kpis.pendingDecisions, decidedInWindow: kpis.decidedInWindow, windowDays: kpis.windowDays, decidedLabel: kpis.decidedLabel, heldBreakdown: kpis.heldBreakdown },
        emptyMessage,
        decisionsPosted,
        otherWrites,
    };
}

/**
 * Step audit-after-decisions: the audit trail rows of the claim lifecycle (finalise, first decision, second approval) and of
 * the task decisions (read only). The rows of the lifecycle actions are the ones written by the user of the run (rows the
 * run did not write are counted, not compared), and each must be the audit reference that a claim step recorded.
 */
async function runAuditAfterStep(site, step, claimSteps) {
    const claims = claimSteps.map((claimStep) => ({ step: claimStep, record: needRecord(step.id, claimStep.id) }));
    const decidedClaims = claims.filter(({ record }) => record.claimDecision !== undefined);
    const finalised = claims.filter(({ record }) => record.finalise !== null && record.finalise !== undefined);
    const secondApproved = claims.filter(({ record }) => record.secondApproval !== null && record.secondApproval !== undefined);
    const tasks = decidedTasks(step.id);
    site.beginReadOnly();
    // 100 rows a page: the screen shows 10 by default and a dozen claims are approved.
    await site.openAudit(100);
    const chain = await site.maskedText('#s3-chain-h', 120);
    // The audit table has a region only while it has rows; without rows the filter bar is shown instead.
    const tableOrBar = async () => ((await site.page.locator('[role=region][aria-label="audit log table"]').count()) > 0 ? '[role=region][aria-label="audit log table"]' : '[role=search][aria-label="Find in audit log"]');
    const rowsOf = async (action) => {
        await site.filterAudit('Action', action);
        return site.latestAuditRows().filter((row) => row.action === action);
    };
    const found = {};
    for (const action of ['CLAIM_FINALISED', 'SECOND_APPROVAL_CONFIRMED', 'ADJUDICATION_HELD', 'HITL_APPROVED', 'HITL_DECLINED']) {
        found[action] = await rowsOf(action);
    }
    found.ADJUDICATION_DECLINED = await rowsOf('ADJUDICATION_DECLINED');
    await site.scrollTo(await tableOrBar());
    await site.shot(stepFile(step, 'input'), step.id);
    found.ADJUDICATION_APPROVED = await rowsOf('ADJUDICATION_APPROVED');
    await site.scrollTo(await tableOrBar());
    await site.shot(stepFile(step, 'output'), step.id);
    const counts = {};
    const adjudications = [];
    // The rows of the run are told from other rows by the audit references that the claim steps recorded, never by type or user
    // alone. Every recorded reference must be in the trail with the right type, actor and member; the rows of that type that carry
    // a recorded reference number exactly the recorded actions; any other row is not from this run and is only counted (rowsNotFromThisRun).
    const page = 100;
    const runRows = (action, wanted, refOf, userOf) => {
        const all = found[action];
        const refs = wanted.map(({ record }) => refOf(record));
        const mine = all.filter((row) => refs.includes(row.audit_ref));
        const detail = wanted.map(({ step: claimStep, record }) => {
            const ref = refOf(record);
            const row = all.find((candidate) => candidate.audit_ref === ref);
            const user = userOf(record);
            const actorOk = row !== undefined && (user === null || row.actor_user === user);
            const memberOk = row === undefined || row.patient_token === undefined || row.patient_token === record.memberToken;
            if (row === undefined) {
                problems.push(`${step.id}: the ${action} row ${ref} of ${claimStep.id} is not in the audit trail${all.length >= page ? ` (the page shows ${page} rows, the most it holds, so the row may lie beyond it)` : ''}`);
            } else if (!actorOk) {
                problems.push(`${step.id}: the ${action} row ${ref} names ${row.actor_user} as actor, the claim step ${claimStep.id} recorded ${user}`);
            } else if (!memberOk) {
                problems.push(`${step.id}: the ${action} row ${ref} names the member ${row.patient_token}, the claim ${record.claimRef} of ${claimStep.id} belongs to ${record.memberToken}`);
            }
            return { stepId: claimStep.id, scenario: claimStep.scenario, claimRef: record.claimRef, decision: action, auditRef: ref, found: row !== undefined, actorUser: row === undefined || typeof row.actor_user !== 'string' ? null : scrub(row.actor_user), actorRole: row === undefined || typeof row.actor_role !== 'string' ? null : scrub(row.actor_role) };
        });
        if (new Set(mine.map((row) => row.audit_ref)).size !== wanted.length || mine.length !== wanted.length) {
            problems.push(`${step.id}: ${mine.length} ${action} row(s) of this run (by the recorded audit references) in the trail, ${wanted.length} claim step action(s) recorded`);
        }
        counts[action] = mine.length;
        return { wanted: wanted.length, runRows: mine.length, rowsNotFromThisRun: all.length - mine.length, totalRows: all.length, auditRefs: refs.sort(), found: detail };
    };
    const lifecycle = {
        CLAIM_FINALISED: runRows('CLAIM_FINALISED', finalised, (record) => record.finalise.stampAuditRef, (record) => record.finalise.user),
        SECOND_APPROVAL_CONFIRMED: runRows('SECOND_APPROVAL_CONFIRMED', secondApproved, (record) => record.secondApproval.auditRef, (record) => record.secondApproval.user),
    };
    for (const decisionName of Object.keys(CLAIM_DECISIONS)) {
        const action = `ADJUDICATION_${decisionName}`;
        const wanted = decidedClaims.filter(({ record }) => record.claimDecision.decision === decisionName);
        const result = runRows(action, wanted, (record) => record.auditRef, (record) => record.adjudicationAfter.decidedBy);
        lifecycle[action] = result;
        adjudications.push(...result.found.map((entry) => ({ ...entry, decision: decisionName })));
    }
    const hitl = {};
    for (const [action, state] of [['HITL_APPROVED', 'APPROVED'], ['HITL_DECLINED', 'DECLINED']]) {
        const wanted = tasks.filter((task) => task.decision === state);
        // Only the rows of the user that decided count; any other HITL row is not from this run.
        const deciders = [...new Set(tasks.map((task) => task.decidedBy).filter((user) => user !== null))];
        const all = found[action];
        const rows = deciders.length === 0 ? all : all.filter((row) => deciders.includes(row.actor_user));
        counts[action] = rows.length;
        hitl[action] = { wanted: wanted.length, rows: rows.length, rowsNotFromThisRun: all.length - rows.length, totalRows: all.length, taskRefs: wanted.map((task) => task.taskRef) };
        if (deciders.length === 0) {
            problems.push(`${step.id}: the task records name no deciding user, so the ${action} rows of that user cannot be told from other rows`);
        }
        if (rows.length !== wanted.length) {
            problems.push(`${step.id}: ${rows.length} ${action} row(s) written by ${deciders.join(', ') || 'the deciding user'} in the audit trail, ${wanted.length} expected (the tasks decided in steps 22, 29 and 31)`);
        }
    }
    const decisionsPosted = site.decisionsSince();
    const otherWrites = site.writesSince().length;
    if (decisionsPosted !== 0 || otherWrites !== 0) {
        problems.push(`${step.id}: this read only step sent ${decisionsPosted} decision request(s) and ${otherWrites} other write(s) (${site.writesSince().join(', ')})`);
    }
    log(`${step.id}: CLAIM_FINALISED rows ${counts.CLAIM_FINALISED}, ADJUDICATION rows approved ${counts.ADJUDICATION_APPROVED}, held ${counts.ADJUDICATION_HELD}, declined ${counts.ADJUDICATION_DECLINED}; SECOND_APPROVAL_CONFIRMED rows ${counts.SECOND_APPROVAL_CONFIRMED}; HITL rows approved ${counts.HITL_APPROVED}, declined ${counts.HITL_DECLINED}; chain "${chain}"`);
    return {
        chain,
        counts,
        adjudicationRows: decidedClaims.length,
        adjudications,
        lifecycle,
        hitl,
        decisionsPosted,
        otherWrites,
    };
}

/**
 * The three signed-in users of group L, each in its own browser context: the first decider (OMNISYN_WEB_USER, the web app
 * session of the other groups), the finaliser and the second approver (both through the demo dropdown only). All three sign in
 * here, before any write, so a missing demo user stops the run with its name.
 */
async function getLifecycleSites(browser) {
    const first = await getWeb(browser);
    const open = async (user) => {
        const extra = new OmniSynWeb(browser, { baseUrl: webUrl, user, password: '', viewport: VIEWPORT, dropdownOnly: true });
        extraWebs.push(extra);
        await extra.start();
        return extra;
    };
    return { first, clerk: await open(finaliserUser), second: await open(secondUser) };
}

/** Group L, after G: for every fee scenario the claim found by the token of its bill and taken through OmniSyn's claim lifecycle, then the queue and the audit trail. */
async function runGroupL(browser, lSteps) {
    const views = lSteps.filter((s) => s.kind === 'claimview');
    const byId = Object.fromEntries(lSteps.map((s) => [s.id, s]));
    let current = views[0];
    try {
        const smoke = onlyScenarios !== null;
        if (smoke) {
            log('SMOKE MODE: partial, do not commit');
            process.stderr.write('SMOKE MODE: partial, do not commit\n');
        }
        const picked = smoke ? views.filter((view) => onlyScenarios.has(view.scenario)) : views;
        const plan = planInsurerView(picked);
        const sites = await getLifecycleSites(browser);
        await preflightLifecycle(sites, plan);
        const decidedClaims = new Set();
        for (const item of plan) {
            current = item.view;
            record(current, await runClaimViewStep(sites, item, decidedClaims));
        }
        current = byId['queue-after-decisions'];
        record(current, await runQueueAfterStep(sites.first, current));
        current = byId['audit-after-decisions'];
        record(current, await runAuditAfterStep(sites.first, current, picked));
    } catch (error) {
        error.stepId = current.id;
        throw error;
    }
}

const START_MESSAGES = {
    claims: 'No claims have been checked yet.',
    queue: 'Nothing is waiting on a person.',
    elogRequests: 'No request is waiting for the payer.',
    elogEpisodes: 'No episode has an e-LOG yet.',
};

/**
 * Group S, the start state of the OmniSyn database (read only, no OpenEMR visit, no numbered step). The stack is started with
 * SEED_DEMO_HISTORY=off (OmniSyn apps/api/src/cli.ts:21-24), so before the first check of the walkthrough Screen 4 lists no claim
 * (apps/web/src/screens/s4/ClaimsList.tsx:172, 187), Screen 6 has no pending or decided task (QueueScreen.tsx:187, HitlKpis.tsx) and
 * Screen 7 has no request and no episode (ElogScreen.tsx:242, 330, the pending tile). Any difference is a PROBLEM: the database is not
 * a fresh pair with no history, and every later expectation of the walkthrough would be wrong. Screen 3 is only recorded (no assertion).
 */
async function runStartState(browser) {
    const site = await getWeb(browser);
    const specs = Object.fromEntries(config.startState.shots.map((shotSpec) => [shotSpec.screen, shotSpec]));
    const wrong = [];
    const expectEq = (what, got, want) => {
        if (got !== want) {
            wrong.push(`${what} is ${JSON.stringify(got)}, expected ${JSON.stringify(want)}`);
        }
    };
    site.beginReadOnly();
    const fileOf = (screen) => join(SHOTS_START, specs[screen].file);

    await site.openClaims();
    const claimsRows = site.latestClaims().length;
    const claimsTotal = site.claimsSnapshots.at(-1)?.total ?? null;
    const claimsMessage = await site.emptyNote(START_MESSAGES.claims);
    await site.page.evaluate(() => window.scrollTo(0, 0));
    await site.shot(fileOf(4), 'start-state');
    expectEq('Screen 4 claim rows', claimsRows, 0);
    if (claimsTotal === null) {
        problems.push('start-state: Screen 4 claim total could not be read');
    } else {
        expectEq('Screen 4 claim total', claimsTotal, 0);
    }
    expectEq('Screen 4 empty message', claimsMessage, START_MESSAGES.claims);

    await site.openQueue();
    const pending = await site.pendingTasks();
    if (pending === null) {
        throw new Error('start-state: the work queue was not loaded');
    }
    const kpis = await site.queueKpis();
    const queueMessage = await site.emptyNote(START_MESSAGES.queue);
    await site.page.evaluate(() => window.scrollTo(0, 0));
    await site.shot(fileOf(6), 'start-state');
    expectEq('Screen 6 pending tasks', pending.length, 0);
    expectEq('Screen 6 "Pending decisions" tile', kpis.pendingDecisions, '0');
    expectEq('Screen 6 "Decided" tile', kpis.decidedInWindow, 0);
    expectEq('Screen 6 empty message', queueMessage, START_MESSAGES.queue);

    await site.openElog();
    const elogPending = await site.text('[data-testid=s7-pending]');
    const elogEpisodes = await site.page.locator('#s7-episodes-h').locator('xpath=ancestor::section[1]').locator('tbody tr').count();
    const elogMessages = [await site.emptyNote(START_MESSAGES.elogRequests), await site.emptyNote(START_MESSAGES.elogEpisodes)];
    await site.page.evaluate(() => window.scrollTo(0, 0));
    await site.shot(fileOf(7), 'start-state');
    expectEq('Screen 7 pending requests', elogPending, '0');
    expectEq('Screen 7 episode rows', elogEpisodes, 0);
    expectEq('Screen 7 requests empty message', elogMessages[0], START_MESSAGES.elogRequests);
    expectEq('Screen 7 episodes empty message', elogMessages[1], START_MESSAGES.elogEpisodes);

    // Evidence only: the audit trail (not asserted: its rows are not a transaction history of the screens above).
    await site.openAudit(100);
    const auditRows = site.latestAuditRows().length;
    const auditActions = [...new Set(site.latestAuditRows().map((row) => row.action).filter((action) => typeof action === 'string'))].sort();
    const auditChain = await site.maskedText('#s3-chain-h', 120);

    const writes = site.writesSince();
    if (writes.length !== 0) {
        wrong.push(`this read only group sent ${writes.join(', ')}`);
    }
    for (const what of wrong) {
        problems.push(`start-state: ${what}; the database is not empty: it is not a fresh no-history pair`);
    }
    writeExtras({
        startState: {
            claims: { rows: claimsRows, emptyMessage: claimsMessage },
            queue: { pendingTasks: pending.length, pendingDecisionsTile: kpis.pendingDecisions, decidedTile: String(kpis.decidedInWindow), emptyMessage: queueMessage },
            elog: { pendingRequests: elogPending, episodeRows: elogEpisodes, emptyMessages: elogMessages },
            audit: { rows: auditRows, actions: auditActions, chain: auditChain },
            shots: config.startState.shots.map(({ id, screen, file }) => ({ id, screen, file })),
        },
    });
    log(`start state: claims ${claimsRows}, pending tasks ${pending.length}, tiles ${kpis.pendingDecisions}/${kpis.decidedInWindow}, e-LOG pending "${elogPending}" and ${elogEpisodes} episode row(s); audit ${auditRows} row(s), chain "${auditChain}"${wrong.length === 0 ? '' : ' (NOT EMPTY)'}`);
}

// ---- Main ----

async function runGroup(browser, letter) {
    if (letter === 'S') {
        try {
            await runStartState(browser);
        } catch (error) {
            error.stepId = 'start-state';
            throw error;
        }
        return;
    }
    const groupSteps = steps.filter((s) => s.group === letter);
    if (letter === 'A') {
        await runSetupGroup(browser, groupSteps);
        return;
    }
    if (letter === 'F') {
        await runGroupF(browser, groupSteps);
        return;
    }
    if (letter === 'K') {
        await runGroupK(browser, groupSteps);
        return;
    }
    if (letter === 'L') {
        await runGroupL(browser, groupSteps);
        return;
    }
    for (const step of groupSteps) {
        try {
            if (step.kind === 'backoffice') {
                await runBackofficeStep(browser, step);
            } else {
                await runInSession(browser, step);
            }
        } catch (error) {
            error.stepId = step.id;
            throw error;
        }
    }
}

async function main() {
    const executable = process.env.PLAYWRIGHT_CHROMIUM_PATH || undefined;
    const browser = await chromium.launch({ executablePath: executable, args: ['--no-sandbox'] });
    try {
        for (const letter of GROUP_ORDER.filter((g) => groups.has(g))) {
            log(`== group ${letter} ==`);
            await runGroup(browser, letter);
        }
    } finally {
        for (const extra of extraWebs) {
            await extra.close();
        }
        if (web !== null) {
            await web.close();
        }
        await browser.close();
    }
}

try {
    await main();
} catch (error) {
    const id = error && error.stepId ? error.stepId : 'unknown';
    const step = steps.find((s) => s.id === id);
    const message = scrub(error instanceof Error ? error.message : 'unknown error');
    process.stderr.write(`FAILED step ${step ? step.n : '??'} (${id}): ${message}\n`);
    problems.push(`${id}: the capture stopped here: ${message}`);
    if (step) {
        record(step, { failed: true, error: message });
    }
}

if (problems.length > 0) {
    for (const problem of problems) {
        process.stderr.write(`PROBLEM ${scrub(problem)}\n`);
    }
    process.exit(1);
}
if (onlyScenarios !== null) {
    process.stderr.write('SMOKE MODE: partial, do not commit\n');
}
log(`groups ${GROUP_ORDER.filter((g) => groups.has(g)).join(', ')} done, observed.json merged`);
process.exit(0);
