<?php

/**
 * Boundary parser: turns the posted omnisyn_extra and omnisyn_lines arrays into ClerkFields.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final class ClerkFieldParser
{
    public const NOTE_MORE_DROPPED = 'More values typed in the OmniSyn panel were not valid and were not sent.';

    private const MAX_NOTES = 10;

    /**
     * A value that fails its rule is dropped with one generic note, never rewritten, never echoed.
     * Empty text means "not given" and is left out without a note.
     *
     * @param array<array-key, mixed> $extra posted omnisyn_extra: key to text
     * @param array<array-key, mixed> $lines posted omnisyn_lines: list of rows
     */
    public function parse(array $extra, array $lines): ClerkParseResult
    {
        $notes = [];
        $fields = ClerkFieldCatalog::fields();
        foreach (array_keys($extra) as $key) {
            if (!is_string($key) || !isset($fields[$key])) {
                $notes[] = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;
            }
        }
        $values = [];
        foreach ($fields as $key => $field) {
            if (!array_key_exists($key, $extra)) {
                continue;
            }
            $raw = $extra[$key];
            if (!is_string($raw)) {
                $notes[] = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;
                continue;
            }
            $text = trim($raw);
            if ($text === '') {
                continue;
            }
            $value = ClerkFieldCatalog::parseText($field, $text);
            if ($value === null) {
                $notes[] = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;
                continue;
            }
            $values[$key] = $value;
        }

        $items = [];
        foreach ($lines as $row) {
            if (!is_array($row)) {
                $notes[] = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;
                continue;
            }
            $item = $this->lineItem($row, $notes);
            if ($item === null) {
                continue;
            }
            if (count($items) >= ClerkFieldCatalog::MAX_LINE_ITEMS) {
                $notes[] = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;
                continue;
            }
            $items[] = $item;
        }
        return new ClerkParseResult(new ClerkFields($values, $items), $this->boundNotes($notes));
    }

    /**
     * Identical notes are shown once and the list is capped, so a posted flood cannot make a flood of notes.
     *
     * @param list<string> $notes
     * @return list<string>
     */
    private function boundNotes(array $notes): array
    {
        $distinct = array_values(array_unique($notes));
        if (count($distinct) <= self::MAX_NOTES) {
            return $distinct;
        }
        $kept = array_slice($distinct, 0, self::MAX_NOTES);
        $kept[] = self::NOTE_MORE_DROPPED;
        return $kept;
    }

    /**
     * @param array<array-key, mixed> $row
     * @param list<string> $notes
     * @return array<string, string|int|float>|null
     */
    private function lineItem(array $row, array &$notes): ?array
    {
        $item = [];
        $given = false;
        $bad = false;
        foreach ($row as $key => $raw) {
            if (!is_string($key) || !in_array($key, ClerkFieldCatalog::LINE_ITEM_KEYS, true)) {
                // Free text keys such as drug_name never ride along.
                $notes[] = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;
                continue;
            }
            if (!is_string($raw)) {
                $notes[] = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;
                $bad = true;
                continue;
            }
            $text = trim($raw);
            if ($text === '') {
                continue;
            }
            $given = true;
            $value = $this->lineValue($key, $text);
            if ($value === null) {
                $notes[] = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;
                $bad = true;
                continue;
            }
            $item[$key] = $value;
        }
        if ($bad || !$given) {
            return null;
        }
        if (!isset($item['type'], $item['amount'])) {
            // A row needs both a type and an amount.
            $notes[] = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;
            return null;
        }
        return $item;
    }

    private function lineValue(string $key, string $text): string|int|float|null
    {
        if ($key === 'type') {
            return in_array($text, ClerkFieldCatalog::LINE_ITEM_TYPES, true) ? $text : null;
        }
        if ($key === 'amount') {
            $amount = ClerkFieldCatalog::number($text);
            return ClerkFieldCatalog::amountAllowed($amount) ? $amount : null;
        }
        return ClerkFieldCatalog::tokenAllowed($text) ? $text : null;
    }
}
