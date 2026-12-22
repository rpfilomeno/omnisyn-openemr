<?php

/**
 * One saved fee-sheet line as the patient printout lists it. Read from OpenEMR only, never sent to OmniSyn.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Print;

final readonly class BillItem
{
    /**
     * @param ?string $fee the line fee as stored (a decimal text such as 2000.00); null when the row has none
     */
    public function __construct(
        public string $codeType,
        public string $code,
        public string $modifier,
        public string $codeText,
        public ?string $fee,
    ) {
    }

    /**
     * The description printed for the line: the stored text, else the code with its modifier.
     */
    public function description(): string
    {
        if ($this->codeText !== '') {
            return $this->codeText;
        }
        return $this->modifier !== '' ? $this->code . ':' . $this->modifier : $this->code;
    }
}
