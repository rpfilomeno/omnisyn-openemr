<?php

/**
 * The sum of the line fees posted from the open fee sheet form, in whole cents. Only this total can leave the module.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class BillTotal
{
    /** Largest total that can be sent, in cents (S$100,000,000). */
    public const MAX_CENTS = FeeSheetMapper::MAX_GROSS * 100;

    private function __construct(
        public ?int $cents,
        public bool $unreadable,
        public bool $outOfRange = false,
    ) {
    }

    /**
     * The sum, or one of its parts, is above what can be sent.
     */
    public static function outOfRange(): self
    {
        return new self(null, false, true);
    }

    /**
     * No non-diagnosis line was posted, so there is nothing to sum.
     */
    public static function none(): self
    {
        return new self(null, false);
    }

    /**
     * A counted line had a price that is not a plain decimal with at most two decimals.
     */
    public static function unreadable(): self
    {
        return new self(null, true);
    }

    public static function ofCents(int $cents): self
    {
        return new self($cents, false);
    }

    public function hasLines(): bool
    {
        return $this->cents !== null;
    }

    public function isTooLarge(): bool
    {
        return $this->outOfRange || ($this->cents !== null && $this->cents > self::MAX_CENTS);
    }
}
