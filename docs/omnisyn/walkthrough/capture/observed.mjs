/**
 * Writes capture/observed.json. A record is merged by its step id, so a run of one group never drops the
 * records of another group, and every other top-level key of the file is kept; records of an older capture version are dropped, because they describe steps
 * that no longer exist under the same number. The file holds statuses, counts and masked page text only.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
export const OBSERVED_FILE = join(HERE, 'observed.json');

export function readObserved(version) {
    try {
        const file = JSON.parse(readFileSync(OBSERVED_FILE, 'utf8'));
        const records = Array.isArray(file.observed) ? file.observed : [];
        return records.filter((record) => record.version === version);
    } catch {
        return [];
    }
}

/** The top-level keys of the file other than the records (dropdownDemo, styling), kept as they are; same version only. */
function otherKeys(version) {
    try {
        const file = JSON.parse(readFileSync(OBSERVED_FILE, 'utf8'));
        if (file.version !== version) {
            return {};
        }
        return Object.fromEntries(Object.entries(file).filter(([key]) => !['captured_on', 'version', 'observed'].includes(key)));
    } catch {
        return {};
    }
}

/** Merges records into observed.json (by id), keeps the step order, and returns the merged list. */
export function mergeRecords(version, fresh, patch = false) {
    const byId = new Map(readObserved(version).map((record) => [record.id, record]));
    for (const record of fresh) {
        // A capture replaces the record of its step; a patch (counts added later) keeps what is there.
        const stamped = patch ? record : { ...record, capturedOn: new Date().toISOString().slice(0, 10) };
        byId.set(record.id, patch ? { ...(byId.get(record.id) ?? {}), ...stamped, version } : { ...stamped, version });
    }
    const merged = [...byId.values()].sort((a, b) => Number(a.step ?? 0) - Number(b.step ?? 0));
    const report = { ...otherKeys(version), captured_on: new Date().toISOString().slice(0, 10), version, observed: merged };
    writeFileSync(OBSERVED_FILE, JSON.stringify(report, null, 2) + '\n');
    return merged;
}
