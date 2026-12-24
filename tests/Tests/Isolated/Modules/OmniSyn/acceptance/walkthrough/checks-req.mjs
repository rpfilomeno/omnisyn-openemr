/**
 * Acceptance checks for the review round on group L: lifecycle basis, README honesty about the source of the group L
 * expectations, the users and permissions of the lifecycle, capture.mjs --check on an emptied basis, and the retry
 * behaviour of maskAndAssertNoSecrets. Plain Node, no dependencies; scratch files go under tmp/.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { CAPTURE, REPO, README, text, scenarioSteps } from './lib.mjs';

const res = () => ({ fails: [], notes: [] });

/** Requirement A. */
export function r_a_basis() {
    const r = res();
    const fees = scenarioSteps().filter((s) => s.kind === 'fee' && s.lifecycle !== undefined && s.lifecycle !== null);
    if (fees.length === 0) {
        r.fails.push('no fee row with a lifecycle found');
    }
    for (const f of fees) {
        const b = f.lifecycle.basis;
        if (typeof b !== 'string' || b.trim() === '') {
            r.fails.push(`${f.id}: lifecycle.basis is not a non-empty string`);
            continue;
        }
        if (/CLM-\d+/.test(b)) {
            r.fails.push(`${f.id}: lifecycle.basis holds a run-specific claim reference`);
        }
        if (/not observed/i.test(b)) {
            r.fails.push(`${f.id}: lifecycle.basis contains "not observed"`);
        }
    }
    r.notes.push(`${fees.length} fee rows with a lifecycle`);
    return r;
}

function groupL() {
    const src = text(README);
    const lines = src.split('\n');
    const out = [];
    let on = false;
    for (const line of lines) {
        if (/^## /.test(line)) {
            on = /^## L\./.test(line);
            continue;
        }
        if (on) {
            out.push(line);
        }
    }
    return out.join('\n');
}

/** Requirement B. */
export function r_b_readme_sources() {
    const r = res();
    const src = text(README);
    const l = groupL();
    if (l === '') {
        r.fails.push('README has no "## L." section');
    }
    const liveRun = /taken from, or confirmed on, a live run/i;
    const repeat = /repeatab|repeat(ed|s)?\b|reproducib/i;
    const indep = /independent/i;
    const para = (re) => src.split(/\n\s*\n/).some((p) => liveRun.test(p) && re.test(p) && /group L|expectation/i.test(p));
    if (!para(indep)) {
        r.fails.push('README does not say the group L expectations came from a live run and that the match is not an independent derivation');
    }
    if (!para(repeat)) {
        r.fails.push('README does not say the comparison shows repeatability');
    }
    const kStack = src.split(/\n\s*\n/).some((p) => /group K/i.test(p) && /claim reference/i.test(p) && /(different|another|separate|other) (OmniSyn )?(stack|run)/i.test(p));
    if (!kStack) {
        r.fails.push('README does not say group K claim references come from a different stack than the other groups');
    }
    return r;
}

/** Requirement C. */
export function r_c_users_permissions() {
    const r = res();
    const l = groupL();
    for (const [user, perm, what] of [
        ['clerk.tan', 'claim.finalise', 'finalising'],
        ['superuser.sg', 's4.adjudicate', 'the first decision'],
        ['senior.lee', 'claim.decide.second', 'the second approval'],
    ]) {
        for (const t of [user, perm]) {
            if (!l.includes(t)) {
                r.fails.push(`group L text does not name ${t} (${what})`);
            }
        }
        const near = l.split(/\n\s*\n/).some((p) => p.includes(user) && p.includes(perm));
        if (!near && l.includes(user) && l.includes(perm)) {
            r.fails.push(`group L text names ${user} and ${perm} but never in one paragraph`);
        }
    }
    return r;
}

/** Requirement D: capture.mjs --check on a temp copy with an emptied basis. */
export function r_d_check_fails_on_empty_basis() {
    const r = res();
    const scratch = mkdtempSync(join(REPO, 'tmp', 'tester-walkthrough-'));
    try {
        const walk = join(scratch, 'docs', 'omnisyn', 'walkthrough');
        mkdirSync(walk, { recursive: true });
        cpSync(CAPTURE, join(walk, 'capture'), { recursive: true, dereference: false });
        // capture.mjs reads demo data relative to ../../../../interface/...; link the module in the scratch tree.
        mkdirSync(join(scratch, 'interface', 'modules', 'custom_modules'), { recursive: true });
        symlinkSync(join(REPO, 'interface', 'modules', 'custom_modules', 'oe-module-omnisyn'), join(scratch, 'interface', 'modules', 'custom_modules', 'oe-module-omnisyn'));
        const cap = join(walk, 'capture');
        const run = () => spawnSync('node', [join(cap, 'capture.mjs'), '--check'], { encoding: 'utf8', cwd: cap });
        const base = run();
        if (base.status !== 0) {
            r.fails.push(`control: --check on an unmodified copy exited ${base.status}: ${(base.stderr + base.stdout).split('\n')[0]}`);
            return r;
        }
        const file = join(cap, 'scenarios.json');
        const cfg = JSON.parse(readFileSync(file, 'utf8'));
        const row = cfg.steps.find((s) => s.kind === 'fee' && s.lifecycle);
        if (!row) {
            r.fails.push('no fee row with a lifecycle to empty');
            return r;
        }
        for (const bad of ['', '   ']) {
            row.lifecycle.basis = bad;
            writeFileSync(file, JSON.stringify(cfg));
            const out = run();
            if (out.status === 0 || out.status === null) {
                r.fails.push(`--check exited ${out.status} with basis ${JSON.stringify(bad)} on ${row.id}`);
            } else if (!new RegExp(row.id).test(out.stderr)) {
                r.fails.push(`--check failed but stderr does not name ${row.id}: ${out.stderr.split('\n')[0]}`);
            }
        }
    } finally {
        rmSync(scratch, { recursive: true, force: true });
    }
    return r;
}

