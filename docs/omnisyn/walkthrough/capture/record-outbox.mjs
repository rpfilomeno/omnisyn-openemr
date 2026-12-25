/**
 * Adds the outbox row counts of a replay step to observed.json. The orchestrator reads them with SQL on the
 * OpenEMR database (counts and state only, never the key or a payload) and records them here, so the README
 * can print what happened to the queued check. No network call, no secret.
 *
 * Usage: node record-outbox.mjs --step replay-late-1 --waiting 1 --delivered 0 --failed 0
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { mergeRecords, readObserved } from './observed.mjs';
import process from 'node:process';

const HERE = dirname(fileURLToPath(import.meta.url));
const { version } = JSON.parse(readFileSync(join(HERE, 'scenarios.json'), 'utf8'));
const COUNTS = ['waiting', 'delivered', 'failed'];

function argument(name) {
    const index = process.argv.indexOf(`--${name}`);
    return index >= 0 ? process.argv[index + 1] : undefined;
}

const stepId = argument('step');
if (!stepId || !readObserved(version).some((r) => r.id === stepId)) {
    process.stderr.write('Usage: node record-outbox.mjs --step <replay-late-1|replay-late-2> [--waiting N] [--delivered N] [--failed N]\n(the step must already be captured)\n');
    process.exit(2);
}
const outbox = {};
for (const name of COUNTS) {
    const raw = argument(name);
    if (raw === undefined) {
        continue;
    }
    if (!/^\d+$/.test(raw)) {
        process.stderr.write(`--${name} must be a whole number\n`);
        process.exit(2);
    }
    outbox[name] = Number.parseInt(raw, 10);
}
if (Object.keys(outbox).length === 0) {
    process.stderr.write('Give at least one of --waiting, --delivered, --failed\n');
    process.exit(2);
}
mergeRecords(version, [{ id: stepId, outbox }], true);
process.stdout.write(`outbox counts recorded for ${stepId}\n`);
