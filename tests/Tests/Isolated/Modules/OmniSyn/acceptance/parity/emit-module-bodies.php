<?php

/**
 * Emits, as JSON on stdout, the validate body the module's real parser and mapper build for every reference
 * scenario (identity controls S41 and ERR-28 excluded): {"S02": {"body": {...}, "notes": [...]}, ...}. Used by
 * parity-runner.mjs --via-module. Needs no PHPUnit and no database: only the module sources, the test Support classes and
 * the vendor autoloader of the openemr image.
 *
 * Usage: php emit-module-bodies.php [service-date]
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

$root = dirname(__DIR__, 7);
spl_autoload_register(static function (string $class) use ($root): void {
    $maps = [
        'OpenEMR\\Modules\\OmniSyn\\' => $root . '/interface/modules/custom_modules/oe-module-omnisyn/src/',
        'OpenEMR\\Tests\\' => $root . '/tests/Tests/',
    ];
    foreach ($maps as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require_once $file;
                return;
            }
        }
    }
}, true, true);
require_once $root . '/vendor/autoload.php';

use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ClerkChain;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ClerkPost;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ParityReference;

$date = $argv[1] ?? ClerkChain::SERVICE_DATE;
if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) {
    fwrite(STDERR, "bad service date\n");
    exit(2);
}

$out = [];
foreach (ParityReference::entries() as $entry) {
    if ((($entry['class'] === 'R' || $entry['partialStep'] !== null) && array_diff(array_keys($entry['payload']), ParityReference::legacySendableKeys()) === []) || in_array($entry['id'], ClerkPost::IDENTITY_IDS, true)) {
        continue;
    }
    if (array_key_exists('patient_name', $entry['payload']) || array_key_exists('nric', $entry['payload'])) {
        continue;
    }
    // A build failure is not caught: the emitter then exits non-zero and the runner sends nothing.
    // The encounter date is the fixture's own service_date when it has one (S29, S33: the pre/post window hangs on it), else today.
    $encounterDate = is_string($entry['payload']['service_date'] ?? null) ? $entry['payload']['service_date'] : $date;
    $result = ClerkChain::run(ClerkPost::fromPayload($entry['payload']), $entry['patient'], $encounterDate);
    $out[$entry['id']] = ['body' => $result['body'], 'notes' => $result['notes']];
}
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), "\n";
