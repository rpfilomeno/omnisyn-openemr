<?php

/**
 * PSR-3 logger that records every record for later inspection.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use Psr\Log\AbstractLogger;
use Stringable;

final class SpyLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    /**
     * @param array<mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => is_string($level) ? $level : var_export($level, true),
            'message' => $message instanceof Stringable ? $message->__toString() : $message,
            'context' => $context,
        ];
    }

    /**
     * Everything the logger saw, flattened to one string (exceptions rendered with their message and trace).
     */
    public function dump(): string
    {
        $out = '';
        foreach ($this->records as $record) {
            $out .= $record['level'] . '|' . $record['message'] . '|';
            $out .= self::flatten($record['context']) . "\n";
        }
        return $out;
    }

    private static function flatten(mixed $value): string
    {
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $k => $v) {
                $parts[] = $k . '=' . self::flatten($v);
            }
            return '[' . implode(',', $parts) . ']';
        }
        if ($value instanceof \Throwable) {
            return $value::class . ':' . $value->getMessage() . ':' . $value->getTraceAsString();
        }
        if (is_object($value)) {
            return $value::class . ':' . print_r($value, true);
        }
        return var_export($value, true);
    }
}
