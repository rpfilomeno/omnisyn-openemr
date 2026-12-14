<?php

/**
 * Validated clerk pass-through values. The constructor re-checks every entry against the catalog.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class ClerkFields
{
    /**
     * @param array<string, bool|int|float|string> $values by wire key
     * @param list<array<string, string|int|float>> $lineItems
     * @throws \InvalidArgumentException when an entry is not valid for the catalog
     */
    public function __construct(
        public array $values = [],
        public array $lineItems = [],
    ) {
        foreach ($values as $key => $value) {
            $field = ClerkFieldCatalog::find($key);
            if ($field === null || !ClerkFieldCatalog::accepts($field, $value)) {
                throw new \InvalidArgumentException('Clerk field is not valid.');
            }
        }
        if (count($lineItems) > ClerkFieldCatalog::MAX_LINE_ITEMS) {
            throw new \InvalidArgumentException('Too many line items.');
        }
        foreach ($lineItems as $row) {
            if (!ClerkFieldCatalog::acceptsLineItem($row)) {
                throw new \InvalidArgumentException('Clerk line item is not valid.');
            }
        }
    }

    public function isEmpty(): bool
    {
        return $this->values === [] && $this->lineItems === [];
    }
}
