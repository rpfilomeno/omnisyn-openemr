/**
 * The pair-per-scenario model of the walkthrough README, written from section 3 of
 * docs/work/omnisyn-walkthrough-pair-per-scenario/plan.md (not from capture/pairs.json, so a wrong pairs.json cannot make the checks agree
 * with it). Blocks are runs of consecutive steps in README order: OpenEMR steps (o) first, then the OmniSyn steps (s) that show them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/** The commit the branch forked from; the base README and the unchanged-file criterion read it. */
export const PAIR_BASE_COMMIT = '982791f1984e1ff4682cdcca8a2236038f4fe579';

const range = (a, b) => Array.from({ length: b - a + 1 }, (_, i) => a + i);

/** Blocks of plan section 3: { id, o, s, kind } with step numbers as integers. kind: simple, cluster, trail, single, replay. */
export function pairBlocks() {
    const blocks = [];
    blocks.push({ kind: 'single', o: [1, 2, 3, 4], s: [] });
    for (const n of range(5, 19)) {
        blocks.push({ kind: 'simple', o: [n], s: [n + 74] });
    }
    blocks.push({ kind: 'single', o: [20], s: [] });
    blocks.push({ kind: 'cluster', o: [21], s: [22, 94] });
    blocks.push({ kind: 'simple', o: [23], s: [95] });
    blocks.push({ kind: 'cluster', o: [24, 25], s: [26, 96, 97] });
    blocks.push({ kind: 'cluster', o: [27, 28], s: [29, 98, 99] });
    blocks.push({ kind: 'cluster', o: [30], s: [31, 100] });
    blocks.push({ kind: 'cluster', o: [32, 33], s: [34, 101, 102] });
    blocks.push({ kind: 'trail', o: range(68, 74), s: range(75, 78) });
    blocks.push({ kind: 'single', o: [35, 36], s: [] });
    blocks.push({ kind: 'replay', o: [37, 38], s: [39] });
    blocks.push({ kind: 'single', o: [40], s: [] });
    for (const n of range(41, 67)) {
        blocks.push({ kind: 'simple', o: [n], s: [n + 62] });
    }
    blocks.push({ kind: 'whole', o: [], s: [130], summarises: [22, 29, 31] });
    blocks.push({ kind: 'whole', o: [], s: [131], summarises: [22, 29, 31, 92, 98, 99, 117, 122, 126] });
    for (const b of blocks) {
        b.id = String((b.o[0] ?? b.s[0])).padStart(2, '0');
    }
    return blocks;
}

/** Step numbers (integers) in README order. */
export function pairOrder() {
    return pairBlocks().flatMap((b) => [...b.o, ...b.s]);
}

/** The OmniSyn screen each non-claim OmniSyn step shows (claim views are Screen 4). */
export const SCREEN_OF = new Map([[22, 6], [26, 2], [29, 6], [31, 6], [34, 7], [39, 3], [130, 6], [131, 3]]);

/** Steps that have no OmniSyn partner (plan criterion 6). */
export const UNPAIRED = [1, 2, 3, 4, 20, 35, 36, 40];

/** Required links of K steps (plan section 3, block 68): OmniSyn step -> OpenEMR steps it must link back to. */
export const K_LINKS = new Map([[75, [69, 71, 72, 74]], [78, [69, 71, 72, 74]], [76, [74]], [77, [74]]]);

export const pad = (n) => String(n).padStart(2, '0');
