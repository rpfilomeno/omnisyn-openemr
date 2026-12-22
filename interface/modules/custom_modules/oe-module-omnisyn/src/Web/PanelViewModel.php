<?php

/**
 * Display facts of one claim result for the panel template. Pure: it only picks, orders and formats text.
 * Amounts are passed through exactly as returned; arithmetic is used for the split bar widths only.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use OpenEMR\Modules\OmniSyn\Client\Dto\Advisory;
use OpenEMR\Modules\OmniSyn\Client\Dto\ClaimResult;

final readonly class PanelViewModel
{
    /**
     * The payer buckets in the order the split bar and the table show them: key and label.
     */
    private const BUCKETS = [
        'corp' => 'Corporate',
        'subsidy' => 'Subsidy',
        'ip' => 'Insurance',
        'medisave' => 'MediSave',
        'cash' => 'Cash',
    ];

    /**
     * @param list<array{key: string, label: string, value: int|float|null}> $rows
     * @param list<array{key: string, label: string, width: string}> $segments widths in percent, two decimals, sum 100.00
     * @param list<string> $checklist de-duplicated, in API order
     * @param list<string> $chips one advisory code per advisory, in API order
     * @param list<Advisory> $bannerAdvisories the advisories whose text is not already the card's one line
     */
    public function __construct(
        public string $status,
        public string $statusLabel,
        public ?string $message,
        public array $rows,
        public array $segments,
        public array $checklist,
        public array $chips,
        public ?string $encounterDate,
        public ?string $patientToken,
        public ?string $claimType,
        public ?string $responseSeconds,
        public bool $canPrint,
        public array $bannerAdvisories = [],
    ) {
    }

    public static function from(ClaimResult $result, PanelContext $context = new PanelContext()): self
    {
        $settlement = $result->settlement;
        $values = [
            'corp' => $settlement->corp,
            'subsidy' => $settlement->subsidy,
            'ip' => $settlement->ip,
            'medisave' => $settlement->medisave,
            'cash' => $settlement->cash,
        ];
        $rows = [];
        $positive = [];
        foreach (self::BUCKETS as $key => $label) {
            $rows[] = ['key' => $key, 'label' => $label, 'value' => $values[$key]];
            $value = $values[$key];
            if ($value !== null && $value > 0) {
                $positive[$key] = $value;
            }
        }

        $checklist = [];
        $chips = [];
        foreach ($result->advisories as $advisory) {
            if ($advisory->code !== '') {
                $chips[] = $advisory->code;
            }
            foreach ($advisory->checklist as $entry) {
                if ($entry !== '' && !in_array($entry, $checklist, true)) {
                    $checklist[] = $entry;
                }
            }
        }

        $message = self::message($result);
        $banner = array_values(array_filter(
            $result->advisories,
            static fn (Advisory $advisory): bool => $advisory->message !== $message || $advisory->code !== '' || $advisory->recommendation !== null,
        ));

        return new self(
            $result->status,
            self::statusLabel($result->status),
            $message,
            $rows,
            self::segments($positive),
            $checklist,
            $chips,
            self::clean($context->encounterDate),
            self::clean($context->patientToken),
            self::clean($context->claimType),
            self::seconds($context->responseMs),
            $result->status !== 'BLOCKED' && $result->status !== 'UNPRICED',
            $banner,
        );
    }

    private static function statusLabel(string $status): string
    {
        return $status === 'UNPRICED' ? 'NOT PRICED' : str_replace('_', ' ', $status);
    }

    /**
     * The first advisory message, else the first blocking reason. Nothing is made up.
     */
    private static function message(ClaimResult $result): ?string
    {
        foreach ($result->advisories as $advisory) {
            if ($advisory->message !== '') {
                return $advisory->message;
            }
        }
        foreach ($result->blocking as $item) {
            if ($item->reason !== '') {
                return $item->reason;
            }
        }
        return null;
    }

    /**
     * Whole hundredths of a percent, shared by the largest remainder so the widths always add up to 100.00
     * and none is more than 0.01 away from its true share.
     *
     * @param array<string, int|float> $positive bucket key => amount above zero, in bucket order
     * @return list<array{key: string, label: string, width: string}>
     */
    private static function segments(array $positive): array
    {
        $sum = array_sum($positive);
        if ($positive === [] || $sum <= 0) {
            return [];
        }
        $units = [];
        $remainders = [];
        foreach ($positive as $key => $value) {
            $exact = $value / $sum * 10000;
            $units[$key] = (int) floor($exact);
            $remainders[$key] = $exact - $units[$key];
        }
        $missing = 10000 - array_sum($units);
        $order = array_keys($remainders);
        // Largest remainder first; equal remainders keep the bucket order.
        usort($order, static fn (string $a, string $b): int => $remainders[$b] <=> $remainders[$a]);
        foreach (array_slice($order, 0, max(0, $missing)) as $key) {
            $units[$key]++;
        }
        $segments = [];
        foreach ($units as $key => $hundredths) {
            $segments[] = [
                'key' => $key,
                'label' => self::BUCKETS[$key] ?? $key,
                'width' => sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100),
            ];
        }
        return $segments;
    }

    private static function seconds(?int $milliseconds): ?string
    {
        if ($milliseconds === null || $milliseconds < 0) {
            return null;
        }
        return sprintf('%d.%d', intdiv($milliseconds, 1000), intdiv($milliseconds % 1000, 100));
    }

    private static function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }
}
