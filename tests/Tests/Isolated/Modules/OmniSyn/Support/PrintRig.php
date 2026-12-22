<?php

/**
 * Wires the real PrintController on the controller rig and fake readers for name, facility and billing lines.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Mapping\EncounterHeader;
use OpenEMR\Modules\OmniSyn\Print\BillItem;
use OpenEMR\Modules\OmniSyn\Print\Facility;
use OpenEMR\Modules\OmniSyn\Web\PrintController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;

final class PrintRig
{
    public const NAME = 'Tan Siew Lan';

    public ControllerRig $rig;
    public FakePatientNameReader $names;
    public FakeFacilityReader $facilities;
    public FakeBillingLineReader $billing;
    public RecordingPrintAuditor $auditor;
    public RecordingRefusalAuditor $refusals;
    public FakePatientNameAccess $nameAccess;
    public ?JsonResponse $response = null;

    public function __construct(
        TestCase $case,
        ?string $name = self::NAME,
        ?Facility $facility = new Facility('Raffles Oncology Clinic', '1 Orchard Road, Singapore', '+65 6000 0000'),
        ?string $serviceDate = '2026-12-15',
        bool $mayReadName = true,
    ) {
        $this->rig = new ControllerRig($case);
        $this->rig->encounters->add(ControllerRig::PID, ControllerRig::ENCOUNTER, new EncounterHeader($serviceDate, ControllerRig::FACILITY));
        $this->names = new FakePatientNameReader($name);
        $this->facilities = new FakeFacilityReader($facility);
        $this->billing = new FakeBillingLineReader();
        $this->auditor = new RecordingPrintAuditor();
        $this->refusals = new RecordingRefusalAuditor();
        $this->nameAccess = new FakePatientNameAccess($mayReadName);
    }

    public function saved(string $code, string $text, ?string $fee, string $modifier = '', int $pid = ControllerRig::PID, int $encounter = ControllerRig::ENCOUNTER): self
    {
        $this->billing->add($pid, $encounter, new BillItem('TOSP', $code, $modifier, $text, $fee));
        return $this;
    }

    public function controller(): PrintController
    {
        return new PrintController(
            $this->rig->guard,
            $this->rig->gate,
            $this->rig->actingUsers,
            $this->rig->encounters,
            $this->rig->refs,
            $this->rig->client,
            $this->rig->tokens,
            $this->names,
            $this->facilities,
            $this->billing,
            $this->auditor,
            $this->rig->twig,
            $this->rig->h->clock,
            '/css/omnisyn-print.css',
            $this->nameAccess,
            $this->refusals,
        );
    }

    /**
     * Queues the claim the print endpoint will fetch and posts the print request.
     *
     * @param array<string, mixed> $claim overrides of the fixture claim (settlement, status, claim_ref ...)
     * @param array<string, string> $fields extra posted fields
     */
    public function print(string $status = 'CLEARED', array $claim = [], array $fields = []): JsonResponse
    {
        $this->rig->h->http->enqueue(FakeHttpClient::json(200, $this->rig->claim($status, $claim)));
        return $this->controller()->handle($this->rig->post(['action' => 'print', 'claim_ref' => ControllerRig::CLAIM_REF] + $fields));
    }

    /**
     * The response stored by the test, which must have set it.
     */
    public function response(): JsonResponse
    {
        return $this->response ?? throw new \LogicException('no print response was stored');
    }

    /**
     * @return array<string, mixed>
     */
    public function body(JsonResponse $response): array
    {
        return ControllerRig::decode($response);
    }

    /**
     * The printed document of a successful response.
     */
    public function html(JsonResponse $response): string
    {
        $html = $this->body($response)['html'] ?? null;
        if (!is_string($html)) {
            throw new \UnexpectedValueException('the print response carries no html: ' . (string) $response->getContent());
        }
        return $html;
    }

    /**
     * @return array<string, int|float|null>
     */
    public static function settlement(int|float|null $total, int|float|null $cash = 0, int|float|null $corp = null, int|float|null $subsidy = null, int|float|null $ip = null, int|float|null $medisave = null): array
    {
        return ['corp' => $corp, 'subsidy' => $subsidy, 'ip' => $ip, 'medisave' => $medisave, 'cash' => $cash, 'total' => $total, 'known_total_sgd' => 0, 'prevented_leakage_sgd' => 0];
    }
}
