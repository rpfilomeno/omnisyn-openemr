<?php

/**
 * PatientNameAccess over OpenEMR's patient demographics ACL (section patients, value demo).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use OpenEMR\Common\Acl\AclMain;

final readonly class OpenEmrPatientNameAccess implements PatientNameAccess
{
    /**
     * @param ?\Closure(string, string): bool $coreCheck given section and value; tests inject a fake
     */
    public function __construct(private ?\Closure $coreCheck = null)
    {
    }

    public function mayReadPatientName(): bool
    {
        $check = $this->coreCheck ?? static fn (string $section, string $value): bool => AclMain::aclCheckCore($section, $value);
        return $check('patients', 'demo');
    }
}
