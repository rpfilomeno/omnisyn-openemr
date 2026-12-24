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
import { cpSync, mkdirSync, mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { CAPTURE, REPO, README, WALK, text, section, scenarioSteps } from './lib.mjs';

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
    const liveRun = /(live run|live OmniSyn run|observed on a live|came from a live|taken from a live)/i;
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

/** Requirement E: fake page object, seam exists (page, values, stepId, attempts). */
export async function e_secret_retry_async() {
    const r = res();
    const { maskAndAssertNoSecrets } = await import(pathToFileURL(join(CAPTURE, 'secrets.mjs')).href);
    const SECRET = 'hunter2-very-secret-value';
    const makePage = (leaks) => {
        const calls = { evaluate: 0, waits: 0 };
        const frame = { evaluate: async (fn, arg) => { calls.evaluate++; return arg && arg.labelTags && !arg.mask ? leaks : undefined; } };
        return { calls, page: {
            frames: () => [frame],
            waitForLoadState: async () => {},
            waitForTimeout: async () => { calls.waits++; },
        } };
    };
    const leaky = makePage(true);
    let thrown = null;
    try {
        await maskAndAssertNoSecrets(leaky.page, [SECRET], 'step-xx', 2);
    } catch (e) {
        thrown = e;
    }
    if (thrown === null) {
        r.fails.push('a page that still shows the secret after every attempt did not make the call throw');
    } else {
        if (!/step-xx/.test(thrown.message)) {
            r.fails.push(`the error does not name the step: ${thrown.message}`);
        }
        if (thrown.message.includes(SECRET)) {
            r.fails.push('the error message contains the secret value');
        }
    }
    // 2 attempts: (mask + assert) x 2 = 4 frame evaluations.
    if (leaky.calls.evaluate !== 4) {
        r.fails.push(`expected 4 frame evaluations for 2 attempts on a leaking page, saw ${leaky.calls.evaluate}`);
    }
    const clean = makePage(false);
    try {
        await maskAndAssertNoSecrets(clean.page, [SECRET], 'step-yy', 2);
    } catch (e) {
        r.fails.push(`a clean page made the call throw: ${e.message}`);
    }
    if (clean.calls.evaluate !== 2) {
        r.fails.push(`a clean page needs one mask and one assert evaluation, saw ${clean.calls.evaluate}`);
    }
    // A leak that disappears on the second attempt passes.
    let n = 0;
    const flaky = { frames: () => [{ evaluate: async (fn, arg) => (arg && arg.labelTags && !arg.mask ? ++n === 1 : undefined) }], waitForLoadState: async () => {}, waitForTimeout: async () => {} };
    try {
        await maskAndAssertNoSecrets(flaky, [SECRET], 'step-zz', 3);
    } catch (e) {
        r.fails.push(`a leak gone on the second attempt still threw: ${e.message}`);
    }
    return r;
}

/** Sync wrapper: run the async check in a child node so run-all.mjs stays synchronous. */
export function r_e_secret_retry() {
    const self = new URL(import.meta.url).href;
    const out = spawnSync('node', ['--input-type=module', '-e', `import { e_secret_retry_async as f } from ${JSON.stringify(self)}; const r = await f(); console.log(JSON.stringify(r));`], { encoding: 'utf8' });
    if (out.status !== 0) {
        return { fails: [`child crashed: ${out.stderr.split('\n').slice(0, 2).join(' ')}`], notes: [] };
    }
    return JSON.parse(out.stdout.trim().split('\n').pop());
}

export const REQ_CHECKS = [
    ['req A', 'checks-req.mjs:r_a_basis', r_a_basis],
    ['req B', 'checks-req.mjs:r_b_readme_sources', r_b_readme_sources],
    ['req C', 'checks-req.mjs:r_c_users_permissions', r_c_users_permissions],
    ['req D', 'checks-req.mjs:r_d_check_fails_on_empty_basis', r_d_check_fails_on_empty_basis],
    ['req E', 'checks-req.mjs:r_e_secret_retry', r_e_secret_retry],
];

void WALK; void section;
