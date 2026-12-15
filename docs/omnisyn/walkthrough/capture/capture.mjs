/**
 * Screenshot capture for the OmniSyn module walkthrough. It drives a headless Chromium through the OpenEMR
 * tabbed UI of a throwaway demo stack, runs the scenarios of scenarios.json from the fee sheet, and writes
 * one input and one output PNG per scenario plus observed.json. It reads settings from the environment only
 * and never prints, types or stores a secret.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { readFileSync, writeFileSync, mkdirSync, statSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const SHOTS = join(HERE, '..', 'screenshots');
const MODULE_PATH = '/interface/modules/custom_modules/oe-module-omnisyn/public/';
const FEE_SHEET_OFFSET_PX = 250;
const NEW_ENCOUNTER_WAIT_MS = 12000;
const PAUSE_BETWEEN_CHECKS_MS = 2500;
const VIEWPORT = { width: 1366, height: 900 };
const CLOSED_PORT_URL = 'http://localhost:1';
const RESET_PHRASE = 'RESET DEMO';
const MASK_TEXT = '(hidden in the walkthrough)';

const USAGE = [
    'Usage: OPENEMR_BASE_URL=http://localhost:PORT node capture.mjs',
    '',
    'Environment:',
    '  OPENEMR_BASE_URL         required, base URL of the throwaway demo stack (no secret)',
    '  OPENEMR_DEMO_PASSWORD    optional, password of the demo accounts (default: the documented demo password)',
    '  OPENEMR_ADMIN_USER       optional, admin login for group F (unset: group F is skipped)',
    '  OPENEMR_ADMIN_PASSWORD   optional, admin password for group F (unset: group F is skipped)',
    '  PLAYWRIGHT_CHROMIUM_PATH optional, path of a Chromium binary',
    '  CAPTURE_ONLY             optional, "fee" (groups A to E) or "admin" (group F) to run one part only',
    '',
    'Exit codes: 0 all steps matched, 1 a step failed or differed, 2 missing configuration.',
].join('\n');

const baseUrl = (process.env.OPENEMR_BASE_URL ?? '').replace(/\/+$/, '');
if (baseUrl === '') {
    process.stderr.write(USAGE + '\n');
    process.exit(2);
}

const demoPassword = process.env.OPENEMR_DEMO_PASSWORD ?? 'demo';
const adminUser = process.env.OPENEMR_ADMIN_USER ?? '';
const adminPassword = process.env.OPENEMR_ADMIN_PASSWORD ?? '';
const adminAvailable = adminUser !== '' && adminPassword !== '';
const only = process.env.CAPTURE_ONLY ?? '';
const runFee = only !== 'admin';
const runAdmin = only !== 'fee';

const { chromium } = await import('playwright-core');
const config = JSON.parse(readFileSync(join(HERE, 'scenarios.json'), 'utf8'));
const steps = config.steps;
mkdirSync(SHOTS, { recursive: true });

const observed = [];
const problems = [];

steps.forEach((step, index) => {
    step.n = String(index + 1).padStart(2, '0');
});

function log(message) {
    process.stdout.write(message + '\n');
}

async function pause(page, ms) {
    await page.waitForTimeout(ms);
}

async function shot(page, step, kind, fit = false) {
    const file = join(SHOTS, `${step.n}-${step.slug}-${kind}.png`);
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
 * Opens the visit of the patient. The first visit of a patient shows the New Encounter form. OpenEMR opens the
 * existing visit instead when the patient already has one today, so the form is waited for only briefly.
 */
