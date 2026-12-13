<?php

/**
 * An EnvReader fake that records every variable the code under test asks for.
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

final class RecordingEnvReader implements EnvReader
{
    /** @var list<string> EnvVar case names, in the order they were read */
    public array $reads = [];

    private readonly FakeEnvReader $inner;

    /**
     * @param array<string, string> $values by EnvVar case name
     */
    public function __construct(array $values = [])
    {
        $this->inner = new FakeEnvReader($values);
    }

    public function get(EnvVar $name): ?string
    {
        $this->reads[] = $name->name;
        return $this->inner->get($name);
    }

    public function anySet(): bool
    {
        return $this->inner->anySet();
    }
}
