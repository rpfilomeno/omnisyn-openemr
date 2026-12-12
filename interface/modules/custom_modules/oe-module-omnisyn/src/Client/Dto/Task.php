<?php

/**
 * A read-only human-in-the-loop task. The module never edits or resolves one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client\Dto;

final readonly class Task
{
    public function __construct(
        public string $taskId,
        public string $taskRef,
        public string $taskType,
        public string $state,
        public string $reason,
        public string $recommendation,
    ) {
    }
}
