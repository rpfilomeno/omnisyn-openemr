/**
 * Acceptance checks of the pair-per-scenario walkthrough (docs/work/omnisyn-walkthrough-pair-per-scenario/plan.md, section 5, criteria 1
 * to 11). Expected values come from the plan's section 3 (pair-model.mjs) and from scenarios.json, not from capture/pairs.json.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { readFileSync } from 'node:fs';
import { execFileSync, spawnSync } from 'node:child_process';
import { join } from 'node:path';
import { README, WALK, CAPTURE, REPO, text, json, scenarioSteps } from './lib.mjs';
import { PAIR_BASE_COMMIT, pairBlocks, pairOrder, SCREEN_OF, UNPAIRED, K_LINKS, pad } from './pair-model.mjs';

function res() {
    return { fails: [], notes: [] };
}

const REL_README = 'docs/omnisyn/walkthrough/README.md';
const CLOSING_H2 = 'OmniSyn after the whole run';

function baseReadme() {
    return execFileSync('git', ['show', `${PAIR_BASE_COMMIT}:${REL_README}`], { cwd: REPO, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
}

/** Heading lines "### Step NN: ..." with their line index. */
function headings(src) {
    const out = [];
    src.split('\n').forEach((l, i) => {
        const m = /^### Step (\d{2,3}): /.exec(l);
        if (m) {
            out.push({ n: Number(m[1]), line: l, at: i });
        }
    });
    return out;
}

/** Marker blocks: id -> text between BEGIN and END (exclusive of the marker lines). */
function markerBlocks(src) {
    const out = new Map();
    for (const m of src.matchAll(/<!-- BEGIN step:([^ ]+) -->\n([\s\S]*?)<!-- END step:\1 -->/g)) {
        out.set(m[1], m[2]);
    }
    return out;
}

/** The text of the README section of step n: from its anchor-or-heading to the next step's anchor-or-heading or the next H2. */
function stepSection(src, n) {
    const lines = src.split('\n');
    const at = lines.findIndex((l) => l.startsWith(`### Step ${pad(n)}: `));
    if (at < 0) {
        return [];
    }
    const out = [];
    for (let i = at + 1; i < lines.length; i++) {
        if (/^### Step \d{2,3}: /.test(lines[i]) || /^## /.test(lines[i]) || /^<a id="step-\d{2,3}"><\/a>$/.test(lines[i])) {
            break;
        }
        out.push(lines[i]);
    }
    return out;
}

/** The H2 title (text after "## ") that holds each step heading. */
function h2Of(src) {
    const map = new Map();
    let cur = null;
    for (const l of src.split('\n')) {
        const h = /^## (.*)$/.exec(l);
        if (h) {
            cur = h[1];
        }
        const s = /^### Step (\d{2,3}): /.exec(l);
        if (s) {
            map.set(Number(s[1]), cur);
        }
    }
    return map;
}

// ------------------------------------------------------------------ criterion 1
export function p1_capture_inputs_untouched() {
    const r = res();
    const paths = ['screenshots', 'screenshots-dropdown', 'screenshots-start', 'capture/observed.json', 'capture/scenarios.json', 'capture/capture.mjs']
        .map((p) => `docs/omnisyn/walkthrough/${p}`);
    const x = spawnSync('git', ['diff', '--quiet', PAIR_BASE_COMMIT, '--', ...paths], { cwd: REPO, encoding: 'utf8' });
    if (x.status !== 0) {
        const names = spawnSync('git', ['diff', '--name-only', PAIR_BASE_COMMIT, '--', ...paths], { cwd: REPO, encoding: 'utf8' }).stdout.trim().split('\n').slice(0, 10);
        r.fails.push(`git diff --quiet ${PAIR_BASE_COMMIT.slice(0, 10)} on the capture inputs exits ${x.status}: ${names.join(', ')}`);
    }
    return r;
}

