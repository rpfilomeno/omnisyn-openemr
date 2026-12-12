<?php

/**
 * Validated settings form input.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

final readonly class SettingsInput
{
    /**
     * @param array<string, string> $values plain values by setting key
     * @param list<string> $errors untranslated error keys
     */
    public function __construct(
        public array $values,
        public ?string $integrationKey,
        public array $errors,
    ) {
    }
}
