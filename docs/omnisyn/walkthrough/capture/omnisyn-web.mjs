/**
 * Helper for the OmniSyn back-office steps of the walkthrough: Screen 2 (registries), Screen 3 (audit),
 * Screen 4 (claims), Screen 6 (human work queue) and Screen 7 (e-LOG desk). The module has no call for
 * most of these answers, so a person gives them in the OmniSyn web app. Screen 4 is read to show where a check of the
 * module is recorded (group K never uses its decision form); only the insurer steps of group L give a claim decision
 * there (payerVerdictOnClaim), and only the steps of group G decide tasks on Screen 6. Group L also finalises claims (Screen 4 has no
 * finalise control for a claim sent by the module, so finaliseClaimByApi sends the request that Screen 1 sends) and gives the second approval
 * (secondApprovalOnClaim); group K never calls these. Only these web paths may be opened; any other path makes the helper throw
 * before it navigates, and no screenshot is taken while another screen is showing. The web address, the user
 * and the password come from the process environment and are never printed or stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { readFileSync, writeFileSync } from 'node:fs';
import { constants as zlibConstants, deflateSync, inflateSync } from 'node:zlib';
import { maskAndAssertNoSecrets, maskSecretsInPage, secretValues } from './secrets.mjs';
import process from 'node:process';
import { Buffer } from 'node:buffer';

/** The size limit of a picture of the walkthrough (the same 400 KiB that render-readme.mjs enforces; it is never raised). */
export const MAX_PNG_BYTES = 400 * 1024;
const PNG_SIGNATURE = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);
const CRC_TABLE = Array.from({ length: 256 }, (_, n) => {
    let c = n;
    for (let k = 0; k < 8; k++) {
        c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
    }
    return c >>> 0;
});

function crc32(buffer) {
    let c = 0xffffffff;
    for (const byte of buffer) {
        c = CRC_TABLE[(c ^ byte) & 0xff] ^ (c >>> 8);
    }
    return (c ^ 0xffffffff) >>> 0;
}

function pngChunk(type, data) {
    const head = Buffer.alloc(8);
    head.writeUInt32BE(data.length, 0);
    head.write(type, 4, 'latin1');
    const tail = Buffer.alloc(4);
    tail.writeUInt32BE(crc32(Buffer.concat([head.subarray(4), data])), 0);
    return Buffer.concat([head, data, tail]);
}

/**
 * Lossless recompression of a PNG that is larger than the limit: the IDAT chunks are joined, inflated and deflated again at level 9
 * (memLevel 9, the default and the filtered strategy, the smallest result wins), and written as one IDAT; every other chunk is kept.
 * The inflated scanline data before and after must be byte-identical, so the pixels cannot change (it throws otherwise and writes
 * nothing). A file at or under the limit is never touched. Returns null when untouched, else { before, after, over } (bytes; over is
 * true when the file is still larger than the limit). Uses node's zlib only.
 */
