<?php

/**
 * A Doctrine DBAL exception as a store would throw it, carrying a secret in its message.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use Doctrine\DBAL\Exception;

final class FakeDbalException extends \RuntimeException implements Exception
{
}