const CHROMIUM_FALLBACK = join(process.env.HOME ?? '', '.cache', 'ms-playwright', 'chromium-1255', 'chrome-linux64', 'chrome');

/** The Chromium executable to use, or null when none is installed. */
function chromiumPath() {
    const candidates = [process.env.PLAYWRIGHT_CHROMIUM_PATH ?? '', CHROMIUM_FALLBACK].filter((p) => p !== '');
    return candidates.find((p) => existsSync(p)) ?? null;
}

const SECRET = 'synthetic-secret-123';

/** Requirement E: maskAndAssertNoSecrets against a real DOM (real Chromium). */
export async function e_secret_real_dom_async() {
    const r = res();
    const exe = chromiumPath();
    if (exe === null) {
        r.notes.push('SKIP: no Chromium found (set PLAYWRIGHT_CHROMIUM_PATH); the real-DOM masking checks were NOT run');
        return r;
    }
    const { chromium } = await import(pathToFileURL(join(CAPTURE, 'node_modules', 'playwright-core', 'index.mjs')).href);
    const { maskAndAssertNoSecrets, MASK_TEXT } = await import(pathToFileURL(join(CAPTURE, 'secrets.mjs')).href);
    const browser = await chromium.launch({ executablePath: exe, args: ['--no-sandbox'] });
    const attempt = async (html, stepId, attempts) => {
        const page = await browser.newPage();
        try {
            await page.setContent(html);
            let thrown = null;
            try {
                await maskAndAssertNoSecrets(page, [SECRET], stepId, attempts);
            } catch (e) {
                thrown = e;
            }
            const visible = await page.evaluate(() => document.body.innerText + '\n' + [...document.querySelectorAll('input, textarea')].map((e) => e.value).join('\n'));
            return { thrown, visible };
        } finally {
            await page.close();
        }
    };
    try {
        const cases = [
            ['text node', `<body><p>Key: ${SECRET}</p></body>`],
            ['input value', `<body><input id="i" value="${SECRET}"><textarea>${SECRET}</textarea></body>`],
            ['label text', `<body><label>${SECRET}</label><h2>Heading ${SECRET}</h2><button>${SECRET}</button></body>`],
        ];
        for (const [name, html] of cases) {
            const { thrown, visible } = await attempt(html, 'step-real', 2);
            if (thrown !== null) {
                r.fails.push(`${name}: a maskable secret made the call throw: ${thrown.message}`);
            }
            if (visible.includes(SECRET)) {
                r.fails.push(`${name}: the secret is still in the page after masking`);
            }
            if (!visible.includes(MASK_TEXT)) {
                r.fails.push(`${name}: the mask text is not on the page`);
            }
        }
        // A secret the masker cannot get rid of: the page puts it back whenever the text is changed (late re-render).
        const late = `<body><p id="p">x</p><script>
            const p = document.getElementById('p');
            const put = () => { if (!p.textContent.includes('${SECRET}')) { p.textContent = 'Key: ${SECRET}'; } };
            new MutationObserver(put).observe(p, { childList: true, characterData: true, subtree: true });
            put();
        </script></body>`;
        const res2 = await attempt(late, 'step-late', 2);
        if (res2.thrown === null) {
            r.fails.push('a secret that is put back after every masking pass did not make the call throw');
        } else {
            if (!/step-late/.test(res2.thrown.message)) {
                r.fails.push(`the error does not name the step: ${res2.thrown.message}`);
            }
            if (res2.thrown.message.includes(SECRET)) {
                r.fails.push('the error message contains the secret value');
            }
        }
        // A secret rendered by a timer a moment after load is still caught by the settle time and the retries.
        const timer = `<body><p id="p"></p><script>setTimeout(() => { document.getElementById('p').textContent = 'Key: ${SECRET}'; }, 150);</script></body>`;
        const res3 = await attempt(timer, 'step-timer', 3);
        if (res3.thrown !== null) {
            r.fails.push(`a secret rendered 150 ms after load made the call throw: ${res3.thrown.message}`);
        }
        if (res3.visible.includes(SECRET)) {
            r.fails.push('a secret rendered 150 ms after load is still on the page');
        }
    } finally {
        await browser.close();
    }
    return r;
}

