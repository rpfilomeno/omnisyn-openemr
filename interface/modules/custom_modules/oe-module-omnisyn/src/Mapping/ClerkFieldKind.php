<?php

/**
 * How a clerk-typed value is read: one kind per catalog entry.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

enum ClerkFieldKind
{
    /** Not given, yes or no. Wire text true or false. */
    case TriState;
    /** One value of a closed enum taken from the contract. */
    case Enum;
    /** One value of a closed pick-list owned by the module. */
    case PickList;
    /** Opaque Token from the contract, plus the identity guard. */
    case Token;
    /** Amount, int or decimal, 0 to the contract maximum. */
    case Amount;
    /** Whole number, 0 to the field maximum. */
    case WholeNumber;
    /** Number, int or decimal, 0 to the field maximum. */
    case Number;
}
