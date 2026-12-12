<?php

/**
 * A mapped body plus visible notes for anything dropped or omitted.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class MappingResult
{
    /**
     * @param array<string, mixed> $body
     * @param list<string> $notes untranslated note keys shown to the user
     */
    public function __construct(public array $body, public array $notes)
    {
    }
}
