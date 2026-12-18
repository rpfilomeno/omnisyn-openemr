<?php

/**
 * A PSR-3 logger that keeps the messages it was given, for the demo scenario tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Demo;

use Psr\Log\AbstractLogger;

final class CollectingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $entries = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->entries[] = (string) $message;
    }
}
