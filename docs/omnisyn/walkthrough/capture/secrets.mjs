/**
 * Keeps secrets out of the screenshots and out of observed.json. The values come from the process
 * environment only and are compared in memory; they are never printed, logged or written.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import process from 'node:process';

export const SECRET_ENV_NAMES = [
    'OMNISYN_BASE_URL',
    'OMNISYN_INTEGRATION_ID',
    'OMNISYN_INTEGRATION_KEY',
    'OMNISYN_WEB_URL',
    'OMNISYN_WEB_PASSWORD',
    'OPENEMR_ADMIN_PASSWORD',
];
const MIN_LENGTH = 4;
export const MASK_TEXT = '(hidden in the walkthrough)';

/** Values shorter than this are common words (the public default admin password is four letters): whole words only. */
const SUBSTRING_MIN_LENGTH = 8;
const LABEL_TAGS = 'label, h1, h2, h3, h4, h5, h6, legend, th, button, option, summary, title, a';

const escapeRegex = (value) => value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

/** The secret values that are set and long enough to be searched for, longest first. */
export function secretValues(env = process.env) {
    return SECRET_ENV_NAMES.map((name) => env[name] ?? '').filter((value) => value.length >= MIN_LENGTH).sort((a, b) => b.length - a.length);
}

/** A case-sensitive pattern for a value: a plain substring when long, a whole word when short. */
function patternFor(value) {
    const body = escapeRegex(value);
    return value.length >= SUBSTRING_MIN_LENGTH ? new RegExp(body, 'g') : new RegExp(`(?<![\\w])${body}(?![\\w])`, 'g');
}

/** Replaces every secret value in the text nodes and the input values of every frame of the page. */
export async function maskSecretsInPage(page, values) {
    for (const frame of page.frames()) {
        if (frame.isDetached()) {
            continue;
        }
        await frame.evaluate(({ list, mask, longMin, labelTags }) => {
            const esc = (v) => v.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const patterns = list.map((v) => (v.length >= longMin ? new RegExp(esc(v), 'g') : new RegExp(`(?<![\\w])${esc(v)}(?![\\w])`, 'g')));
            const replaceAll = (text) => patterns.reduce((out, p) => out.replace(p, mask), text);
            const walker = document.createTreeWalker(document.body ?? document, NodeFilter.SHOW_TEXT);
            const nodes = [];
            while (walker.nextNode()) {
                nodes.push(walker.currentNode);
            }
            for (const node of nodes) {
                const parent = node.parentElement;
                if (parent && parent.closest(labelTags)) {
                    // Labels and headings hold fixed words; only a long value is replaced there.
                    const next = list.filter((v) => v.length >= longMin).reduce((out, v) => out.split(v).join(mask), node.nodeValue ?? '');
                    if (next !== node.nodeValue) {
                        node.nodeValue = next;
                    }
                    continue;
                }
                const next = replaceAll(node.nodeValue ?? '');
                if (next !== node.nodeValue) {
                    node.nodeValue = next;
                }
            }
            for (const input of document.querySelectorAll('input, textarea')) {
                const next = replaceAll(input.value ?? '');
                if (next !== input.value) {
                    input.value = next;
                }
            }
        }, { list: values, mask: MASK_TEXT, longMin: SUBSTRING_MIN_LENGTH, labelTags: LABEL_TAGS }).catch(() => {});
    }
}

/** Throws when a secret value is still visible on the page; the message names the step, never the value. */
export async function assertNoSecrets(page, values, stepId) {
    for (const frame of page.frames()) {
        if (frame.isDetached()) {
            continue;
        }
        let evaluationFailed = false;
        const found = await frame.evaluate(({ list, longMin, labelTags }) => {
            const esc = (v) => v.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const hits = (text, v) => (v.length >= longMin ? text.includes(v) : new RegExp(`(?<![\\w])${esc(v)}(?![\\w])`).test(text));
            const walker = document.createTreeWalker(document.body ?? document, NodeFilter.SHOW_TEXT);
            while (walker.nextNode()) {
                const node = walker.currentNode;
                const fixed = node.parentElement ? node.parentElement.closest(labelTags) : null;
                const text = node.nodeValue ?? '';
                if (list.some((v) => (fixed ? v.length >= longMin && text.includes(v) : hits(text, v)))) {
                    return true;
                }
            }
            return [...document.querySelectorAll('input, textarea')].some((e) => list.some((v) => hits(e.value ?? '', v)));
        }, { list: values, longMin: SUBSTRING_MIN_LENGTH, labelTags: LABEL_TAGS }).catch(() => {
            evaluationFailed = true;
            return false;
        });
        // Fail closed: a frame that could not be read is not a clean frame (maskAndAssertNoSecrets retries, then throws).
        if (evaluationFailed) {
            throw new Error(`${stepId}: a frame of the page could not be checked for secret values, no screenshot taken`);
        }
        if (found) {
            throw new Error(`${stepId}: a secret value is still visible on the page, no screenshot taken`);
        }
    }
}

/** Removes secret values from a message before it is printed or written (same rule: short values as whole words). */
export function scrub(message, values = secretValues()) {
    return values.reduce((out, value) => out.replace(patternFor(value), MASK_TEXT), String(message)).split('\n')[0];
}

/**
 * Masks the secret values of a page and asserts that none is left, robust against content that renders after the first
 * paint (lazy data): the page is first given time to settle (network idle, then a short quiet period), then the mask and the
 * assert run up to `attempts` times, the page being left a moment between attempts. When the last attempt still finds a
 * value the failure of assertNoSecrets stands (the step stops and no screenshot is taken). Nothing is weakened: the same
 * values are masked and the same assert decides.
 */
export async function maskAndAssertNoSecrets(page, values, stepId, attempts = 3) {
    await page.waitForLoadState('networkidle', { timeout: 10000 }).catch(() => {});
    await page.waitForTimeout(400);
    for (let attempt = 1; ; attempt += 1) {
        await maskSecretsInPage(page, values);
        try {
            await assertNoSecrets(page, values, stepId);
            return;
        } catch (error) {
            if (attempt >= attempts) {
                throw error;
            }
            await page.waitForTimeout(500);
        }
    }
}
