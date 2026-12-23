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
     * Static, translatable texts by payer kind: the label, the one-line description (null: none) and what the
     * counter does (null: a dash). The counter wording is a workflow instruction the engine does not return.
     */
    private const KINDS = [
        'maf' => ['label' => 'MAF assistance', 'description' => 'Taken off first, so it is never paid twice', 'action' => 'Deduct before any payer'],
        'corp' => ['label' => 'Employer plan', 'description' => null, 'action' => 'Submit with itemised bill'],
        'subsidy' => ['label' => 'Government subsidy', 'description' => null, 'action' => null],
        'ip' => ['label' => 'Shield plan', 'description' => null, 'action' => 'Submit balance + employer settlement letter'],
        'medisave' => ['label' => 'MediSave', 'description' => null, 'action' => 'MediSave form (MCAF)'],
        'cash' => ['label' => 'Patient cash', 'description' => null, 'action' => 'Collect at counter'],
    ];

    /**
     * @param list<array{key: string, step: int, label: string, suffix: ?string, description: ?string, descriptionIsData: bool, counterAction: ?string, value: int|float|null, display: ?string}> $rows
     * @param list<array{key: string, label: string, width: string}> $segments widths in percent, two decimals, sum 100.00
     * @param list<string> $checklist de-duplicated, in API order
     * @param list<array{code: string, count: int}> $chips one entry per distinct advisory code, in first-seen order
     * @param list<Advisory> $bannerAdvisories the advisories whose text is not already the card's one line
     * @param ?string $billDisplay the Bill figure, S$ prefixed; null when the API gave none
     * @param ?string $patientPaysDisplay
     * @param ?string $totalDisplay the table footer figure; null when the API gave none
     * @param ?string $claimableDisplay set only when MAF was applied: the part the payers claim (settlement.total)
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
        public ?string $billDisplay = null,
        public ?string $patientPaysDisplay = null,
        public ?string $totalDisplay = null,
        public ?string $claimableDisplay = null,
    ) {
    }

    public static function from(ClaimResult $result, PanelContext $context = new PanelContext()): self
    {
        $settlement = $result->settlement;
        $detail = $result->detail;
        $values = [
            'maf' => $detail?->mafAppliedSgd,
            'corp' => $settlement->corp,
            'subsidy' => $settlement->subsidy,
            'ip' => $settlement->ip,
            'medisave' => $settlement->medisave,
            'cash' => $settlement->cash,
        ];
        $gross = $detail !== null && $detail->mafAppliedSgd !== null && $detail->mafAppliedSgd > 0
            ? $detail->grossBeforeMafSgd
            : null;
        $rows = [];
        $positive = [];
        $step = 0;
        foreach (self::KINDS as $key => $kind) {
            $value = $values[$key];
            if ($key === 'maf' && !($value !== null && $value > 0)) {
                continue;
            }
            $step++;
            $suffix = match ($key) {
                'corp' => $detail?->employerPlan,
                'ip' => $detail?->ipPlanId,
                default => null,
            };
            $description = $kind['description'];
            $isData = false;
            if ($key === 'ip' && $detail?->ipPlanName !== null) {
                $description = $detail->ipPlanName;
                $isData = true;
            } elseif ($key === 'cash' && $value !== null && $value <= 0) {
                $description = 'Nothing left to pay';
            }
            $rows[] = [
                'key' => $key,
                'step' => $step,
                'label' => $kind['label'],
                'suffix' => $suffix,
                'description' => $description,
                'descriptionIsData' => $isData,
                'counterAction' => $kind['action'],
                'value' => $value,
                'display' => $value === null ? null : self::money($value),
            ];
            if ($value !== null && $value > 0) {
                $positive[$key] = $value;
            }
        }

        $checklist = [];
        $counts = [];
        $codes = [];
        foreach ($result->advisories as $advisory) {
            if ($advisory->code !== '') {
                if (!isset($counts[$advisory->code])) {
                    $codes[] = $advisory->code;
                    $counts[$advisory->code] = 0;
                }
                $counts[$advisory->code]++;
            }
            foreach ($advisory->checklist as $entry) {
                if ($entry !== '' && !in_array($entry, $checklist, true)) {
                    $checklist[] = $entry;
                }
            }
        }

        $chips = [];
        foreach ($codes as $code) {
            $chips[] = ['code' => $code, 'count' => $counts[$code]];
        }

        $message = self::message($result);
        $total = $settlement->total;
        $bill = $gross ?? $total;
        $banner = array_values(array_filter(
            $result->advisories,
            static fn (Advisory $advisory): bool => $advisory->message !== $message || $advisory->code !== '' || $advisory->recommendation !== null,
        ));

        return new self(
            $result->status,
            self::statusLabel($result->status),
            $message,
            $rows,
            // No bar while the Bill is unknown: an unpriced claim has nothing to split.
            $result->status === 'UNPRICED' || $bill === null ? [] : self::segments($positive),
            $checklist,
            $chips,
            self::clean($context->encounterDate),
            self::clean($context->patientToken),
            self::clean($context->claimType),
            self::seconds($context->responseMs),
            $result->status !== 'BLOCKED' && $result->status !== 'UNPRICED',
            $banner,
            $bill === null ? null : self::money($bill),
            $settlement->cash === null ? null : self::money($settlement->cash),
            $bill === null ? null : self::money($bill),
            $gross !== null && $total !== null ? self::money($total) : null,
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
     * @param array<string, int|float> $positive payer key => amount above zero, in row order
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
                'label' => self::KINDS[$key]['label'] ?? $key,
                'width' => sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100),
            ];
        }
        return $segments;
    }

    /**
     * "S$" and the amount exactly as returned; only the integer part gets thousands separators.
     */
    private static function money(int|float $value): string
    {
        $text = json_encode($value, JSON_THROW_ON_ERROR);
        $sign = '';
        if (str_starts_with($text, '-')) {
            $sign = '-';
            $text = substr($text, 1);
        }
        $parts = explode('.', $text, 2);
        $whole = preg_replace('/\B(?=(\d{3})+$)/', ',', $parts[0]) ?? $parts[0];
        return 'S$' . $sign . $whole . (isset($parts[1]) ? '.' . $parts[1] : '');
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