/** Requirement F: a frame evaluation that errors must not pass silently (fail closed). */
export async function f_secret_fail_closed_async() {
    const r = res();
    const { maskAndAssertNoSecrets } = await import(pathToFileURL(join(CAPTURE, 'secrets.mjs')).href);
    const failing = {
        frames: () => [{ evaluate: async () => { throw new Error('Execution context was destroyed'); } }],
        waitForLoadState: async () => {},
        waitForTimeout: async () => {},
    };
    let thrown = null;
    try {
        await maskAndAssertNoSecrets(failing, [SECRET], 'step-err', 2);
    } catch (e) {
        thrown = e;
    }
    if (thrown === null) {
        r.fails.push('a page whose frame evaluation always throws made maskAndAssertNoSecrets pass (fail open)');
    } else if (thrown.message.includes(SECRET)) {
        r.fails.push('the error message contains the secret value');
    }
    const exe = chromiumPath();
    if (exe === null) {
        r.notes.push('SKIP: no Chromium found; the closed-page fail-closed check was NOT run');
        return r;
    }
    const { chromium } = await import(pathToFileURL(join(CAPTURE, 'node_modules', 'playwright-core', 'index.mjs')).href);
    const browser = await chromium.launch({ executablePath: exe, args: ['--no-sandbox'] });
    try {
        const page = await browser.newPage();
        await page.setContent(`<body>${SECRET}</body>`);
        await page.close();
        let closedThrown = null;
        try {
            await maskAndAssertNoSecrets(page, [SECRET], 'step-closed', 2);
        } catch (e) {
            closedThrown = e;
        }
        if (closedThrown === null) {
            r.fails.push('a closed page made maskAndAssertNoSecrets pass (fail open)');
        }
    } finally {
        await browser.close();
    }
    return r;
}

/** Sync wrapper: run an async check in a child node so run-all.mjs stays synchronous. */
function inChild(name) {
    const self = new URL(import.meta.url).href;
    const out = spawnSync('node', ['--input-type=module', '-e', `import { ${name} as f } from ${JSON.stringify(self)}; const r = await f(); console.log(JSON.stringify(r));`], { encoding: 'utf8' });
    if (out.status !== 0) {
        return { fails: [`child crashed: ${out.stderr.split('\n').slice(0, 2).join(' ')}`], notes: [] };
    }
    return JSON.parse(out.stdout.trim().split('\n').pop());
}

export const r_e_secret_real_dom = () => inChild('e_secret_real_dom_async');
export const r_f_secret_fail_closed = () => inChild('f_secret_fail_closed_async');

/** Requirement G: provenance of the group L expectations is recorded and the README names it. */
export function r_g_lifecycle_provenance() {
    const r = res();
    const cfg = JSON.parse(readFileSync(join(CAPTURE, 'scenarios.json'), 'utf8'));
    const p = cfg.lifecycleProvenance;
    if (p === undefined || p === null) {
        r.fails.push('scenarios.json has no top-level lifecycleProvenance');
        return r;
    }
    const blob = JSON.stringify(p);
    const date = blob.match(/\b\d{4}-\d{2}-\d{2}\b/);
    const commit = blob.match(/\b[0-9a-f]{40}\b/);
    if (!date) {
        r.fails.push('lifecycleProvenance has no YYYY-MM-DD date');
    }
    if (!commit) {
        r.fails.push('lifecycleProvenance has no 40-hex commit');
    }
    const l = groupL();
    if (date && !l.includes(date[0])) {
        r.fails.push(`README group L does not name the provenance date ${date[0]}`);
    }
    if (commit && !l.includes(commit[0])) {
        r.fails.push(`README group L does not name the full 40-hex provenance commit ${commit[0].slice(0, 7)}...`);
    }
    return r;
}

export const REQ_CHECKS = [
    ['req A', 'checks-req.mjs:r_a_basis', r_a_basis],
    ['req B', 'checks-req.mjs:r_b_readme_sources', r_b_readme_sources],
    ['req C', 'checks-req.mjs:r_c_users_permissions', r_c_users_permissions],
    ['req D', 'checks-req.mjs:r_d_check_fails_on_empty_basis', r_d_check_fails_on_empty_basis],
    ['req E', 'checks-req.mjs:r_e_secret_real_dom', r_e_secret_real_dom],
    ['req F', 'checks-req.mjs:r_f_secret_fail_closed', r_f_secret_fail_closed],
    ['req G', 'checks-req.mjs:r_g_lifecycle_provenance', r_g_lifecycle_provenance],
];
