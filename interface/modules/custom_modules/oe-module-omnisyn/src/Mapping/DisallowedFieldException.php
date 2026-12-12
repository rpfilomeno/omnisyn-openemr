<?php

/**
 * Raised when a body key is outside the closed allow-list.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final class DisallowedFieldException extends \LogicException
{
    public function __construct(string $where)
    {
        parent::__construct('A field outside the allow-list was present in the ' . $where . ' body.');
    }
}
