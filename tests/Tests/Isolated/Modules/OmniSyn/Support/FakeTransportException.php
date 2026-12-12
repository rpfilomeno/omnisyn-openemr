<?php

/**
 * A PSR-18 transport failure. The message is what the client classifies as a timeout or a network error.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

final class FakeTransportException extends RuntimeException implements ClientExceptionInterface
{
    public static function timeout(): self
    {
        return new self('cURL error 28: Operation timed out');
    }

    public static function network(): self
    {
        return new self('Connection refused');
    }
}
