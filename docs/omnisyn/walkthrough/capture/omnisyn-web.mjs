/**
 * Helper for the OmniSyn back-office steps of the walkthrough: Screen 2 (registries), Screen 3 (audit),
 * Screen 6 (human work queue) and Screen 7 (e-LOG desk). The module has no call for these answers, so a person
 * gives them in the OmniSyn web app. Only these web paths may be opened; any other path makes the helper throw
 * before it navigates, and no screenshot is taken while another screen is showing. The web address, the user
 * and the password come from the process environment and are never printed or stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { assertNoSecrets, maskSecretsInPage, secretValues } from './secrets.mjs';

/** The only OmniSyn web paths the walkthrough opens. */
export const ALLOWED_PATHS = ['/login', '/registries', '/audit', '/queue', '/elog'];

export function isAllowedPath(pathname) {
    return ALLOWED_PATHS.some((allowed) => pathname === allowed || pathname.startsWith(`${allowed}/`));
}

/** Throws unless the URL is on the OmniSyn web origin and its path is in the allow-list. */
export function assertAllowedUrl(urlText, baseUrl) {
    const url = new URL(urlText, baseUrl);
    if (url.origin !== new URL(baseUrl).origin) {
        throw new Error('OmniSyn web: navigation outside the OmniSyn web origin refused');
    }
    if (!isAllowedPath(url.pathname)) {
        throw new Error(`OmniSyn web: the path ${url.pathname} is not in the walkthrough allow-list (${ALLOWED_PATHS.join(', ')})`);
    }
    return url;
}

export class OmniSynWeb {
    constructor(browser, config) {
        this.browser = browser;
        this.baseUrl = config.baseUrl.replace(/\/+$/, '');
        this.user = config.user;
        this.password = config.password;
        this.viewport = config.viewport;
        this.queueSnapshots = [];
        this.context = null;
        this.page = null;
    }

    async start() {
        this.context = await this.browser.newContext({ viewport: this.viewport });
        const origin = new URL(this.baseUrl).origin;
        // A redirect after the login may point at a screen the walkthrough never opens: that load is cancelled.
        await this.context.route('**/*', (route) => {
            const request = route.request();
            if (request.isNavigationRequest() && request.url().startsWith(origin) && !isAllowedPath(new URL(request.url()).pathname)) {
                return route.abort();
            }
            return route.continue();
        });
        this.page = await this.context.newPage();
        this.page.on('response', (response) => {
            if (response.request().method() === 'GET' && response.url().includes('/api/hitl/queue')) {
                response.json().then((body) => {
                    if (Array.isArray(body.tasks)) {
                        this.queueSnapshots.push(body.tasks);
                    }
                }).catch(() => {});
            }
        });
        await this.login();
    }

    async close() {
        if (this.context) {
            await this.context.close();
        }
    }

    async goto(path) {
        const url = assertAllowedUrl(path, this.baseUrl);
        await this.page.goto(url.href);
        await this.page.waitForLoadState('load');
    }

    /** Signs in with the demo-user dropdown if the stack shows it, else with the user and password from the environment. */
    async login() {
        await this.goto('/login');
        const dropdown = this.page.locator('main select');
        await this.page.waitForSelector('main input', { timeout: 30000 });
        if (this.user === '') {
            throw new Error('OmniSyn web: OMNISYN_WEB_USER is not set');
        }
        if ((await dropdown.count()) > 0 && (await dropdown.locator(`option[value="${this.user}"]`).count()) > 0) {
            await dropdown.selectOption(this.user);
        } else {
            if (this.password === '') {
                throw new Error('OmniSyn web: no demo dropdown on the login page and OMNISYN_WEB_PASSWORD is not set');
            }
            await this.page.fill('input[autocomplete=username]', this.user);
            await this.page.fill('input[autocomplete=current-password]', this.password);
        }
        await this.page.click('button[type=submit]');
        await this.page.waitForFunction(() => !window.location.pathname.startsWith('/login'), null, { timeout: 30000 });
        await this.page.waitForTimeout(1000);
    }

    /** Fails unless the page shows an allow-listed screen: a screenshot is never taken elsewhere. */
    assertAllowedView() {
        assertAllowedUrl(this.page.url(), this.baseUrl);
    }

    /** Masks any secret value on the page (the e-LOG and audit lists print the integration id), then takes the shot. */
    async shot(file, stepId) {
        this.assertAllowedView();
        const values = secretValues();
        await maskSecretsInPage(this.page, values);
        await assertNoSecrets(this.page, values, stepId);
        await this.page.screenshot({ path: file });
    }

    async text(selector) {
        const raw = await this.page.locator(selector).first().innerText().catch(() => '');
        return raw.replace(/\s+/g, ' ').trim();
    }

    async maskedText(selector, limit = 600) {
        await maskSecretsInPage(this.page, secretValues());
        return (await this.text(selector)).slice(0, limit);
    }

    // ---- Screen 6, the human work queue ----

