<?php

/**
 * Developer tool, not loaded at runtime: the command behind scripts/build_catalogue.php. Reads the dump, writes the JSON
 * files, returns the exit code. It prints nothing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision\Catalogue\Build;

final readonly class CatalogueBuildCommand
{
    private const EXIT_OK = 0;
    private const EXIT_FAILED = 1;

    /**
     * @param list<string> $arguments the dump path and the output directory
     * @return int 0 on success; 1 on a usage error, an unreadable dump or a dump that cannot be converted exactly
     */
    public function run(array $arguments): int
    {
        if (count($arguments) !== 2) {
            return self::EXIT_FAILED;
        }
        [$dumpPath, $outputDir] = $arguments;
        $dump = is_file($dumpPath) ? file_get_contents($dumpPath) : false;
        if ($dump === false) {
            return self::EXIT_FAILED;
        }
        if (!is_dir($outputDir) && !mkdir($outputDir, 0775, true)) {
            return self::EXIT_FAILED;
        }
        try {
            $files = (new CatalogueBuilder())->build($dump, basename($dumpPath));
        } catch (\UnexpectedValueException) {
            return self::EXIT_FAILED;
        }
        foreach ($files as $name => $content) {
            if (file_put_contents($outputDir . '/' . $name, $content) === false) {
                return self::EXIT_FAILED;
            }
        }
        return self::EXIT_OK;
    }
}
