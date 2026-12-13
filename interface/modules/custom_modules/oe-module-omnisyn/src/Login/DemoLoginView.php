<?php

/**
 * What the login picker template renders.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Login;

final readonly class DemoLoginView
{
    /**
     * @param list<DemoLoginEntry> $entries
     * @param ?string $password the demo password; non-null only in prefill mode
     */
    public function __construct(
        public array $entries,
        public bool $prefill,
        public ?string $password,
        public string $scriptUrl,
    ) {
    }
}