    async openQueue() {
        this.queueSnapshots = [];
        await this.goto('/queue');
        await this.page.waitForSelector('h1', { timeout: 30000 });
        await this.page.waitForFunction(() => document.querySelector('h1')?.textContent?.includes('Work Queue'), null, { timeout: 30000 });
    }

    /** The pending task of an accident reference, read from the queue answer the screen itself loaded. */
    async findTask(accidentRef, timeoutMs = 30000) {
        const end = Date.now() + timeoutMs;
        while (Date.now() < end) {
            const latest = this.queueSnapshots.at(-1) ?? [];
            const hit = latest.find((task) => task.accident_ref === accidentRef);
            if (hit) {
                return {
                    taskRef: hit.task_ref,
                    taskType: hit.task_type,
                    patient: hit.patient_token,
                    accidentStatus: hit.accident_status ?? null,
                };
            }
            await this.page.waitForTimeout(1000);
        }
        return null;
    }

    async selectTask(taskRef) {
        await this.page.locator(`button[aria-label$=": ${taskRef}"]`).first().click();
        await this.page.waitForFunction((ref) => document.getElementById('s6-detail-h')?.textContent?.includes(ref), taskRef, { timeout: 15000 });
        await this.page.locator('#s6-detail-h').scrollIntoViewIfNeeded();
    }

    /** True when the signed-in role may decide the task (the decision form is there). */
    async canDecide(taskRef) {
        return (await this.page.locator(`form[aria-label="Decide ${taskRef}"]`).count()) > 0;
    }

    async writeReason(taskRef, reason) {
        await this.page.locator(`form[aria-label="Decide ${taskRef}"] textarea`).fill(reason);
    }

    /**
     * Presses the named decision button and waits for a "Recorded" notice that names THIS task; returns its text.
     * A notice left by an earlier decision stays on the page until the screen replaces it, so a notice that does
     * not name the task is never accepted: the step fails when no such notice appears.
     */
    async decide(taskRef, answer) {
        await this.page.locator(`form[aria-label="Decide ${taskRef}"]`).getByRole('button', { name: answer, exact: true }).click();
        try {
            await this.page.waitForFunction(
                (ref) => [...document.querySelectorAll('[data-testid=s6-decided]')].some((n) => (n.textContent ?? '').includes(ref)),
                taskRef,
                { timeout: 20000 },
            );
        } catch {
            throw new Error(`OmniSyn web: no "Recorded" notice naming the task ${taskRef} appeared after the decision`);
        }
        const text = await this.page.locator('[data-testid=s6-decided]', { hasText: taskRef }).first().innerText();
        return text.replace(/\s+/g, ' ').trim();
    }

    // ---- Screen 2, external registries ----

    async openRegistries(patientToken) {
        await this.goto('/registries');
        await this.page.waitForSelector('#s2-patient option', { state: 'attached', timeout: 30000 });
        await this.page.selectOption('#s2-patient', { value: patientToken }).catch(async () => {
            const value = await this.page.$$eval('#s2-patient option', (options, token) => options.find((o) => o.textContent.startsWith(token))?.value ?? '', patientToken);
            if (value === '') {
                throw new Error(`OmniSyn web: patient ${patientToken} is not in the registries picker`);
            }
            await this.page.selectOption('#s2-patient', value);
        });
        await this.page.waitForSelector('#s2-acc-h', { timeout: 30000 });
        await this.page.waitForTimeout(800);
    }

    /** The accident records the Screen 2 card shows: reference, status, cap, drawn. */
    async accidentRecords() {
        return this.page.$$eval('dl[aria-label^="Accident "]', (lists) => lists.map((dl) => {
            const read = (label) => {
                const dt = [...dl.querySelectorAll('dt')].find((e) => e.textContent.trim() === label);
                return dt && dt.nextElementSibling ? dt.nextElementSibling.textContent.replace(/\s+/g, ' ').trim() : null;
            };
            return {
                ref: read('Accident'),
                status: read('Status'),
                cap: read('Cap'),
                drawn: read('Drawn'),
                remaining: read('Remaining cap'),
                daysElapsed: read('Days elapsed'),
            };
        }));
    }

    async scrollTo(selector) {
        await this.page.locator(selector).first().scrollIntoViewIfNeeded();
        await this.page.evaluate((sel) => document.querySelector(sel)?.scrollIntoView({ block: 'start' }), selector);
        await this.page.waitForTimeout(400);
    }

    // ---- Screen 7, the e-LOG payer desk ----

    async openElog() {
        await this.goto('/elog');
        await this.page.waitForFunction(() => document.querySelector('h1')?.textContent?.includes('e-LOG'), null, { timeout: 30000 });
        await this.page.waitForSelector('#s7-episodes-h', { timeout: 30000 });
        await this.page.waitForTimeout(800);
    }

    // ---- Screen 3, governance and audit ----

    async openAudit() {
        await this.goto('/audit');
        await this.page.waitForFunction(() => document.querySelector('h1')?.textContent?.includes('Audit'), null, { timeout: 30000 });
        await this.page.waitForTimeout(2500);
    }
}
