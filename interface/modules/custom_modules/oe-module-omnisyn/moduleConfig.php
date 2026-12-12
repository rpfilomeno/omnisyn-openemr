<?php

/**
 * Config entry used by the Module Manager: opens the settings page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\HttpFoundation\RedirectResponse;

require_once dirname(__FILE__, 4) . '/globals.php';

$webRoot = OEGlobalsBag::getInstance()->getWebRoot();
(new RedirectResponse($webRoot . '/interface/modules/custom_modules/oe-module-omnisyn/public/settings.php'))->send();
exit;
