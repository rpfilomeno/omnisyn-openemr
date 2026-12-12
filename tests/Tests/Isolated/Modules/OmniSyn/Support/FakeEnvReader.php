<?php

/**
 * Environment fake keyed by EnvVar case name (BASE_URL, INTEGRATION_KEY, ...). Null and blank values read as unset.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Provision\EnvReader;
use OpenEMR\Modules\OmniSyn\Provision\EnvVar;

final class FakeEnvReader implements EnvReader
{
    /**
     * @param array<string, string> $values by EnvVar case name; the value is returned exactly as given
     */
    public function __construct(public array $values = [])
    {
    }

    public function get(EnvVar $var): ?string
    {
        foreach (array_keys($this->values) as $name) {
            if (!defined(EnvVar::class . '::' . $name)) {
                throw new \InvalidArgumentException('Unknown EnvVar case in the test environment: ' . $name);
            }
        }
        $value = $this->values[$var->name] ?? null;
        if ($value === null || trim($value) === '') {
            return null;
        }
        return $value;
    }

    public function anySet(): bool
    {
        foreach (EnvVar::cases() as $case) {
            if ($this->get($case) !== null) {
                return true;
            }
        }
        return false;
    }
}
