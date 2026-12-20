/**
 * Screenshot capture for the OmniSyn module walkthrough. It drives a headless Chromium through the OpenEMR
 * tabbed UI of a throwaway demo stack, runs the steps of scenarios.json (the fee sheet, the settings page and,
 * where the module has no call, the OmniSyn back-office screens 2, 3, 6 and 7), and writes one input and one
 * output PNG per step plus observed.json. It reads settings from the environment only and never prints, types
 * or stores a secret. Groups run on their own: node capture.mjs --group B
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { readFileSync, mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { checkScenarioCodes, judgeLines, loadCatalogue } from './catalogue.mjs';
import { mergeRecords } from './observed.mjs';
import { OmniSynWeb } from './omnisyn-web.mjs';
import { assertNoSecrets, scrub, secretValues, MASK_TEXT } from './secrets.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const SHOTS = join(HERE, '..', 'screenshots');
const MODULE_PATH = '/interface/modules/custom_modules/oe-module-omnisyn/public/';
const FEE_SHEET_OFFSET_PX = 250;
const NEW_ENCOUNTER_WAIT_MS = 12000;
const PAUSE_BETWEEN_CHECKS_MS = 2500;
const VIEWPORT = { width: 1366, height: 900 };
const CLOSED_PORT_URL = 'http://localhost:1';
const RESET_PHRASE = 'RESET DEMO';
const DEFAULT_OUTBOX_WAIT_S = 90;
// The order the groups run in. H is the two dated steps (S36, S44): they must run first on a fresh stack, before any
// step has created today's visit for their patients. Their rows stay at their place in scenarios.json (the step
// numbers and screenshot names do not change), so the file order check below skips H.
const GROUP_ORDER = ['H', 'A', 'B', 'C', 'D', 'E', 'G', 'F'];
const FILE_ORDER = GROUP_ORDER.filter((g) => g !== 'H');
const BACKOFFICE_GROUPS = ['G', 'F'];
const SYSTEMS = ['openemr-clerk', 'openemr-admin', 'omnisyn-backoffice'];
const BACKOFFICE_SCREENS = [2, 3, 6, 7];
const CODES_PATH = '/interface/patient_file/encounter/superbill_custom_full.php';
const PRICE_LEVEL_OPTION = 'standard';

const USAGE = [
    'Usage: OPENEMR_BASE_URL=http://localhost:PORT node capture.mjs [--group A,B,...]',
    '',
    'Groups (run in this order, each on its own): H dated visits (S44, S36; FIRST, on a fresh stack, before any other group),',
    '  A setup, B core, C clerk fields, D edge statuses, E gap by design,',
    '  G class P extras (module steps and OmniSyn back-office steps), F admin (last, destructive).',
    '  Re-runnable on the same stack state: A, B, D, E. Needs a fresh state first: H, C, G, F.',
    '',
    'Options:',
    '  --group <letters>        comma list of groups, same as CAPTURE_GROUPS (default: all groups)',
    '  --check                  offline: validate scenarios.json against the seeded catalogue, no network, exit 0 or 1',
    '',
    'Environment (values are read from the process environment, never printed or stored):',
    '  OPENEMR_BASE_URL         required, base URL of the throwaway OpenEMR stack',
    '  OPENEMR_DEMO_PASSWORD    optional, password of the demo accounts (default: the documented demo password)',
    '  OPENEMR_ADMIN_USER       required for groups D and F, admin login (D creates the site-local code of step 19, F is the admin group)',
    '  OPENEMR_ADMIN_PASSWORD   required for groups D and F, admin password',
    '  OMNISYN_WEB_URL          required for groups G and F, base URL of the OmniSyn web app',
    '  OMNISYN_WEB_USER         required for groups G and F, OmniSyn web demo user (chosen in the demo dropdown if shown)',
    '  OMNISYN_WEB_PASSWORD     needed for groups G and F only when the login page has no demo dropdown',
    '  OMNISYN_BASE_URL, OMNISYN_INTEGRATION_ID, OMNISYN_INTEGRATION_KEY  optional here; if set, the script refuses to',
    '                           screenshot a page that still shows one of them',
    '  CAPTURE_GROUPS           comma list of groups, same as --group',
    '  CAPTURE_OUTBOX_WAIT_S    seconds group F waits for the outbox retry in step 38 (default 90)',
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
        return new Set(GROUP_ORDER);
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
    }
    const order = steps.filter((s) => s.group !== 'H').map((s) => FILE_ORDER.indexOf(s.group));
    if (order.some((value, index) => index > 0 && value < order[index - 1])) {
        problems.push('the steps (leaving out group H) are not in group order A, B, C, D, E, G, F');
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
const baseUrl = (process.env.OPENEMR_BASE_URL ?? '').replace(/\/+$/, '');
if (baseUrl === '') {
    fail2('OPENEMR_BASE_URL is not set.');
}
const demoPassword = process.env.OPENEMR_DEMO_PASSWORD ?? 'demo';
const adminUser = process.env.OPENEMR_ADMIN_USER ?? '';
const adminPassword = process.env.OPENEMR_ADMIN_PASSWORD ?? '';
const webUrl = process.env.OMNISYN_WEB_URL ?? '';
const needsBackoffice = BACKOFFICE_GROUPS.some((g) => groups.has(g));
if (needsBackoffice && webUrl === '') {
    fail2('OMNISYN_WEB_URL is not set, and group G or F was requested (they use the OmniSyn back-office screens).');
}
if (needsBackoffice && (process.env.OMNISYN_WEB_USER ?? '') === '') {
    fail2('OMNISYN_WEB_USER is not set, and group G or F was requested.');
}
if ((groups.has('F') || groups.has('D')) && (adminUser === '' || adminPassword === '')) {
    fail2('OPENEMR_ADMIN_USER and OPENEMR_ADMIN_PASSWORD are not both set, and group D or F was requested (D creates the site-local code of step 19 as admin).');
}
const configProblems = validateConfig();
if (configProblems.length > 0) {
    fail2(`scenarios.json is not consistent: ${configProblems.join('; ')}`);
}

const { chromium } = await import('playwright-core');
const catalogue = loadCatalogue(config.siteLocalCode ?? null);
mkdirSync(SHOTS, { recursive: true });

const problems = [];
let web = null;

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
    mergeRecords(VERSION, [{ ...base, ...fields }]);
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
    if (fit) {
        // Grow the window to the height of the fee sheet so nothing needs scrolling, then restore it.
        const sheet = await frameBy(page, 'fee_sheet');
        const content = await sheet.evaluate(() => document.documentElement.scrollHeight);
        const height = Math.min(3000, Math.max(700, content + FEE_SHEET_OFFSET_PX));
        await page.setViewportSize({ width: VIEWPORT.width, height });
        await page.waitForTimeout(500);
        await sheet.evaluate(() => window.scrollTo(0, 0));
    }
    await page.screenshot({ path: file });
    if (fit) {
        await page.setViewportSize(VIEWPORT);
        await page.waitForTimeout(300);
    }
    return file;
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
            await form.selectOption('select[name=pc_catid]', { label: 'Office Visit' });
            await form.fill('textarea[name=reason]', 'OmniSyn walkthrough');
            if (encounterDate !== null) {
                token = await setEncounterDate(page, form, encounterDate);
            }
            if (encounterStep) {
                await shot(page, encounterStep, 'input');
            }
            await form.click('#saveEncounter');
            break;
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
 * A code added on the fee sheet is stored at once, and a patient has one visit a day, so lines of an earlier
 * scenario are deleted first. The delete goes through requestSubmit, which does not click Save, so no check runs.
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

async function openFeeSheet(page, encounterFrame, toolbarStep) {
    await encounterFrame.click('text=Administrative');
    await page.waitForTimeout(700);
    if (toolbarStep) {
        await shot(page, toolbarStep, 'input');
    }
    await encounterFrame.click('a.dropdown-item:has-text("Fee Sheet")');
    const sheet = await frameBy(page, 'fee_sheet');
    await sheet.waitForSelector('#omnisyn-toolbar', { timeout: 40000 });
    await page.waitForTimeout(1200);
    await clearLines(page);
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

async function fillPanel(sheet, step) {
    const panel = step.panel ?? {};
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
        return { status, text: fullText.slice(0, 1500), fullText };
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

/** The amounts the panel prints as "Corporate 3500 ... Cash 1500": label, then the number. */
function amountsIn(text) {
    const read = (label) => {
        const hit = new RegExp(`${label} ([0-9][0-9.,]*)`).exec(text);
        return hit ? Number.parseFloat(hit[1].replace(/,/g, '')) : null;
    };
    return { corporate: read('Corporate'), cash: read('Cash') };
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

async function runFeeStep(page, step) {
    const started = Date.now();
    let sheet = await feeFrame(page);
    const missing = [];
    for (const line of step.codes ?? []) {
        if (!(await addCode(page, line))) {
            missing.push(`${line.type} ${line.code}`);
        }
    }
    sheet = await feeFrame(page);
    const shown = judgeLines(catalogue, step.id, await readLines(sheet));
    await fillPanel(sheet, step);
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
    const submitted = save ? await sheet.evaluate(() => window.__walkthroughSubmitted === true).catch(() => null) : null;
    const result = {
        klass: step.klass,
        patient: step.patient,
        expected: step.expected,
        recordedLive: step.recordedLive ?? null,
        observedStatus: answer ? answer.status : null,
        observedErrors: answer ? errorCodesIn(answer.fullText) : [],
        observedText: answer ? answer.text : null,
        observedAmounts: answer ? amountsIn(answer.fullText) : null,
        saveSubmitted: submitted,
        lines: shown.lines,
        codesNotFound: missing,
        seconds: Math.round((Date.now() - started) / 1000),
    };
    judge(step, result, shown.problems, answer ? answer.fullText : '');
    log(`${step.id}: expected ${step.expected.status}, observed ${result.observedStatus ?? 'no answer'}`);
    await pause(page, PAUSE_BETWEEN_CHECKS_MS);
    return result;
}

function judge(step, result, lineProblems, fullText) {
    const want = step.expected;
    const statusOk = result.observedStatus === want.status;
    const saveOk = want.saveBlocked === undefined || result.saveSubmitted === !want.saveBlocked;
    const wantAmounts = want.amounts ?? {};
    const amountsOk = Object.entries(wantAmounts).every(([key, value]) => result.observedAmounts !== null && result.observedAmounts[key] === value);
    result.matchesExpectation = statusOk && saveOk && amountsOk;
    for (const problem of lineProblems) {
        problems.push(problem);
    }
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
    return { klass: step.klass, patient: step.patient, identityInputs: identity, inputCount: names.length };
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
        await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.evaluate(() => submitAdd())]);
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