export function shrinkPngIfLarge(file, limit = MAX_PNG_BYTES) {
    const bytes = readFileSync(file);
    if (bytes.length <= limit) {
        return null;
    }
    if (!bytes.subarray(0, 8).equals(PNG_SIGNATURE)) {
        throw new Error(`${file} is not a PNG file`);
    }
    const chunks = [];
    for (let offset = 8; offset < bytes.length;) {
        const length = bytes.readUInt32BE(offset);
        chunks.push({ type: bytes.toString('latin1', offset + 4, offset + 8), data: bytes.subarray(offset + 8, offset + 8 + length) });
        offset += 12 + length;
    }
    const raw = inflateSync(Buffer.concat(chunks.filter((c) => c.type === 'IDAT').map((c) => c.data)));
    const candidates = [zlibConstants.Z_DEFAULT_STRATEGY, zlibConstants.Z_FILTERED].map((strategy) => deflateSync(raw, { level: 9, memLevel: 9, strategy }));
    const best = candidates.reduce((a, b) => (b.length < a.length ? b : a));
    if (!inflateSync(best).equals(raw)) {
        throw new Error(`recompressing ${file} did not give the same scanline data`);
    }
    let placed = false;
    const out = [PNG_SIGNATURE];
    for (const chunk of chunks) {
        if (chunk.type !== 'IDAT') {
            out.push(pngChunk(chunk.type, chunk.data));
        } else if (!placed) {
            out.push(pngChunk('IDAT', best));
            placed = true;
        }
    }
    const result = Buffer.concat(out);
    if (result.length >= bytes.length) {
        return { before: bytes.length, after: bytes.length, over: bytes.length > limit };
    }
    writeFileSync(file, result);
    process.stdout.write(`recompressed ${file.split('/').at(-1)}: ${bytes.length} -> ${result.length} bytes\n`);
    return { before: bytes.length, after: result.length, over: result.length > limit };
}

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
        // A user that may sign in through the demo dropdown only (the extra users of group L have no password variable).
        this.dropdownOnly = config.dropdownOnly === true;
        this.viewport = config.viewport;
        this.queueSnapshots = [];
        // Structured answers of the read-only screens 3 and 4, kept as the screens themselves loaded them.
        this.claimsSnapshots = [];
        this.claimDetails = new Map();
        this.auditSnapshots = [];
        this.accessLogSnapshots = [];
        // Requests the page sent that change something on the OmniSyn side; a decision is one of them.
        this.writes = [];
        // Sign-ins after the first one (the session of the role ran out), and the sign-in requests themselves: an authentication
        // request is not a write to a claim, so it is kept out of `writes`.
        this.reLoginLog = [];
        // Sign-outs the page itself sent (the idle guard of the web app posts /auth/logout after the idle time of the role).
        this.signOutLog = [];
        this.authRequests = 0;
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
                const path = new URL(request.url()).pathname;
                if (request.method() === 'POST' && /^(\/api)?\/auth\/login$/.test(path)) {
                    this.authRequests += 1;
                    return;
                }
                if (request.method() === 'POST' && /^(\/api)?\/auth\/logout$/.test(path)) {
                    this.signOutLog.push(this.user);
                    return;
                }
                this.writes.push({ method: request.method(), path });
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
        // OmniSyn signs a user out after the idle time of the role (UI inactivity; API calls do not count). A page that lands
        // on the login screen gets one new sign-in of the same user and is opened again.
        if (url.pathname !== '/login' && this.onLoginPage()) {
            await this.reLogin();
            await this.page.goto(url.href);
            await this.page.waitForLoadState('load');
            if (this.onLoginPage()) {
                throw new Error(`OmniSyn web: ${this.user} is signed out again right after a new sign-in (opening ${url.pathname})`);
            }
        }
    }

    /** Signs the same user in again after OmniSyn ended the session (idle sign-out) and records it. */
    async reLogin() {
        this.reLoginLog.push(this.user);
        await this.login();
    }

    /** The number of sign-ins after the first one since `beginReadOnly` (the idle sign-out of the role ended the session). */
    reLoginsSince() {
        return this.reLoginLog.length - (this.reLoginsFrom ?? 0);
    }

    /** The users whose page sent a sign-out request (idle guard) since `beginReadOnly`; not a write to a claim, so not in `writes`. */
    signOutsSince() {
        return this.signOutLog.slice(this.signOutsFrom ?? 0);
    }

    /** True when the page shows the login screen. */
    onLoginPage() {
        return new URL(this.page.url()).pathname.startsWith('/login');
    }

    /**
     * One API request through the browser context (sent with the session cookie, not counted as page activity). On HTTP 401
     * the session has run out (idle sign-out of the role): the same user signs in again and the request is sent once more;
     * a second 401 stops with a message naming the user. `send` is called with the request API of the context.
     */
    async apiRequest(send) {
        let response = await send(this.context.request);
        if (response.status() === 401) {
            await this.reLogin();
            response = await send(this.context.request);
            if (response.status() === 401) {
                throw new Error(`OmniSyn web: the session of ${this.user} was refused (HTTP 401) again right after a new sign-in`);
            }
        }
        return response;
    }

    /** Signs in with the demo-user dropdown if the stack shows it, else with the user and password from the environment. */
    async login() {
        await this.goto('/login');
        const dropdown = this.page.locator('main select');
        await this.page.waitForSelector('main input', { timeout: 30000 });
        // The demo users are loaded after the page renders: wait until the dropdown holds more than its empty placeholder.
        await this.page.waitForFunction(() => (document.querySelector('main select')?.options.length ?? 0) > 1, null, { timeout: 15000 }).catch(() => {});
        if (this.user === '') {
            throw new Error('OmniSyn web: OMNISYN_WEB_USER is not set');
        }
        if ((await dropdown.count()) > 0 && (await dropdown.locator(`option[value="${this.user}"]`).count()) > 0) {
            await dropdown.selectOption(this.user);
        } else if (this.dropdownOnly) {
            throw new Error(`OmniSyn web: the demo user ${this.user} is not offered in the demo dropdown of the login page (it signs in through the dropdown only, there is no password variable for it)`);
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
        await maskAndAssertNoSecrets(this.page, values, stepId);
        await this.page.screenshot({ path: file });
        const shrunk = shrinkPngIfLarge(file);
        if (shrunk !== null && shrunk.over) {
            throw new Error(`OmniSyn web: the picture ${file.split('/').at(-1)} is ${shrunk.after} bytes after lossless recompression, over the ${MAX_PNG_BYTES} byte limit`);
        }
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

    /** The textContent of the first match, whitespace collapsed (not innerText: it follows CSS text-transform, so the case would depend on the style). */
    async rawText(selector) {
        const raw = await this.page.locator(selector).first().textContent().catch(() => null);
        return (raw ?? '').replace(/\s+/g, ' ').trim();
    }

    /**
     * The figures of the Screen 6 tile row as the page shows them: the pending tile (text), the "Decided, last N days" tile as a number
     * with its window N as a number (both parsed from digits; a text that is not digits throws, so the step reports a PROBLEM and never
     * records null), and the held value breakdown (text). Waits for the tile row (it loads its own answer after the queue).
     */
    async queueKpis() {
        await this.page.waitForSelector('[data-testid=s6-kpis]', { timeout: 30000 });
        const decidedTile = '[role=group][aria-label="Decided in the window"]';
        const label = await this.rawText(`${decidedTile} .b-kpi-label`);
        const window = /last\s+(\d+)\s+days/i.exec(label);
        const decidedText = await this.rawText(`${decidedTile} .b-kpi-value`);
        if (window === null) {
            throw new Error(`OmniSyn web: the "Decided" tile label "${label}" does not name the window in days ("last N days"), so the window cannot be read`);
        }
        if (!/^\d+$/.test(decidedText)) {
            throw new Error(`OmniSyn web: the "Decided" tile reads "${decidedText}", which is not a count of digits`);
        }
        return {
            pendingDecisions: await this.rawText('[data-testid=s6-pending]'),
            decidedInWindow: Number(decidedText),
            decidedLabel: label,
            windowDays: Number(window[1]),
            heldBreakdown: await this.rawText('[data-testid=s6-held-breakdown]'),
        };
    }

    /** The text of the first paragraph of the page that equals `message` once whitespace is collapsed ('' when there is none): an empty-state note. */
    async emptyNote(message) {
        const found = await this.page.$$eval('p', (nodes, wanted) => nodes.map((n) => (n.textContent ?? '').replace(/\s+/g, ' ').trim()).find((t) => t === wanted) ?? '', message);
        return found;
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
        this.reLoginsFrom = this.reLoginLog.length;
        this.signOutsFrom = this.signOutLog.length;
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
        try {
            await this.page.waitForSelector('#s4-claim-h', { timeout: 30000 });
        } catch (error) {
            // The sign-out of an idle session can come after the load (the page asks the API, gets 401 and shows the login).
            if (!this.onLoginPage()) {
                throw error;
            }
            await this.reLogin();
            await this.goto(`/claims/${encodeURIComponent(claimRef)}`);
            await this.page.waitForSelector('#s4-claim-h', { timeout: 30000 });
        }
        await this.page.waitForFunction((ref) => (document.body.innerText ?? '').includes(ref), claimRef, { timeout: 30000 });
        await this.page.waitForTimeout(800);
        const detail = this.claimDetails.get(claimRef);
        if (detail === undefined) {
            throw new Error(`OmniSyn web: the claim ${claimRef} was not loaded`);
        }
        return detail;
    }

    // ---- Screen 4, the insurer's decision on one claim (group L only; group K never calls these) ----

    /** True when the page of a claim shows the decision form, which depends on the state of the claim and on the capability of the signed-in user. */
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
            const life = this.claimDetails.get(claimRef)?.lifecycle;
            const decide = Array.isArray(life?.allowed_next) ? life.allowed_next.find((entry) => entry.action === 'DECIDE') : undefined;
            const why = decide === undefined ? 'the claim carries no DECIDE entry' : decide.enabled === true ? 'DECIDE is enabled for the signed-in user, but the page shows no form' : `DECIDE is disabled (${String(decide.reason ?? 'no reason given')})`;
            throw new Error(`OmniSyn web: the page of ${claimRef} shows no decision form: the claim is ${life?.state ?? 'of unknown lifecycle state'}, ${why}`);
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

    // ---- OmniSyn claim lifecycle (group L only; group K never calls these) ----

    /**
     * Reads one claim as the API answers it for the signed-in session (a GET, no page, no picture). Used before any write to
     * check the lifecycle state and what the session may do next. Returns the claim body.
     */
    async readClaimRecord(claimRef) {
        const target = this.apiUrl(`/api/claims/${encodeURIComponent(claimRef)}`);
        const response = await this.apiRequest((request) => request.get(target));
        if (!response.ok()) {
            throw new Error(`OmniSyn web: the claim ${claimRef} could not be read (HTTP ${response.status()})`);
        }
        return response.json();
    }

    /** The absolute URL of an API path on the OmniSyn web origin (the web app proxies /api); anything else is refused. */
    apiUrl(path) {
        const url = new URL(path, this.baseUrl);
        if (url.origin !== new URL(this.baseUrl).origin || !/^\/api\/claims\/[^/]+(\/finalise)?$/.test(url.pathname)) {
            throw new Error(`OmniSyn web: the API path ${url.pathname} is not one the walkthrough calls`);
        }
        return url.href;
    }

    /**
     * Finalises a claim as the signed-in user: the request the Finalise button of Screen 1 sends, because the page of a claim
     * on Screen 4 has no such control. POST /api/claims/<ref>/finalise, body {}, the CSRF header and the session cookie.
     * Returns { status, body }; the caller checks the answer. Counted by the caller, not by the page request log.
     */
    async finaliseClaimByApi(claimRef) {
        const target = this.apiUrl(`/api/claims/${encodeURIComponent(claimRef)}/finalise`);
        const response = await this.apiRequest((request) => request.post(target, {
            data: {},
            headers: { 'x-omnisyn-csrf': '1', 'content-type': 'application/json' },
        }));
        const body = await response.json().catch(() => null);
        return { status: response.status(), body };
    }

    /** True when the page of the open claim shows the Second approval card. */
    async hasSecondApprovalCard() {
        return (await this.page.locator('[data-testid=s4-second-approval]').count()) > 0;
    }

    /** The first decider's name as the Second approval card shows it ('' when the card is not there). */
    async firstDeciderShown() {
        return this.text('[data-testid=s4-first-decider]');
    }

    /** Requests that gave a second approval since `beginReadOnly`. */
    secondApprovalsSince() {
        return this.writes.slice(this.readOnlyFrom ?? 0).filter((w) => /\/second-approval$/.test(w.path)).length;
    }

    /**
     * On the open claim page, types the reason in the Second approval card, presses "Confirm" and waits for the answer of
     * POST /api/claims/<ref>/second-approval. Returns what OmniSyn answered. Throws when the form is missing, OmniSyn
     * refuses, or the answer carries no audit reference.
     */
    async secondApprovalOnClaim(claimRef, reason) {
        const group = this.page.locator('[role=group][aria-labelledby="s4-second-h"]');
        if ((await group.count()) === 0) {
            throw new Error(`OmniSyn web: the Second approval card of ${claimRef} offers no form to ${this.user} (nothing was posted)`);
        }
        const button = group.getByRole('button', { name: 'Confirm', exact: true });
        if ((await button.count()) !== 1) {
            throw new Error(`OmniSyn web: the Second approval card of ${claimRef} has no single Confirm button`);
        }
        await group.locator('textarea').fill(reason);
        const posted = this.page.waitForResponse(
            (response) => response.request().method() === 'POST' && decodeURIComponent(new URL(response.url()).pathname) === `/api/claims/${claimRef}/second-approval`,
            { timeout: 20000 },
        );
        await button.click();
        let response;
        try {
            response = await posted;
        } catch {
            throw new Error(`OmniSyn web: no answer to the second approval on ${claimRef} within 20 s`);
        }
        if (!response.ok()) {
            throw new Error(`OmniSyn web: OmniSyn refused the second approval on ${claimRef} (HTTP ${response.status()})`);
        }
        const body = await response.json();
        if (typeof body.audit_ref !== 'string' || body.audit_ref === '') {
            throw new Error(`OmniSyn web: the answer to the second approval on ${claimRef} carries no audit reference`);
        }
        return { decision: body.decision, reason: body.reason, decidedBy: body.decided_by, decidedAt: body.decided_at, auditRef: body.audit_ref, state: body.state };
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
