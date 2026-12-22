<?php

/**
 * The claim type and care setting last checked for one encounter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Panel;

use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;

final readonly class StoredPanel
{
    public ?string $claimType;

    public ?string $careSetting;

    /**
     * A value that is not on the known claim type or care setting list (unknown, empty, tampered) becomes null,
     * so every StoredPanel holds only known values whoever built it.
     */
    public function __construct(?string $claimType, ?string $careSetting)
    {
        $this->claimType = self::known($claimType, ResultPresenter::CLAIM_TYPES);
        $this->careSetting = self::known($careSetting, ResultPresenter::CARE_SETTINGS);
    }

    /**
     * Raw values from the database or a request become a panel; a non-string becomes null and the constructor
     * drops anything not on the known lists.
     */
    public static function parse(mixed $claimType, mixed $careSetting): self
    {
        return new self(
            is_string($claimType) ? $claimType : null,
            is_string($careSetting) ? $careSetting : null,
        );
    }

    /**
     * @param list<string> $known
     */
    private static function known(mixed $value, array $known): ?string
    {
        return is_string($value) && in_array($value, $known, true) ? $value : null;
    }
}
