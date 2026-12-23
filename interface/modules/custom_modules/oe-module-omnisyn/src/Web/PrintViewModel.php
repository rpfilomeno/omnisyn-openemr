<?php

/**
 * Display facts of the patient printout. Pure: it picks, orders and words things. Every amount keeps its digits as
 * OmniSyn returned them (for an item, as stored in OpenEMR) and is written by PrintMoney: whole amounts without decimals,
 * others with at least two, never rounded; the item fees are never summed here.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use OpenEMR\Modules\OmniSyn\Client\Dto\ClaimResult;
use OpenEMR\Modules\OmniSyn\Print\BillItem;
use OpenEMR\Modules\OmniSyn\Print\Facility;
use OpenEMR\Modules\OmniSyn\Print\FeeTotalMatcher;
use OpenEMR\Modules\OmniSyn\Print\PrintMoney;

final readonly class PrintViewModel
{
    public const SENTENCE_NONE = 'none';
    public const SENTENCE_COVERED = 'covered';
    public const SENTENCE_COVERED_MAF = 'covered_maf';
    public const SENTENCE_OWING = 'owing';

    private const MAF_LABEL = 'Medication Assistance Fund (MAF)';
    private const MAF_SUBLINE = 'Taken off the bill first';

    /**
     * Payer buckets in the order the printout lists them: settlement field => label and plain sub-line.
     */
    private const PAYERS = [
        'corp' => ['Your employer’s plan', 'Employer benefit'],
        'subsidy' => ['Government assistance', ''],
        'ip' => ['Your insurance plan', ''],
        'medisave' => ['Your MediSave', ''],
    ];

    /**
     * @param string $patientToken the pseudonym OmniSyn already knows, printed on paper exactly as given, never altered
     * @param list<array{description: string, fee: string}> $items empty unless the items are listed
     * @param list<array{label: string, subline: string, amount: int|float, amountText: string}> $payers
     * @param ?string $totalText the total bill in the one printout money format
     * @param ?string $cashText what the patient pays in the one printout money format
     */
    public function __construct(
        public ?string $clinicName,
        public ?string $address,
        public ?string $phone,
        public ?string $estimateNo,
        public string $day,
        public string $month,
        public string $year,
        public ?string $patientName,
        public string $patientToken,
        public ?string $claimTypeLabel,
        public int|float|null $total,
        public int|float|null $cash,
        public string $sentence,
        public array $items,
        public bool $itemsListed,
        public array $payers,
        public ?string $totalText = null,
        public ?string $cashText = null,
    ) {
    }

    /**
     * @param list<BillItem> $billItems the saved fee-sheet lines, in id order
     */
    public static function from(
        ClaimResult $result,
        ?Facility $facility,
        ?string $patientName,
        string $patientToken,
        array $billItems,
        ?string $encounterDate,
        \DateTimeImmutable $today,
        ?string $claimType,
        FeeTotalMatcher $matcher = new FeeTotalMatcher(),
    ): self {
        $settlement = $result->settlement;
        $maf = $result->detail?->mafAppliedSgd;
        $gross = $result->detail?->grossWhenMafApplies();
        // With MAF the printout shows the bill before MAF, as the panel does; otherwise settlement.total.
        $total = $gross !== null && $maf !== null ? $gross : $settlement->total;
        $date = self::date($encounterDate, $today);
        $listed = $matcher->matches($billItems, $total);
        $items = [];
        if ($listed) {
            foreach ($billItems as $item) {
                $items[] = ['description' => $item->description(), 'fee' => PrintMoney::format((string) $item->fee)];
            }
        }
        $values = [
            'corp' => $settlement->corp,
            'subsidy' => $settlement->subsidy,
            'ip' => $settlement->ip,
            'medisave' => $settlement->medisave,
        ];
        $payers = [];
        if ($gross !== null && $maf !== null) {
            $payers[] = ['label' => self::MAF_LABEL, 'subline' => self::MAF_SUBLINE, 'amount' => $maf, 'amountText' => PrintMoney::format($maf)];
        }
        foreach (self::PAYERS as $key => [$label, $subline]) {
            $value = $values[$key];
            if ($value !== null && $value > 0) {
                $payers[] = ['label' => $label, 'subline' => $subline, 'amount' => $value, 'amountText' => PrintMoney::format($value)];
            }
        }
        return new self(
            self::clean($facility?->name),
            self::clean($facility?->address),
            self::clean($facility?->phone),
            self::clean($result->claimRef),
            $date->format('j'),
            $date->format('F'),
            $date->format('Y'),
            self::clean($patientName),
            $patientToken,
            self::claimTypeLabel($claimType),
            $total,
            $settlement->cash,
            self::sentence($total, $settlement->cash, $gross !== null && $maf !== null),
            $items,
            $listed,
            $payers,
            $total === null ? null : PrintMoney::format($total),
            $settlement->cash === null ? null : PrintMoney::format($settlement->cash),
        );
    }

    private static function sentence(int|float|null $total, int|float|null $cash, bool $mafShown): string
    {
        if ($total === null || $cash === null) {
            return self::SENTENCE_NONE;
        }
        if ($cash > 0) {
            return self::SENTENCE_OWING;
        }
        return $mafShown ? self::SENTENCE_COVERED_MAF : self::SENTENCE_COVERED;
    }

    /**
     * The encounter date when it reads as a date, else today.
     */
    private static function date(?string $encounterDate, \DateTimeImmutable $today): \DateTimeImmutable
    {
        if ($encounterDate !== null) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($encounterDate, 0, 10));
            $problems = \DateTimeImmutable::getLastErrors();
            // A rolled-over date such as 2026-02-30 is a warning, not an error: it falls back to today too.
            if ($parsed !== false && ($problems === false || ($problems['warning_count'] === 0 && $problems['error_count'] === 0))) {
                return $parsed;
            }
        }
        return $today;
    }

    private static function claimTypeLabel(?string $claimType): ?string
    {
        $label = self::clean($claimType);
        return $label === null ? null : ucfirst(strtolower(str_replace('_', ' ', $label)));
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