// ------------------------------------------------------------------ criterion 2
export function p2_headings_identical_to_base() {
    const r = res();
    const now = headings(text(README)).map((h) => h.line);
    const base = headings(baseReadme()).map((h) => h.line);
    const scen = scenarioSteps();
    if (now.length !== 131 || base.length !== 131 || scen.length !== 131) {
        r.fails.push(`step headings: README ${now.length}, base ${base.length}, scenarios.json ${scen.length}; each must be 131`);
    }
    if (JSON.stringify([...now].sort()) !== JSON.stringify([...base].sort())) {
        const miss = base.filter((l) => !now.includes(l));
        const extra = now.filter((l) => !base.includes(l));
        r.fails.push(`heading lines differ from the base README: missing [${miss.slice(0, 5).join(' | ')}], new [${extra.slice(0, 5).join(' | ')}]`);
    }
    const lines = text(README).split('\n').filter((l) => /^### Step (\d{2,3}): /.test(l));
    scen.forEach((s) => {
        if (lines.filter((l) => l.startsWith(`### Step ${s.n}: `)).length !== 1) {
            r.fails.push(`step ${s.n}: not exactly one heading`);
        }
    });
    return r;
}

// ------------------------------------------------------------------ criterion 3
export function p3_anchors_and_links() {
    const r = res();
    const src = text(README);
    const lines = src.split('\n');
    const anchors = [...src.matchAll(/^<a id="step-(\d{2,3})"><\/a>$/gm)].map((m) => m[1]);
    for (const h of headings(src)) {
        const id = pad(h.n);
        const count = anchors.filter((a) => a === id).length;
        if (count !== 1) {
            r.fails.push(`step ${id}: ${count} lines <a id="step-${id}"></a>, expected exactly 1`);
        }
        if (lines[h.at - 1] !== `<a id="step-${id}"></a>`) {
            r.fails.push(`step ${id}: the line above its heading is ${JSON.stringify(lines[h.at - 1])}, expected <a id="step-${id}"></a>`);
        }
    }
    if (anchors.length !== 131) {
        r.fails.push(`${anchors.length} step anchors, expected 131`);
    }
    if ((src.match(/<a id="/g) ?? []).length !== (src.match(/^<a id="step-\d{2,3}"><\/a>$/gm) ?? []).length) {
        r.fails.push('an <a id=...> that is not a whole-line step anchor exists');
    }
    const links = [...src.matchAll(/\]\(#step-(\d{2,3})\)/g)].map((m) => m[1]);
    for (const l of new Set(links)) {
        if (!anchors.includes(l)) {
            r.fails.push(`link (#step-${l}) points to no anchor`);
        }
    }
    if (links.length === 0) {
        r.fails.push('no (#step-NN) link in the README');
    }
    return r;
}

// ------------------------------------------------------------------ criterion 4 and 5
export function p4_heading_sequence_is_pair_order() {
    const r = res();
    const got = headings(text(README)).map((h) => h.n);
    const want = pairOrder();
    if (want.length !== 131 || new Set(want).size !== 131) {
        r.fails.push(`internal: the model lists ${want.length} steps, ${new Set(want).size} distinct`);
    }
    got.forEach((n, i) => {
        if (n !== want[i]) {
            r.fails.push(`heading position ${i + 1} is step ${pad(n)}, plan section 3 says step ${pad(want[i] ?? 0)}`);
        }
    });
    if (got.length !== want.length) {
        r.fails.push(`${got.length} headings, expected ${want.length}`);
    }
    return r;
}

export function p4_claim_view_follows_its_fee_step() {
    const r = res();
    const scen = scenarioSteps();
    const order = headings(text(README)).map((h) => h.n);
    const clusterFee = new Set([21, 24, 25, 27, 28, 30, 32, 33]);
    let pairs = 0;
    for (const c of scen.filter((s) => s.kind === 'claimview')) {
        const fee = scen.find((s) => s.kind === 'fee' && s.id === c.scenario);
        if (!fee) {
            r.fails.push(`claim view ${c.n} (${c.scenario}) has no fee step in scenarios.json`);
            continue;
        }
        pairs++;
        if (clusterFee.has(Number(fee.n))) {
            continue;
        }
        const i = order.indexOf(Number(fee.n));
        if (order[i + 1] !== Number(c.n)) {
            r.fails.push(`fee step ${fee.n} (${fee.id}) is followed by step ${pad(order[i + 1] ?? 0)}, expected its claim view ${c.n}`);
        }
    }
    if (pairs !== 51) {
        r.fails.push(`${pairs} fee/claim-view pairs found in scenarios.json, expected 51`);
    }
    return r;
}

export function p4_clusters_openemr_before_omnisyn() {
    const r = res();
    const order = headings(text(README)).map((h) => h.n);
    for (const b of pairBlocks().filter((x) => ['cluster', 'trail', 'replay'].includes(x.kind))) {
        const idx = [...b.o, ...b.s].map((n) => order.indexOf(n));
        const first = idx[0];
        idx.forEach((v, k) => {
            if (v !== first + k) {
                r.fails.push(`block ${b.id}: step ${pad([...b.o, ...b.s][k])} is at heading position ${v + 1}, expected ${first + k + 1} (contiguous, OpenEMR steps first)`);
            }
        });
    }
    const p = (n) => order.indexOf(n);
    for (const later of [98, 99]) {
        if (!(p(29) >= 0 && p(29) < p(later))) {
            r.fails.push(`step 29 (position ${p(29) + 1}) must precede step ${later} (position ${p(later) + 1})`);
        }
    }
    if (p(22) > p(94) || p(31) > p(100) || p(26) > p(96) || p(34) > p(101)) {
        r.fails.push('a Screen 2/6/7 step does not precede the claim views of its cluster');
    }
    return r;
}

export function p5_k_replay_and_closing_steps() {
    const r = res();
    const src = text(README);
    const order = headings(src).map((h) => h.n);
    const k = order.filter((n) => n >= 68 && n <= 78);
    if (k.join(',') !== '68,69,70,71,72,73,74,75,76,77,78') {
        r.fails.push(`steps 68 to 78 appear as ${k.join(',')}`);
    }
    const i37 = order.indexOf(37);
    if (order.slice(i37, i37 + 3).join(',') !== '37,38,39') {
        r.fails.push(`steps 37, 38, 39 are not consecutive: ${order.slice(i37, i37 + 3).join(',')}`);
    }
    const lines = src.split('\n');
    const cov = lines.findIndex((l) => l === '## Coverage of CLERK_PARITY.md');
    if (cov < 0) {
        r.fails.push('no "## Coverage of CLERK_PARITY.md" heading');
    } else {
        const before = headings(src).filter((h) => h.at < cov).map((h) => h.n);
        if (before.slice(-2).join(',') !== '130,131') {
            r.fails.push(`the last two step headings before ## Coverage are ${before.slice(-2).join(',')}, expected 130,131`);
        }
    }
    return r;
}

// ------------------------------------------------------------------ criterion 6
function pairLinks(line) {
    return [...line.matchAll(/\[step (\d{2,3})\]\(#step-(\d{2,3})\)/g)].map((m) => ({ text: Number(m[1]), href: Number(m[2]) }));
}

export function p6_pair_lines() {
    const r = res();
    const src = text(README);
    const scen = scenarioSteps();
    const blocks = pairBlocks();
    const total = new Set();
    for (const b of blocks) {
        for (const n of [...b.o, ...b.s]) {
            total.add(n);
            const sec = stepSection(src, n);
            const first = sec.findIndex((l) => /^\*\*System:\*\*/.test(l));
            const nonEmpty = sec.slice(first + 1).filter((l) => l.trim() !== '');
            const pairLine = nonEmpty[0] ?? '';
            const label = `step ${pad(n)}`;
            const pairLinesInSection = sec.filter((l) => /^\*\*(Pair \d\d, |Whole-run view\.)/.test(l));
            if (first < 0) {
                r.fails.push(`${label}: no **System:** line in the section`);
                continue;
            }
            if (pairLinesInSection.length !== 1 || pairLinesInSection[0] !== pairLine) {
                r.fails.push(`${label}: expected exactly one pair line directly under the System line, found ${pairLinesInSection.length}; first line after System is ${JSON.stringify(pairLine.slice(0, 80))}`);
                continue;
            }
            const links = pairLinks(pairLine);
            if (links.some((l) => l.text !== l.href)) {
                r.fails.push(`${label}: a link text and its target differ: ${pairLine.slice(0, 120)}`);
            }
            const linked = links.map((l) => l.href);
            if (b.kind === 'whole') {
                const ok = pairLine.startsWith('**Whole-run view.** Summarises ')
                    && JSON.stringify([...linked].sort((x, y) => x - y)) === JSON.stringify([...b.summarises].sort((x, y) => x - y));
                if (!ok) {
                    r.fails.push(`${label}: whole-run line must start "**Whole-run view.** Summarises" and link exactly steps ${b.summarises.join(', ')}; got ${pairLine.slice(0, 200)}`);
                }
                continue;
            }
            if (UNPAIRED.includes(n)) {
                const m = /^\*\*Pair (\d\d), OpenEMR only\.\*\* (\S.*)$/.exec(pairLine);
                if (!m || m[1] !== b.id) {
                    r.fails.push(`${label}: expected "**Pair ${b.id}, OpenEMR only.** <reason>", got ${pairLine.slice(0, 120)}`);
                } else if (m[2].replace(/\.$/, '').trim().length < 5) {
                    r.fails.push(`${label}: the OpenEMR-only reason is empty`);
                }
                if (linked.length > 0) {
                    r.fails.push(`${label}: an OpenEMR-only step carries step links ${linked.join(',')}`);
                }
                continue;
            }
            const isO = b.o.includes(n);
            const noResultOfItsOwn = b.kind === 'trail' && [68, 70, 73].includes(n);
            const m = isO ? (noResultOfItsOwn ? /^\*\*Pair (\d\d), OpenEMR side\.\*\* /
                : /^\*\*Pair (\d\d), OpenEMR side\.\*\* Result in OmniSyn: /) : /^\*\*Pair (\d\d), OmniSyn side\.\*\* Shows the result of /;
            const mm = m.exec(pairLine);
            if (!mm) {
                r.fails.push(`${label}: expected the ${isO ? 'OpenEMR side' : 'OmniSyn side'} pair line, got ${pairLine.slice(0, 120)}`);
                continue;
            }
            if (mm[1] !== b.id) {
                r.fails.push(`${label}: pair label is ${mm[1]}, expected ${b.id}`);
            }
            const partners = isO ? b.s : b.o;
            const stray = linked.filter((l) => !partners.includes(l));
            if (stray.length > 0 || linked.length === 0) {
                // K steps 68, 70, 73 have no result of their own; every other step must name a partner
                if (!(b.kind === 'trail' && isO && linked.length === 0 && ![69, 71, 72, 74].includes(n))) {
                    r.fails.push(`${label}: links [${linked.join(',')}] must be a non-empty subset of the partners [${partners.join(',')}]`);
                }
            }
            let required = [];
            if (b.kind === 'simple') {
                required = partners;
            } else if (b.kind === 'cluster') {
                const own = scen.find((s) => s.n === pad(n));
                if (isO) {
                    const view = scen.find((s) => s.kind === 'claimview' && own.kind === 'fee' && s.scenario === own.id);
                    required = view ? [Number(view.n)] : [];
                } else if (own.kind === 'claimview') {
                    const fee = scen.find((s) => s.kind === 'fee' && s.id === own.scenario);
                    required = [Number(fee.n)];
                }
            } else if (b.kind === 'trail' && !isO) {
                required = K_LINKS.get(n) ?? [];
            }
            for (const q of required) {
                if (!linked.includes(q)) {
                    r.fails.push(`${label}: its pair line does not link step ${pad(q)}: ${pairLine.slice(0, 200)}`);
                }
            }
            if (isO && b.kind !== 'trail') {
                for (const q of linked.filter((l) => partners.includes(l))) {
                    const screen = q >= 79 && !SCREEN_OF.has(q) ? 4 : SCREEN_OF.get(q);
                    if (!new RegExp(`\\(#step-${pad(q)}\\) \\(Screen ${screen}\\)`).test(pairLine)) {
                        r.fails.push(`${label}: link to step ${pad(q)} is not followed by "(Screen ${screen})": ${pairLine.slice(0, 200)}`);
                    }
                }
            }
        }
    }
    if (total.size !== 131 || scen.length !== 131) {
        r.fails.push(`the model covers ${total.size} steps; scenarios.json has ${scen.length}`);
    }
    const unpairedFound = headings(src).map((h) => h.n).filter((n) => /OpenEMR only\.\*\*/.test(stepSection(src, n).join('\n'))).sort((a, b) => a - b);
    if (unpairedFound.join(',') !== [...UNPAIRED].sort((a, b) => a - b).join(',')) {
        r.fails.push(`steps marked "OpenEMR only": ${unpairedFound.join(',')}; expected ${UNPAIRED.join(',')}`);
    }
    return r;
}

// ------------------------------------------------------------------ criterion 7
export function p7_block_bodies_unchanged() {
    const r = res();
    const strip = (body) => body.split('\n')
        .filter((l) => !/^<a id="step-\d{2,3}"><\/a>$/.test(l) && !/^\*\*(Pair \d\d, (OpenEMR side|OmniSyn side|OpenEMR only)\.|Whole-run view\.)\*\*/.test(l))
        .join('\n').replace(/\n{2,}/g, '\n\n').trim();
    const now = markerBlocks(text(README));
    const base = markerBlocks(baseReadme());
    if (base.size < 131) {
        r.fails.push(`internal: base README has ${base.size} marker blocks`);
    }
    for (const [id, body] of base) {
        if (!now.has(id)) {
            r.fails.push(`marker block step:${id} is missing`);
        } else if (strip(now.get(id)) !== strip(body)) {
            const a = strip(now.get(id)).split('\n');
            const b = strip(body).split('\n');
            const i = a.findIndex((l, k) => l !== b[k]);
            r.fails.push(`marker block step:${id} differs from the base outside the anchor and pair line, first at body line ${i + 1}: ${JSON.stringify((a[i] ?? '').slice(0, 100))} vs base ${JSON.stringify((b[i] ?? '').slice(0, 100))}`);
        }
    }
    for (const id of now.keys()) {
        if (!base.has(id)) {
            r.fails.push(`new marker block step:${id}`);
        }
    }
    return r;
}

// ------------------------------------------------------------------ criterion 8
export function p8_h2_sequence_and_step_sections() {
    const r = res();
    const src = text(README);
    const now = [...src.matchAll(/^## (.*)$/gm)].map((m) => m[1]);
    const base = [...baseReadme().matchAll(/^## (.*)$/gm)].map((m) => m[1]);
    const iL = now.findIndex((t) => /^L\. The insurer in OmniSyn/.test(t));
    const iA = now.findIndex((t) => /^A\. /.test(t));
    if (iL < 0 || iA !== iL + 1) {
        r.fails.push(`## L. The insurer in OmniSyn must sit directly before ## A. (L at ${iL}, A at ${iA})`);
    } else if (!/^How the steps are paired/.test(now[iL - 1] ?? '')) {
        r.fails.push(`the H2 before ## L. is ${JSON.stringify(now[iL - 1])}, expected "How the steps are paired"`);
    }
    const iCov = now.findIndex((t) => /^Coverage of CLERK_PARITY/.test(t));
    if (iCov < 1 || now[iCov - 1] !== CLOSING_H2) {
        r.fails.push(`the H2 before Coverage is ${JSON.stringify(now[iCov - 1])}, expected ${JSON.stringify(CLOSING_H2)}`);
    }
    const letters = now.filter((t) => /^([A-Z]\.|I and J\.)/.test(t)).map((t) => /^(I and J|[A-Z])/.exec(t)[1]);
    if (letters.join(',') !== 'L,A,B,C,D,E,G,K,F,I and J') {
        r.fails.push(`group heading sequence is ${letters.join(',')}, expected L,A,B,C,D,E,G,K,F,I and J`);
    }
    const rest = now.filter((t) => t !== CLOSING_H2 && !/^How the steps are paired/.test(t));
    const baseNoGroups = base.filter((t) => !/^([A-Z]\.|I and J\.)/.test(t));
    const nowNoGroups = rest.filter((t) => !/^([A-Z]\.|I and J\.)/.test(t));
    if (JSON.stringify(baseNoGroups) !== JSON.stringify(nowNoGroups)) {
        r.fails.push(`the non-group H2 sections differ from the base: now [${nowNoGroups.join(' | ')}], base [${baseNoGroups.join(' | ')}]`);
    }
    // step placement
    const h2 = h2Of(src);
    const scen = scenarioSteps();
    const letterOf = (t) => (t === CLOSING_H2 ? 'closing' : /^I and J\./.test(t ?? '') ? 'I and J' : /^([A-Z])\./.exec(t ?? '')?.[1] ?? t);
    const partnerOf = new Map();
    for (const b of pairBlocks()) {
        for (const n of b.s) {
            if (b.kind !== 'whole') {
                partnerOf.set(n, b.o[0]);
            }
        }
    }
    for (const s of scen) {
        const n = Number(s.n);
        const placed = letterOf(h2.get(n));
        if (placed === 'L') {
            r.fails.push(`step ${s.n} stands under the L overview`);
            continue;
        }
        if (n === 130 || n === 131) {
            if (placed !== 'closing') {
                r.fails.push(`step ${s.n} is under ${JSON.stringify(h2.get(n))}, expected ${JSON.stringify(CLOSING_H2)}`);
            }
        } else if (s.kind === 'claimview') {
            const want = letterOf(h2.get(partnerOf.get(n)));
            if (placed !== want) {
                r.fails.push(`claim view ${s.n} is under ${placed}, its OpenEMR partner step ${pad(partnerOf.get(n))} is under ${want}`);
            }
        } else {
            const group = ['I', 'J'].includes(s.group) ? 'I and J' : s.group;
            const ok = placed === group || (s.group === 'H' && ['C', 'G'].includes(placed));
            if (!ok) {
                r.fails.push(`step ${s.n} (group ${s.group}) is under ${placed}`);
            }
        }
    }
    return r;
}

// ------------------------------------------------------------------ criterion 9
function runNode(script, args) {
    const x = spawnSync('node', [join(CAPTURE, script), ...args], { cwd: CAPTURE, encoding: 'utf8' });
    return { code: x.status, out: `${x.stdout}${x.stderr}` };
}

export function p9_render_check_passes() {
    const r = res();
    const x = runNode('render-readme.mjs', ['--check']);
    if (x.code !== 0) {
        r.fails.push(`render-readme.mjs --check exits ${x.code}: ${x.out.trim().split('\n').slice(0, 3).join(' / ').slice(0, 400)}`);
    }
    if (!existsPairs()) {
        r.fails.push('capture/pairs.json does not exist');
    }
    return r;
}

function existsPairs() {
    try {
        readFileSync(join(CAPTURE, 'pairs.json'));
        return true;
    } catch {
        return false;
    }
}

// ------------------------------------------------------------------ criterion 10 and 11
const PDF = join(WALK, 'omnisyn-walkthrough.pdf');

export function p10_pdf_check_verify_and_pages() {
    const r = res();
    for (const args of [['--check'], ['--verify']]) {
        const x = runNode('make-pdf.mjs', args);
        if (x.code !== 0) {
            r.fails.push(`make-pdf.mjs ${args[0]} exits ${x.code}: ${x.out.trim().split('\n').slice(0, 3).join(' / ').slice(0, 400)}`);
        }
    }
    const info = spawnSync('pdfinfo', [PDF], { encoding: 'utf8' });
    const pages = Number(/^Pages:\s+(\d+)/m.exec(info.stdout)?.[1] ?? NaN);
    const noted = json(join(CAPTURE, 'readme-text.json')).pdf?.pages;
    if (info.status !== 0 || !Number.isInteger(pages)) {
        r.fails.push(`pdfinfo failed (exit ${info.status})`);
    } else if (pages !== noted) {
        r.fails.push(`pdfinfo reports ${pages} pages, readme-text.json pdf.pages is ${noted}`);
    }
    return r;
}

export function p11_pdf_order_and_links() {
    const r = res();
    const t = spawnSync('pdftotext', ['-layout', PDF, '-'], { encoding: 'utf8', maxBuffer: 256 * 1024 * 1024 });
    if (t.status !== 0) {
        r.fails.push(`pdftotext exits ${t.status}`);
        return r;
    }
    const got = [...t.stdout.matchAll(/^\s*Step (\d{2,3}): /gm)].map((m) => Number(m[1]));
    const want = headings(text(README)).map((h) => h.n);
    if (got.length !== 131 || new Set(got).size !== got.length) {
        r.fails.push(`PDF text has ${got.length} "Step NN:" heading lines (${new Set(got).size} distinct), expected 131 once each`);
    }
    // same relative order as the README: the PDF headings, filtered to the README's set, in README order
    const wantSet = new Set(want);
    const gotF = got.filter((n) => wantSet.has(n));
    const mismatch = gotF.findIndex((n, i) => n !== want[i]);
    if (mismatch >= 0 && got.length === 131) {
        r.fails.push(`PDF heading order differs from the README at position ${mismatch + 1}: PDF step ${gotF[mismatch]}, README step ${want[mismatch]}`);
    }
    const raw = readFileSync(PDF).toString('latin1');
    const goto = (raw.match(/\/S\s*\/GoTo/g) ?? []).length;
    const dests = (raw.match(/\/Subtype\s*\/Link/g) ?? []).length;
    if (goto + dests === 0) {
        r.fails.push('the PDF holds no /Link annotation and no /GoTo action (internal links missing)');
    } else {
        r.notes.push(`PDF holds ${dests} /Link annotations, ${goto} /GoTo actions`);
    }
    return r;
}

export const PAIR_CHECKS = [
    ['pair 1', 'checks-pair.mjs:p1_capture_inputs_untouched', p1_capture_inputs_untouched],
    ['pair 2', 'checks-pair.mjs:p2_headings_identical_to_base', p2_headings_identical_to_base],
    ['pair 3', 'checks-pair.mjs:p3_anchors_and_links', p3_anchors_and_links],
    ['pair 4', 'checks-pair.mjs:p4_heading_sequence_is_pair_order', p4_heading_sequence_is_pair_order],
    ['pair 4', 'checks-pair.mjs:p4_claim_view_follows_its_fee_step', p4_claim_view_follows_its_fee_step],
    ['pair 4', 'checks-pair.mjs:p4_clusters_openemr_before_omnisyn', p4_clusters_openemr_before_omnisyn],
    ['pair 5', 'checks-pair.mjs:p5_k_replay_and_closing_steps', p5_k_replay_and_closing_steps],
    ['pair 6', 'checks-pair.mjs:p6_pair_lines', p6_pair_lines],
    ['pair 7', 'checks-pair.mjs:p7_block_bodies_unchanged', p7_block_bodies_unchanged],
    ['pair 8', 'checks-pair.mjs:p8_h2_sequence_and_step_sections', p8_h2_sequence_and_step_sections],
    ['pair 9', 'checks-pair.mjs:p9_render_check_passes', p9_render_check_passes],
    ['pair 10', 'checks-pair.mjs:p10_pdf_check_verify_and_pages', p10_pdf_check_verify_and_pages],
    ['pair 11', 'checks-pair.mjs:p11_pdf_order_and_links', p11_pdf_order_and_links],
];
