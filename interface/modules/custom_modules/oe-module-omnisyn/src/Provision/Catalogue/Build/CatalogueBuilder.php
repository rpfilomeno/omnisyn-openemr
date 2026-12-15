<?php

/**
 * Developer tool, not loaded at runtime: converts the source SQL dump of the OmniSyn code lists into the JSON data
 * files the seeder reads. It reads the dump's INSERT tuples only and never executes any SQL. The output is
 * deterministic: rows sorted by code, fixed key order, one row per line.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision\Catalogue\Build;

/**
 * @phpstan-type Atom array{kind: string, text: string}
 */
final readonly class CatalogueBuilder
{
    public const FILE_TOSP = 'tosp.json';
    public const FILE_SERVICES = 'services.json';
    public const FILE_ICD10 = 'icd10.json';
    public const FILE_SUPERBILL = 'superbill.json';
    public const FILE_MANIFEST = 'manifest.json';

    private const CODE_COLUMNS = [
        'code', 'code_type', 'code_text', 'code_text_short', 'modifier', 'units', 'fee', 'superbill', 'related_code',
        'taxrates', 'active', 'reportable', 'financial_reporting',
    ];
    private const ICD_COLUMNS = '(dx_code, formatted_dx_code, valid_for_coding, short_desc, long_desc, active, revision)';
    private const SUPERBILL_COLUMNS = ['list_id', 'option_id', 'title', 'seq', 'activity'];
    private const TOSP_VARIABLE = '@ct_cpt4';
    private const SERVICES_VARIABLE = '@ct_hcpcs';
    private const ICD_TAIL = ' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM icd10_dx_order_code WHERE formatted_dx_code = ';
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * @return array<string, string> file name => file content
     * @throws \UnexpectedValueException when the dump holds anything the seeder cannot reproduce
     */
    public function build(string $dump, string $sourceName): array
    {
        $tosp = [];
        $services = [];
        $icd = [];
        $superbill = [];
        foreach ($this->statements($dump) as $statement) {
            if (preg_match('/^INSERT INTO codes \(([^)]*)\) VALUES\s/', $statement, $head) === 1) {
                $columns = array_map(trim(...), explode(',', $head[1]));
                if ($columns !== self::CODE_COLUMNS) {
                    throw new \UnexpectedValueException('Unexpected codes column list');
                }
                foreach ($this->tuples($this->tokens(substr($statement, strlen($head[0])))) as $tuple) {
                    $row = $this->codeRow($tuple);
                    if ($tuple[1]['text'] === self::TOSP_VARIABLE) {
                        $tosp = $this->add($tosp, $row['code'], $row);
                    } else {
                        $services = $this->add($services, $row['code'], $row);
                    }
                }
            } elseif (str_starts_with($statement, 'INSERT INTO icd10_dx_order_code ' . self::ICD_COLUMNS . ' SELECT ')) {
                $row = $this->icdRow($statement);
                $icd = $this->add($icd, $row['dx_code'], $row);
            } elseif (preg_match('/^INSERT INTO list_options \(([^)]*)\) VALUES\s/', $statement, $head) === 1) {
                $columns = array_map(trim(...), explode(',', $head[1]));
                if ($columns !== self::SUPERBILL_COLUMNS) {
                    throw new \UnexpectedValueException('Unexpected list_options column list');
                }
                foreach ($this->tuples($this->tokens(substr($statement, strlen($head[0])))) as $tuple) {
                    $row = $this->superbillRow($tuple);
                    $superbill = $this->add($superbill, $row['option_id'], $row);
                }
            }
        }
        if ($tosp === [] || $services === [] || $icd === [] || $superbill === []) {
            throw new \UnexpectedValueException('The dump lacks one of the code lists');
        }

        $prices = 0;
        foreach ([...$tosp, ...$services] as $row) {
            if ($row['fee'] !== null) {
                $prices++;
            }
        }
        $bands = [];
        foreach ($tosp as $row) {
            if (preg_match('/^TOSP ([0-9A-Z]+)$/D', (string) $row['short'], $found) !== 1) {
                throw new \UnexpectedValueException('A procedure code has a short text that is not TOSP and a band');
            }
            $bands[$found[1]] = true;
        }
        $bands = array_map(strval(...), array_keys($bands));
        usort($bands, strcmp(...));
        $manifest = [
            'source_file' => $sourceName,
            'source_sha256' => hash('sha256', $dump),
            'counts' => [
                'tosp' => count($tosp),
                'services' => count($services),
                'icd10' => count($icd),
                'superbill' => count($superbill),
                'prices' => $prices,
            ],
            'bands' => $bands,
        ];
        return [
            self::FILE_TOSP => $this->lines($tosp),
            self::FILE_SERVICES => $this->lines($services),
            self::FILE_ICD10 => $this->lines($icd),
            self::FILE_SUPERBILL => $this->lines($superbill),
            self::FILE_MANIFEST => json_encode($manifest, self::JSON_FLAGS | JSON_PRETTY_PRINT) . "\n",
        ];
    }

    /**
     * Rows, sorted by their key, one JSON object per line.
     *
     * @param array<string, array<string, string|int|null>> $rows keyed by lower case key
     */
    private function lines(array $rows): string
    {
        $values = array_values($rows);
        usort($values, static fn(array $a, array $b): int => strcmp((string) array_values($a)[0], (string) array_values($b)[0]));
        $encoded = array_map(fn(array $row): string => '    ' . json_encode($row, self::JSON_FLAGS), $values);
        return "[\n" . implode(",\n", $encoded) . "\n]\n";
    }

    /**
     * @param array<string, array<string, string|int|null>> $rows
     * @param array<string, string|int|null> $row
     * @return array<string, array<string, string|int|null>>
     */
    private function add(array $rows, string $key, array $row): array
    {
        $lower = strtolower($key);
        if (array_key_exists($lower, $rows)) {
            throw new \UnexpectedValueException('A key appears twice in the dump');
        }
        $rows[$lower] = $row;
        return $rows;
    }

    /**
     * @param list<array{kind: string, text: string}> $tuple
     * @return array{code: string, text: string, short: string, fee: ?string, superbill: string}
     */
    private function codeRow(array $tuple): array
    {
        if (count($tuple) !== count(self::CODE_COLUMNS)) {
            throw new \UnexpectedValueException('A codes tuple has the wrong number of values');
        }
        if (!in_array($tuple[1]['text'], [self::TOSP_VARIABLE, self::SERVICES_VARIABLE], true) || $tuple[1]['kind'] !== 'variable') {
            throw new \UnexpectedValueException('A codes tuple has an unknown code type');
        }
        $code = $this->string($tuple[0]);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,24}$/D', $code) !== 1) {
            throw new \UnexpectedValueException('A code has an unsupported shape');
        }
        // The seeder writes these columns as constants, so the dump must hold exactly them.
        foreach ([4 => '', 8 => '', 9 => ''] as $index => $expected) {
            if ($this->string($tuple[$index]) !== $expected) {
                throw new \UnexpectedValueException('A codes tuple holds a value the seeder does not write');
            }
        }
        foreach ([5, 10, 11, 12] as $index) {
            if ($tuple[$index] !== ['kind' => 'number', 'text' => '1']) {
                throw new \UnexpectedValueException('A codes tuple holds a value the seeder does not write');
            }
        }
        $fee = null;
        if ($tuple[6]['kind'] === 'number') {
            if (preg_match('/^\d+(\.\d{1,2})?$/D', $tuple[6]['text']) !== 1) {
                throw new \UnexpectedValueException('A fee has an unsupported shape');
            }
            $fee = $tuple[6]['text'];
        } elseif ($tuple[6]['kind'] !== 'null') {
            throw new \UnexpectedValueException('A fee is neither a number nor NULL');
        }
        return [
            'code' => $code,
            'text' => $this->string($tuple[2]),
            'short' => $this->string($tuple[3]),
            'fee' => $fee,
            'superbill' => $this->string($tuple[7]),
        ];
    }

    /**
     * @return array{dx_code: string, formatted: string, short: string, long: string}
     */
    private function icdRow(string $statement): array
    {
        $start = strlen('INSERT INTO icd10_dx_order_code ' . self::ICD_COLUMNS . ' SELECT ');
        $tail = strrpos($statement, self::ICD_TAIL);
        if ($tail === false) {
            throw new \UnexpectedValueException('A diagnosis statement has an unexpected shape');
        }
        $atoms = $this->atoms($this->tokens(substr($statement, $start, $tail - $start)));
        if (count($atoms) !== 7) {
            throw new \UnexpectedValueException('A diagnosis tuple has the wrong number of values');
        }
        $formatted = $this->string($atoms[1]);
        if (substr($statement, $tail + strlen(self::ICD_TAIL)) !== "'" . $formatted . "' AND active = 1)") {
            throw new \UnexpectedValueException('A diagnosis guard does not name its own code');
        }
        if ($this->string($atoms[2]) !== '1' || $atoms[5] !== ['kind' => 'number', 'text' => '1'] || $atoms[6] !== ['kind' => 'number', 'text' => '0']) {
            throw new \UnexpectedValueException('A diagnosis tuple holds a value the seeder does not write');
        }
        return [
            'dx_code' => $this->string($atoms[0]),
            'formatted' => $formatted,
            'short' => $this->string($atoms[3]),
            'long' => $this->string($atoms[4]),
        ];
    }

    /**
     * @param list<array{kind: string, text: string}> $tuple
     * @return array{option_id: string, title: string, seq: int}
     */
    private function superbillRow(array $tuple): array
    {
        if (count($tuple) !== count(self::SUPERBILL_COLUMNS) || $this->string($tuple[0]) !== 'superbill' || $tuple[4] !== ['kind' => 'number', 'text' => '1']) {
            throw new \UnexpectedValueException('A superbill tuple has an unexpected shape');
        }
        if ($tuple[3]['kind'] !== 'number' || preg_match('/^\d+$/D', $tuple[3]['text']) !== 1) {
            throw new \UnexpectedValueException('A superbill sequence is not a whole number');
        }
        return [
            'option_id' => $this->string($tuple[1]),
            'title' => $this->string($tuple[2]),
            'seq' => (int) $tuple[3]['text'],
        ];
    }

    /**
     * @param array{kind: string, text: string} $atom
     */
    private function string(array $atom): string
    {
        if ($atom['kind'] !== 'string') {
            throw new \UnexpectedValueException('A string value was expected');
        }
        return $atom['text'];
    }

    /**
     * Splits the dump at semicolons outside string literals and drops "--" comments.
     *
     * @return list<string>
     */
    private function statements(string $sql): array
    {
        $statements = [];
        $current = '';
        $inString = false;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            if ($inString) {
                $current .= $char;
                if ($char === '\\') {
                    throw new \UnexpectedValueException('A backslash escape is not supported');
                }
                if ($char === "'") {
                    if ($i + 1 < $length && $sql[$i + 1] === "'") {
                        $current .= "'";
                        $i++;
                    } else {
                        $inString = false;
                    }
                }
                continue;
            }
            if ($char === "'") {
                $inString = true;
                $current .= $char;
                continue;
            }
            if ($char === '-' && $i + 1 < $length && $sql[$i + 1] === '-') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end - 1;
                continue;
            }
            if ($char === ';') {
                $statements[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $char;
        }
        if ($inString) {
            throw new \UnexpectedValueException('The dump ends inside a string');
        }
        if (trim($current) !== '') {
            $statements[] = trim($current);
        }
        return $statements;
    }

    /**
     * @return list<array{kind: string, text: string}> kind is punct, string, number, null or variable
     */
    private function tokens(string $text): array
    {
        $tokens = [];
        $pos = 0;
        $length = strlen($text);
        $pattern = '/\G(?:\s+|(?<punct>[(),])|\'(?<string>(?:[^\']++|\'\')*+)\'|(?<number>-?\d+(?:\.\d+)?)|(?<variable>@[A-Za-z_][A-Za-z0-9_]*)|(?<word>[A-Za-z_][A-Za-z0-9_]*))/';
        while ($pos < $length) {
            if (preg_match($pattern, $text, $m, PREG_UNMATCHED_AS_NULL, $pos) !== 1) {
                throw new \UnexpectedValueException('The dump holds a token that cannot be read');
            }
            $pos += strlen($m[0]);
            if ($m['punct'] !== null) {
                $tokens[] = ['kind' => 'punct', 'text' => $m['punct']];
            } elseif ($m['string'] !== null) {
                $tokens[] = ['kind' => 'string', 'text' => str_replace("''", "'", $m['string'])];
            } elseif ($m['number'] !== null) {
                $tokens[] = ['kind' => 'number', 'text' => $m['number']];
            } elseif ($m['variable'] !== null) {
                $tokens[] = ['kind' => 'variable', 'text' => $m['variable']];
            } elseif ($m['word'] !== null) {
                if ($m['word'] !== 'NULL') {
                    throw new \UnexpectedValueException('The dump holds an unexpected word in a value list');
                }
                $tokens[] = ['kind' => 'null', 'text' => 'NULL'];
            }
        }
        return $tokens;
    }

    /**
     * Comma separated atoms without parentheses.
     *
     * @param list<array{kind: string, text: string}> $tokens
     * @return list<array{kind: string, text: string}>
     */
    private function atoms(array $tokens): array
    {
        $atoms = [];
        foreach ($tokens as $index => $token) {
            if ($index % 2 === 1) {
                if ($token !== ['kind' => 'punct', 'text' => ',']) {
                    throw new \UnexpectedValueException('A comma was expected');
                }
                continue;
            }
            if ($token['kind'] === 'punct') {
                throw new \UnexpectedValueException('A value was expected');
            }
            $atoms[] = $token;
        }
        if (count($tokens) % 2 === 0) {
            throw new \UnexpectedValueException('A value list ends with a comma');
        }
        return $atoms;
    }

    /**
     * Parenthesised, comma separated tuples of atoms.
     *
     * @param list<array{kind: string, text: string}> $tokens
     * @return list<list<array{kind: string, text: string}>>
     */
    private function tuples(array $tokens): array
    {
        $open = ['kind' => 'punct', 'text' => '('];
        $close = ['kind' => 'punct', 'text' => ')'];
        $comma = ['kind' => 'punct', 'text' => ','];
        $tuples = [];
        $inside = [];
        $isOpen = false;
        $expectValue = false;
        $expectTuple = true;
        foreach ($tokens as $token) {
            if ($expectTuple) {
                if ($token !== $open) {
                    throw new \UnexpectedValueException('A tuple was expected');
                }
                $isOpen = true;
                $expectTuple = false;
                $expectValue = true;
                $inside = [];
                continue;
            }
            if ($isOpen && $expectValue) {
                if ($token['kind'] === 'punct') {
                    throw new \UnexpectedValueException('A value was expected');
                }
                $inside[] = $token;
                $expectValue = false;
                continue;
            }
            if ($isOpen) {
                if ($token === $comma) {
                    $expectValue = true;
                } elseif ($token === $close) {
                    $tuples[] = $inside;
                    $isOpen = false;
                } else {
                    throw new \UnexpectedValueException('A comma or a closing parenthesis was expected');
                }
                continue;
            }
            if ($token !== $comma) {
                throw new \UnexpectedValueException('A comma between tuples was expected');
            }
            $expectTuple = true;
        }
        if ($isOpen || $expectTuple) {
            throw new \UnexpectedValueException('The tuple list ends early');
        }
        return $tuples;
    }
}
