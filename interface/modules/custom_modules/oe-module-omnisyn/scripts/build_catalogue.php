<?php

/**
 * Developer tool, never loaded at runtime: converts the source SQL dump of the OmniSyn code lists into the JSON files
 * in data/catalogue. Usage: php scripts/build_catalogue.php <dump path> <output directory>. The dump is only read and
 * is never executed. The same dump always gives byte-identical files. It prints nothing and exits 0 on success, 1 on
 * a usage error, an unreadable dump or a dump it cannot convert exactly.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Modules\OmniSyn\Provision\Catalogue\Build\CatalogueBuildCommand;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;

if (PHP_SAPI !== 'cli') {
    return;
}

// The converter itself has no dependencies; only the argument parser comes from the vendor directory.
require_once dirname(__DIR__, 5) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/src/Provision/Catalogue/Build/CatalogueBuilder.php';
require_once dirname(__DIR__) . '/src/Provision/Catalogue/Build/CatalogueBuildCommand.php';

// One array argument takes any number of words, so a wrong count reaches the command, which answers with exit code 1.
$omnisynInput = new ArgvInput(null, new InputDefinition([new InputArgument('paths', InputArgument::IS_ARRAY)]));
$omnisynWords = $omnisynInput->getArgument('paths');
$omnisynPaths = is_array($omnisynWords) ? array_values(array_filter($omnisynWords, is_string(...))) : [];

exit((new CatalogueBuildCommand())->run($omnisynPaths));
