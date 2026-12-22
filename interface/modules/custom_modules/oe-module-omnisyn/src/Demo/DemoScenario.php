<?php

/**
 * One demo scenario of the fee sheet dropdown: the code lines to add and the toolbar values to fill.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Demo;

final readonly class DemoScenario
{
    /**
     * @param list<DemoScenarioCode> $codes
     * @param array<string, string> $extra clerk field key => typed text
     * @param list<array{type: string, amount: string}> $oncologyLines
     * @param string $provider display name of the rendering provider to select, or an empty string
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $patient,
        public array $codes,
        public ?string $claimType,
        public ?string $careSetting,
        public ?string $gross,
        public array $extra,
        public array $oncologyLines,
        public ?string $encounterDate,
        public bool $afterBackoffice,
        public string $provider,
    ) {
    }

    /**
     * @param list<DemoScenarioCode> $codes
     */
    public function withCodes(array $codes): self
    {
        return new self(
            $this->id,
            $this->title,
            $this->patient,
            $codes,
            $this->claimType,
            $this->careSetting,
            $this->gross,
            $this->extra,
            $this->oncologyLines,
            $this->encounterDate,
            $this->afterBackoffice,
            $this->provider,
        );
    }

    /**
     * What the browser needs to apply the scenario. Codes, their stored descriptions and amounts only: no patient data.
     *
     * @return array{
     *     id: string,
     *     codes: list<array{type: string, code: string, description: string, fee: string}>,
     *     claimType: string,
     *     careSetting: string,
     *     gross: string,
     *     extra: array<string, string>,
     *     lines: list<array{type: string, amount: string}>,
     *     provider: string
     * }
     */
    public function fillData(): array
    {
        return [
            'id' => $this->id,
            'codes' => array_map(
                static fn(DemoScenarioCode $code): array => ['type' => $code->type, 'code' => $code->code, 'description' => $code->description, 'fee' => $code->fee],
                $this->codes,
            ),
            'claimType' => $this->claimType ?? '',
            'careSetting' => $this->careSetting ?? '',
            'gross' => $this->gross ?? '',
            'extra' => $this->extra,
            'lines' => $this->oncologyLines,
            'provider' => $this->provider,
        ];
    }
}
