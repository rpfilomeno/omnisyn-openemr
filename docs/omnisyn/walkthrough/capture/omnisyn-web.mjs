/**
 * Helper for the OmniSyn back-office steps of the walkthrough: Screen 2 (registries), Screen 3 (audit),
 * Screen 4 (claims), Screen 6 (human work queue) and Screen 7 (e-LOG desk). The module has no call for
 * most of these answers, so a person gives them in the OmniSyn web app. Screen 4 is read to show where a check of the
 * module is recorded (group K never uses its decision form); only the insurer steps of group L give a claim decision
 * there (payerVerdictOnClaim), and only the steps of group G decide tasks on Screen 6. Only these web paths may be opened; any other path makes the helper throw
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
export const ALLOWED_PATHS = ['/login', '/registries', '/audit', '/queue', '/elog', '/claims'];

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
        // Structured answers of the read-only screens 3 and 4, kept as the screens themselves loaded them.
        this.claimsSnapshots = [];
        this.claimDetails = new Map();
        this.auditSnapshots = [];
        this.accessLogSnapshots = [];
        // Requests the page sent that change something on the OmniSyn side; a decision is one of them.
        this.writes = [];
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
            if (response.request().method() !== 'GET') {
                return;
            }
            const path = new URL(response.url()).pathname;
            if (response.url().includes('/api/hitl/queue')) {
                response.json().then((body) => {
                    if (Array.isArray(body.tasks)) {
                        this.queueSnapshots.push(body.tasks);
                    }
                }).catch(() => {});
            } else if (path === '/api/claims') {
                response.json().then((body) => {
                    if (Array.isArray(body.claims)) {
                        this.claimsSnapshots.push({ claims: body.claims, total: body.total === undefined ? null : Number(body.total) });
                    }
                }).catch(() => {});
            } else if (path.startsWith('/api/claims/')) {
                response.json().then((body) => {
                    if (typeof body.claim_ref === 'string') {
                        this.claimDetails.set(body.claim_ref, body);
                    }
                }).catch(() => {});
            } else if (path === '/api/audit') {
                response.json().then((body) => {
                    if (Array.isArray(body.rows)) {
                        this.auditSnapshots.push(body.rows);
                    }
                }).catch(() => {});
            } else if (path === '/api/access-log') {
                response.json().then((body) => {
                    if (Array.isArray(body.rows)) {
                        this.accessLogSnapshots.push(body.rows);
                    }
                }).catch(() => {});
            }
        });
        this.page.on('request', (request) => {
            if (request.method() !== 'GET' && request.method() !== 'HEAD' && request.method() !== 'OPTIONS') {
                this.writes.push({ method: request.method(), path: new URL(request.url()).pathname });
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

    /** The pending task of an accident reference (and of one task reference, when given), read from the queue answer the screen itself loaded. */
    async findTask(accidentRef, timeoutMs = 30000, taskRef = null) {
        const end = Date.now() + timeoutMs;
        while (Date.now() < end) {
            const latest = this.queueSnapshots.at(-1) ?? [];
            const hit = latest.find((task) => task.accident_ref === accidentRef && (taskRef === null || task.task_ref === taskRef));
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

    /** The pending tasks of the last answer of the queue, once the screen has loaded one (null when none arrives in time). */
    async pendingTasks(timeoutMs = 30000) {
        const end = Date.now() + timeoutMs;
        while (Date.now() < end) {
            if (this.queueSnapshots.length > 0) {
                return this.queueSnapshots.at(-1);
            }
            await this.page.waitForTimeout(500);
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

    /** Opens the audit trail; pageSize (10, 25, 50 or 100) sets the page size key of its URL (the screen shows 10 rows by default). */
    async openAudit(pageSize = null) {
        await this.goto(pageSize === null ? '/audit' : `/audit?audit.size=${pageSize}`);
        await this.page.waitForFunction(() => document.querySelector('h1')?.textContent?.includes('Audit'), null, { timeout: 30000 });
        await this.page.waitForTimeout(2500);
    }

    // ---- Read only helpers of the trail (group K): nothing here posts a form or a decision ----

    /** Starts counting the requests that change something; the count of decisions since then is `decisionsSince`. */
    beginReadOnly() {
        this.readOnlyFrom = this.writes.length;
    }

    /** Requests that decide or adjudicate (the claim decision and the Screen 6 decision) since `beginReadOnly`. */
    decisionsSince() {
        return this.writes.slice(this.readOnlyFrom ?? 0).filter((w) => /decision|decide|adjudicat/i.test(w.path)).length;
    }

    /** Any non-read request since `beginReadOnly`, as paths only. */
    writesSince() {
        return this.writes.slice(this.readOnlyFrom ?? 0).map((w) => `${w.method} ${w.path}`);
    }

    /** Waits until the data table of the page is not busy any more (the list answered for the search or filter). */
    async settleList() {
        await this.page.waitForTimeout(700);
        await this.page.waitForFunction(() => document.querySelector('.dt[aria-busy="true"]') === null, null, { timeout: 30000 });
        await this.page.waitForTimeout(400);
    }

    // ---- Screen 4, the claims (read only) ----

    /** Opens the claim queue; pageSize (10, 25, 50 or 100) sets the page size key of its URL (the screen shows 10 rows by default). */
    async openClaims(pageSize = null) {
        this.claimsSnapshots = [];
        await this.goto(pageSize === null ? '/claims' : `/claims?claims.size=${pageSize}`);
        await this.page.waitForFunction(() => document.querySelector('h1')?.textContent?.includes('Claims Decision Engine'), null, { timeout: 30000 });
        await this.page.waitForSelector('table.dt-table, .dt-empty, p', { timeout: 30000 });
        await this.settleList();
        if (this.claimsSnapshots.length === 0) {
            throw new Error('OmniSyn web: the claim queue was not loaded (no answer of the claims list was seen)');
        }
    }

    /** Types into the search box of the claim queue (claim reference or member token) and waits for the list. */
    async searchClaim(text) {
        const box = this.page.locator('[role=search][aria-label="Find in claims"] input[type=search]');
        if ((await box.count()) === 0) {
            throw new Error('OmniSyn web: the claim queue has no search box');
        }
        await box.fill(text);
        await this.settleList();
    }

    /** Sets one of the claim queue filters (by its label, for example "Source") and waits for the list. */
    async filterClaims(label, value) {
        const select = this.page.getByLabel(label, { exact: true });
        if ((await select.count()) !== 1) {
            throw new Error(`OmniSyn web: the claim queue has no single filter labelled ${label}`);
        }
        await select.selectOption(value);
        await this.settleList();
    }

    /** The claims of the last answer of the claim queue, as the screen loaded them. */
    latestClaims() {
        return this.claimsSnapshots.at(-1)?.claims ?? [];
    }

    /** Opens `/claims/<ref>` (a read only page) and returns the stored claim as the screen loaded it. */
    async openClaim(claimRef) {
        this.claimDetails.delete(claimRef);
        await this.goto(`/claims/${encodeURIComponent(claimRef)}`);
        await this.page.waitForSelector('#s4-claim-h', { timeout: 30000 });
        await this.page.waitForFunction((ref) => (document.body.innerText ?? '').includes(ref), claimRef, { timeout: 30000 });
        await this.page.waitForTimeout(800);
        const detail = this.claimDetails.get(claimRef);
        if (detail === undefined) {
            throw new Error(`OmniSyn web: the claim ${claimRef} was not loaded`);
        }
        return detail;
    }

    // ---- Screen 4, the insurer's decision on one claim (group L only; group K never calls these) ----

    /** True when the page of a claim shows the decision form, which needs the capability s4.adjudicate. */
    async hasVerdictControls() {
        return (await this.page.locator('[role=group][aria-labelledby="s4-decide-h"]').count()) > 0;
    }

    /** The names of the decision buttons the claim page offers (Approve is not offered while the accident is unresolved). */
    async verdictButtons() {
        return this.page.locator('[role=group][aria-labelledby="s4-decide-h"] button').allInnerTexts().then((names) => names.map((n) => n.trim()));
    }

    /**
     * Types the reason, presses the named button of the decision form of the claim page that is open ("Approve",
     * "Hold for review" or "Decline") and waits for the answer of POST /api/claims/<ref>/decision and for the
     * "Recorded decision" text of the page. Returns what OmniSyn answered. Throws when the form or the button is not
     * there, when OmniSyn refuses the decision or when the page does not show the recorded decision.
     */
    async payerVerdictOnClaim(claimRef, buttonName, reason) {
        const group = this.page.locator('[role=group][aria-labelledby="s4-decide-h"]');
        if ((await group.count()) === 0) {
            throw new Error(`OmniSyn web: the page of ${claimRef} shows no decision form (does the signed-in role hold s4.adjudicate?)`);
        }
        const button = group.getByRole('button', { name: buttonName, exact: true });
        if ((await button.count()) !== 1) {
            throw new Error(`OmniSyn web: the decision form of ${claimRef} has no single button "${buttonName}" (buttons: ${(await this.verdictButtons()).join(', ')})`);
        }
        await group.locator('textarea').fill(reason);
        const posted = this.page.waitForResponse(
            (response) => response.request().method() === 'POST' && decodeURIComponent(new URL(response.url()).pathname) === `/api/claims/${claimRef}/decision`,
            { timeout: 20000 },
        );
        await button.click();
        let response;
        try {
            response = await posted;
        } catch {
            throw new Error(`OmniSyn web: no answer to the decision on ${claimRef} within 20 s`);
        }
        if (!response.ok()) {
            throw new Error(`OmniSyn web: OmniSyn refused the decision "${buttonName}" on ${claimRef} (HTTP ${response.status()})`);
        }
        const body = await response.json();
        if (typeof body.audit_ref !== 'string' || body.audit_ref === '') {
            throw new Error(`OmniSyn web: the answer to the decision on ${claimRef} carries no audit reference`);
        }
        try {
            await this.page.waitForFunction(
                (ref) => (document.querySelector('[data-testid=s4-recorded]')?.textContent ?? '').includes(ref),
                body.audit_ref,
                { timeout: 20000 },
            );
        } catch {
            throw new Error(`OmniSyn web: the page of ${claimRef} does not show the recorded decision (${body.audit_ref}) after the decision`);
        }
        const recordedText = (await this.page.locator('[data-testid=s4-recorded]').first().innerText()).replace(/\s+/g, ' ').trim();
        return { decision: body.decision, reason: body.reason, decidedBy: body.decided_by, decidedAt: body.decided_at, auditRef: body.audit_ref, recordedText };
    }

    // ---- Screen 7, read only figures without a picture ----

    /** The pending requests text and the number of episode rows of the e-LOG desk. Opens the screen, takes no picture. */
    async elogFigures() {
        await this.openElog();
        const pending = await this.text('[data-testid=s7-pending]');
        const episodes = await this.page.locator('#s7-episodes-h').locator('xpath=ancestor::section[1]').locator('tbody tr').count();
        return { pendingRequests: pending, episodeRows: episodes };
    }

    // ---- Screen 3, rows of the audit table (read only) ----

    /** Sets one of the audit filters (by its label, for example "Action") and waits for the list. */
    async filterAudit(label, value) {
        const select = this.page.getByLabel(label, { exact: true });
        if ((await select.count()) !== 1) {
            throw new Error(`OmniSyn web: the audit trail has no single filter labelled ${label}`);
        }
        await select.selectOption(value);
        await this.settleList();
    }

    latestAuditRows() {
        return this.auditSnapshots.at(-1) ?? [];
    }

    latestAccessLog() {
        return this.accessLogSnapshots.at(-1) ?? null;
    }
}
