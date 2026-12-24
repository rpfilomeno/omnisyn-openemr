<?php

/**
 * A rendered fragment plus the two booleans the browser may act on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

final readonly class PresentedResult
{
    public function __construct(
        public string $state,
        public bool $blocks,
        public bool $needsConfirm,
        public string $html,
        public bool $needsInput = false,
    ) {
    }

    /**
     * @return array{state: string, blocks: bool, needs_confirm: bool, needs_input: bool, html: string}
     */
    public function toArray(): array
    {
        return [
            'state' => $this->state,
            'blocks' => $this->blocks,
            'needs_confirm' => $this->needsConfirm,
            'needs_input' => $this->needsInput,
            'html' => $this->html,
        ];
    }
}