async function newEncounter(page, setupSteps) {
    const encounterStep = setupSteps ? setupSteps.encounter : null;
    await dismissModals(page);
    await page.locator('a[title="New Encounter"]').click();
    const end = Date.now() + NEW_ENCOUNTER_WAIT_MS;
    while (Date.now() < end) {
        const form = page.frames().find((f) => f.url().includes('newpatient'));
        if (form && (await form.$('#saveEncounter').catch(() => null))) {
            await form.selectOption('select[name=pc_catid]', { label: 'Office Visit' });
            await form.fill('textarea[name=reason]', 'OmniSyn walkthrough');
            if (encounterStep) {
                await shot(page, encounterStep, 'input');
            }
            await form.click('#saveEncounter');
            break;
        }
        await page.waitForTimeout(300);
    }
    const frame = await frameBy(page, 'forms.php');
    await page.waitForTimeout(2500);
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
            (options, code) => {
                const match = options.find((o) => o.value.split('|')[1] === code);
                return match ? match.value : '';
            },
            line.code,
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
    const lines = step.lines ?? [];
    if (panel.claimType) {
        await sheet.selectOption('#omnisyn-claim-type', panel.claimType);
    }
    if (panel.careSetting) {
        await sheet.selectOption('#omnisyn-care-setting', panel.careSetting);
    }
    if (panel.gross) {
        await sheet.fill('#omnisyn-gross', panel.gross);
    }
    const needsMore = Object.keys(extra).length > 0 || lines.length > 0;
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
    for (let i = 0; i < lines.length; i++) {
        await sheet.click('.omnisyn-add-line');
        const row = `.omnisyn-line-rows .omnisyn-line-row:nth-child(${i + 1})`;
        await sheet.selectOption(`${row} [data-omnisyn-line="type"]`, lines[i].type);
        await sheet.fill(`${row} [data-omnisyn-line="amount"]`, lines[i].amount);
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
        return { status, text: area.innerText.replace(/\s+/g, ' ').trim().slice(0, 700) };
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
    const record = {
        id: step.id,
        klass: step.klass,
        patient: step.patient,
        expected: step.expected,
        recordedLive: step.recordedLive ?? null,
        observedStatus: answer ? answer.status : null,
        observedErrors: answer ? errorCodesIn(answer.text) : [],
        observedText: answer ? answer.text : null,
        saveSubmitted: submitted,
        codesNotFound: missing,
        seconds: Math.round((Date.now() - started) / 1000),
    };
    judge(step, record);
    observed.push(record);
    log(`${step.id}: expected ${step.expected.status}, observed ${record.observedStatus ?? 'no answer'}`);
    await pause(page, PAUSE_BETWEEN_CHECKS_MS);
}

function judge(step, record) {
    const want = step.expected;
    const statusOk = record.observedStatus === want.status;
    const saveOk = want.saveBlocked === undefined || record.saveSubmitted === !want.saveBlocked;
    record.matchesExpectation = statusOk && saveOk;
    if (step.divergent) {
        record.divergenceConfirmed = record.observedStatus === step.recordedLive.status;
        return;
    }
    if (!record.matchesExpectation) {
        if (step.rerunSensitive) {
            log(`WARNING ${step.id}: differs; the usage draw of an accident reference persists, so a re-run can differ`);
            return;
        }
        problems.push(`${step.id}: expected ${want.status}, observed ${record.observedStatus ?? 'no answer'}`);
    }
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
    observed.push({ id: step.id, klass: step.klass, patient: step.patient, identityInputs: identity, inputCount: names.length });
    if (identity.length > 0) {
        problems.push(`${step.id}: an identity input exists in the panel`);
    }
    log(`${step.id}: identity inputs found in the panel: ${identity.length}`);
}

/** One fresh browser session per scenario: a clean fee sheet, because a code added on the fee sheet is stored at once. */
async function runInSession(browser, step, setup) {
    const context = await browser.newContext({ viewport: VIEWPORT });
    const page = await context.newPage();
    try {
        await login(page, setup ? setup.login : null);
        await openPatient(page, step.patient, setup);
        const encounterFrame = await newEncounter(page, setup);
        await openFeeSheet(page, encounterFrame, setup ? setup.toolbar : null);
        if (step.kind === 'gap') {
            await runGapStep(page, step);
        } else {
            await runFeeStep(page, step);
        }
    } finally {
        await context.close();
    }
}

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

async function runAdminSteps(browser, adminSteps, patientToken) {
    const context = await browser.newContext({ viewport: { width: VIEWPORT.width, height: 1000 } });
    const page = await context.newPage();
    page.on('dialog', (dialog) => dialog.accept());
    await loginAdmin(page);
    const settingsUrl = `${baseUrl}${MODULE_PATH}settings.php`;
    const byId = Object.fromEntries(adminSteps.map((s) => [s.id, s]));

    await page.goto(settingsUrl);
    await page.waitForSelector('#base_url');
    const keyHint = await page.locator('#integration_key').evaluate((el) => el.value);
    await page.evaluate(() => window.scrollTo(0, 0));
    await maskedShot(page, byId.settings, 'input');
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    await maskedShot(page, byId.settings, 'output');
    observed.push({ id: 'settings', keyFieldEmpty: keyHint === '' });
    if (keyHint !== '') {
        problems.push('settings: the integration key field is not empty');
    }

    await page.evaluate(() => document.getElementById('omnisyn-test-connection').scrollIntoView({ block: 'center' }));
    await maskedShot(page, byId['test-connection'], 'input');
    await page.click('#omnisyn-test-connection');
    await page.waitForFunction(() => document.getElementById('omnisyn-test-result').textContent.trim() !== '', null, { timeout: 30000 }).catch(() => {});
    const connectionText = (await page.locator('#omnisyn-test-result').innerText()).replace(/\s+/g, ' ').trim();
    await maskedShot(page, byId['test-connection'], 'output');
    const connectionOk = !/could not|fault|fail|error/i.test(connectionText) && connectionText !== '';
    observed.push({ id: 'test-connection', text: connectionText, ok: connectionOk });
    log(`test-connection: ${connectionOk ? 'ok' : 'not ok'}: ${connectionText}`);
    if (!connectionOk) {
        problems.push('test-connection: the connection test did not succeed');
    }

    await runFailOpen(browser, page, byId['fail-open'], settingsUrl, patientToken);

    await page.goto(settingsUrl);
    await page.waitForSelector('#omnisyn-reset-confirm', { timeout: 30000 });
    await page.fill('#omnisyn-reset-confirm', RESET_PHRASE);
    await page.evaluate(() => document.getElementById('omnisyn-reset-confirm').scrollIntoView({ block: 'center' }));
    await maskedShot(page, byId['reset-demo'], 'input');
    await Promise.all([
        page.waitForLoadState('load'),
        page.click('#omnisyn-reset-demo-form button[type=submit]'),
    ]);
    await page.waitForTimeout(2500);
    await page.evaluate(() => window.scrollTo(0, 0));
    await shot(page, byId['reset-demo'], 'output');
    const resetText = (await page.locator('body').innerText()).replace(/\s+/g, ' ').trim().slice(0, 400);
    observed.push({ id: 'reset-demo', text: resetText });
    log('reset-demo: done');
    await context.close();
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

async function runFailOpen(browser, page, step, settingsUrl, patientToken) {
    await page.goto(settingsUrl);
    await page.waitForSelector('#base_url', { timeout: 60000 });
    const original = await page.inputValue('#base_url');
    if (original === '') {
        problems.push('fail-open: no base URL is stored, nothing to restore, step skipped');
        return;
    }
    try {
        const saved = await setBaseUrl(page, settingsUrl, CLOSED_PORT_URL);
        if (saved === 0) {
            problems.push('fail-open: the closed-port URL was not saved');
            return;
        }
        // A second admin session for the fee sheet keeps the settings session untouched for the restore below.
        const feeContext = await browser.newContext({ viewport: VIEWPORT });
        try {
            const feePage = await feeContext.newPage();
            await loginAdmin(feePage);
            await openPatient(feePage, patientToken, null);
            const encounterFrame = await newEncounter(feePage, null);
            await openFeeSheet(feePage, encounterFrame, null);
            await runFeeStep(feePage, failOpenProbe(step, patientToken));
        } finally {
            await feeContext.close();
        }
    } finally {
        if (!(await restoreBaseUrl(page, settingsUrl, original))) {
            problems.push('fail-open: the base URL was not restored');
        }
    }
}

function failOpenProbe(step, patientToken) {
    return {
        ...step,
        action: 'save',
        patient: patientToken,
        klass: 'R',
        codes: [{ type: 'CPT4', code: '1B' }],
        panel: { careSetting: 'DAY_SURGERY', gross: '2200' },
        expected: { status: 'skipped', errors: [], saveBlocked: false },
    };
}

async function main() {
    const setup = {
        login: steps.find((s) => s.slug === 'login-picker'),
        search: steps.find((s) => s.slug === 'patient-search'),
        encounter: steps.find((s) => s.slug === 'new-encounter'),
        toolbar: steps.find((s) => s.slug === 'fee-sheet-toolbar'),
    };
    const executable = process.env.PLAYWRIGHT_CHROMIUM_PATH || undefined;
    const browser = await chromium.launch({ executablePath: executable, args: ['--no-sandbox'] });
    try {
        const feeSteps = steps.filter((s) => s.kind === 'fee' || s.kind === 'gap');
        if (runFee) {
            for (const [index, step] of feeSteps.entries()) {
                await runInSession(browser, step, index === 0 ? setup : null);
            }
        }
        const patients = feeSteps.map((s) => s.patient);

        const adminSteps = steps.filter((s) => s.kind === 'admin');
        if (!runAdmin) {
            log('Group F not run: CAPTURE_ONLY=fee.');
        } else if (adminAvailable) {
            await runAdminSteps(browser, adminSteps, patients[0]);
        } else {
            log('Group F skipped: OPENEMR_ADMIN_USER and OPENEMR_ADMIN_PASSWORD are not both set.');
            observed.push({ id: 'group-F', skipped: true });
        }
    } finally {
        await browser.close();
    }
}

try {
    await main();
} catch (error) {
    process.stderr.write(`Capture failed: ${error instanceof Error ? error.message : 'unknown error'}\n`);
    problems.push('the capture stopped before the end');
}

let records = observed;
if (only !== '') {
    // A partial run keeps the records of the part it did not run.
    try {
        const earlier = JSON.parse(readFileSync(join(HERE, 'observed.json'), 'utf8')).observed;
        const ran = new Set(observed.map((r) => r.id));
        records = [...earlier.filter((r) => !ran.has(r.id)), ...observed];
    } catch {
        records = observed;
    }
}
const report = { captured_on: new Date().toISOString().slice(0, 10), observed: records };
writeFileSync(join(HERE, 'observed.json'), JSON.stringify(report, null, 2) + '\n');
log(`observed.json written (${observed.length} records)`);
try {
    statSync(SHOTS);
} catch {
    problems.push('the screenshots folder is missing');
}
if (problems.length > 0) {
    for (const problem of problems) {
        process.stderr.write(`PROBLEM ${problem}\n`);
    }
    process.exit(1);
}
process.exit(0);