/** One fresh browser session per step: a clean fee sheet, because a code added on the fee sheet is stored at once. */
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
        record(step, { ...fields, ...prepared });
    } finally {
        await context.close();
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
    const patient = 'SYN-P01';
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

async function runQueueStep(site, step) {
    await site.openQueue();
    const results = [];
    let inputTaken = false;
    for (const wanted of step.tasks) {
        const found = await site.findTask(wanted.accidentRef);
        if (found === null) {
            results.push({ accidentRef: wanted.accidentRef, taskRef: 'no task found', taskType: null, decision: null });
            problems.push(`${step.id}: no task found for ${wanted.accidentRef}`);
            continue;
        }
        await site.selectTask(found.taskRef);
        if (!(await site.canDecide(found.taskRef))) {
            throw new Error(`the OmniSyn web role may not decide the ${found.taskType} task of ${wanted.accidentRef}`);
        }
        await site.writeReason(found.taskRef, step.reason);
        if (!inputTaken) {
            await site.shot(stepFile(step, 'input'), step.id);
            inputTaken = true;
        }
        const notice = await site.decide(found.taskRef, wanted.answer);
        const state = new RegExp(`Recorded: (\\w+) on ${found.taskRef.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`).exec(notice);
        if (state === null) {
            throw new Error(`the notice after the decision does not record a state for ${found.taskRef}`);
        }
        results.push({ accidentRef: wanted.accidentRef, ...found, answer: wanted.answer, decision: state[1], notice: scrub(notice) });
        log(`${step.id}: ${found.taskType} task for ${wanted.accidentRef} recorded as ${state[1]}`);
    }
    if (!inputTaken) {
        await site.shot(stepFile(step, 'input'), step.id);
    }
    await site.page.evaluate(() => window.scrollTo(0, 0));
    await site.page.waitForTimeout(800);
    await site.shot(stepFile(step, 'output'), step.id);
    return { tasks: results };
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
            record(current, { ...fields, outboxCountsRecordedBy: 'record-outbox.mjs (orchestrator SQL, counts only)' });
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

// ---- Main ----

async function runGroup(browser, letter) {
    const groupSteps = steps.filter((s) => s.group === letter);
    if (letter === 'A') {
        await runSetupGroup(browser, groupSteps);
        return;
    }
    if (letter === 'F') {
        await runGroupF(browser, groupSteps);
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
log(`groups ${GROUP_ORDER.filter((g) => groups.has(g)).join(', ')} done, observed.json merged`);
process.exit(0);
