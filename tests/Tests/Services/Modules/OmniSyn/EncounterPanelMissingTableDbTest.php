<?php

/**
 * Plan omnisyn-saved-sheet-toolbar, criterion B: with the omnisyn_encounter_panel table missing (a site that was not
 * re-provisioned) the real repository throws SqlQueryException, a completed Check still answers as it would with a
 * working store (the failed write is logged once with pid and encounter), and a saved-sheet init still renders the
 * locked gross with editable blank selects. The table is dropped inside each test and recreated from table.sql in a
 * finally block.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use DOMDocument;
use DOMElement;
use DOMXPath;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldParser;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetPostParser;
use OpenEMR\Modules\OmniSyn\Mapping\PatientAttributeMapper;
use OpenEMR\Modules\OmniSyn\Mapping\SnapshotFactory;
use OpenEMR\Modules\OmniSyn\Panel\QueryUtilsEncounterPanelRepository;
use OpenEMR\Modules\OmniSyn\Panel\SavedSheetPanel;
use OpenEMR\Modules\OmniSyn\Patient\AgeCalculator;
use OpenEMR\Modules\OmniSyn\Patient\PatientSyncService;
use OpenEMR\Modules\OmniSyn\Web\CheckController;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemoryPatientSyncRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class EncounterPanelMissingTableDbTest extends OmniSynDbTestCase
{
    private const CLAIM = 'ONCOLOGY';
    private const CARE = 'INPATIENT';

    /**
     * Runs the closure with the table dropped and puts the table back afterwards, whatever happens.
     */
    private function withoutTable(\Closure $run): void
    {
        QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS `omnisyn_encounter_panel`');
        QueryUtils::clearSchemaCache();
        try {
            $this->assertFalse(QueryUtils::existsTable('omnisyn_encounter_panel'));
            $run();
        } finally {
            self::installTableSql();
            QueryUtils::clearSchemaCache();
        }
        $this->assertTrue(QueryUtils::existsTable('omnisyn_encounter_panel'), 'the table is back for the other tests');
    }

    /**
     * The real CheckController as PanelRig builds it, but with the real repository.
     */
    private function controllerWithRealRepository(PanelRig $rig): CheckController
    {
        $base = $rig->rig;
        $repository = new QueryUtilsEncounterPanelRepository();
        return new CheckController(
            $base->guard,
            $base->gate,
            $base->actingUsers,
            $base->encounters,
            $base->refs,
            new SnapshotFactory($base->encounters, new FeeSheetPostParser()),
            new FeeSheetMapper(
                $base->tokens,
                $base->refs,
                new FacilityTokenFactory(Wire::FAKE_SALT, 'default'),
                new BodyAllowList(),
                ['TOSP'],
            ),
            new PatientSyncService(
                $base->facts,
                new PatientAttributeMapper(new AgeCalculator($base->h->clock), new BodyAllowList(), 'residency', ['Singaporean' => 'SC']),
                $base->tokens,
                new InMemoryPatientSyncRepository(),
                $base->client,
                $base->keys,
                'residency',
            ),
            $base->client,
            $base->outbox,
            $base->budget,
            $base->presenter,
            new ClerkFieldParser(),
            tokens: $base->tokens,
            clock: $base->h->clock,
            panels: $repository,
            savedSheet: new SavedSheetPanel($rig->lines, $repository, $rig->logger),
            logger: $rig->logger,
        );
    }

    private static function dom(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        return new DOMXPath($doc);
    }

    private static function element(DOMXPath $xp, string $id): DOMElement
    {
        $nodes = $xp->query('//*[@id="' . $id . '"]');
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, '#' . $id . ' must exist exactly once');
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        return $node;
    }

    #[Test]
    public function findThrowsASqlQueryExceptionWhenTheTableIsMissing(): void
    {
        $this->withoutTable(function (): void {
            $this->expectException(SqlQueryException::class);
            (new QueryUtilsEncounterPanelRepository())->find(9_200_101, 9_300_101);
        });
    }

    #[Test]
    public function rememberThrowsASqlQueryExceptionWhenTheTableIsMissing(): void
    {
        $this->withoutTable(function (): void {
            $this->expectException(SqlQueryException::class);
            (new QueryUtilsEncounterPanelRepository())->remember(9_200_101, 9_300_101, self::CLAIM, self::CARE, '42', new \DateTimeImmutable('2026-03-04 05:06:07'));
        });
    }

    #[Test]
    public function rememberOfTwoEmptyValuesAlsoThrowsAsSqlQueryException(): void
    {
        $this->withoutTable(function (): void {
            $this->expectException(SqlQueryException::class);
            (new QueryUtilsEncounterPanelRepository())->remember(9_200_101, 9_300_101, null, null, '42', new \DateTimeImmutable('2026-03-04 05:06:07'));
        });
    }

    #[Test]
    public function aCheckedOutcomeStillAnswersNormallyAndTheFailedWriteIsLoggedOnceWithPidAndEncounter(): void
    {
        $fields = ['omnisyn_claim_type' => self::CLAIM, 'omnisyn_care_setting' => self::CARE];
        $healthy = new PanelRig($this);
        $healthy->rig->h->http->enqueue($healthy->rig->putOk(), FakeHttpClient::json(200, $healthy->rig->claim('ADVISORY')));
        $expected = $healthy->controller()->handle($healthy->check($fields));
        $this->assertSame([], $healthy->logger->records);

        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('ADVISORY')));
        $response = null;
        $this->withoutTable(function () use ($rig, $fields, &$response): void {
            $response = $this->controllerWithRealRepository($rig)->handle($rig->check($fields));
        });

        $this->assertNotNull($response);
        $this->assertSame($expected->getStatusCode(), $response->getStatusCode());
        $this->assertSame($expected->getContent(), $response->getContent(), 'the response is the one of a working store');
        $this->assertStringNotContainsString('omnisyn_encounter_panel', (string) $response->getContent());
        $this->assertCount(1, $rig->logger->records, 'the failed write is logged exactly once');
        $record = $rig->logger->records[0];
        $this->assertSame(ControllerRig::PID, $record['context']['pid'] ?? null);
        $this->assertSame(ControllerRig::ENCOUNTER, $record['context']['encounter'] ?? null);
        $this->assertInstanceOf(SqlQueryException::class, $record['context']['exception'] ?? null);
        $this->assertStringNotContainsString('omnisyn_encounter_panel', $record['message']);
    }

    #[Test]
    public function aSavedSheetInitStillRendersTheLockedGrossWithEditableBlankSelects(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('100.10', '1B')->saveLine('200.20', '2B');
        $body = [];
        $this->withoutTable(function () use ($rig, &$body): void {
            $body = ControllerRig::decode($this->controllerWithRealRepository($rig)->handle($rig->rig->post(['action' => 'init'])));
        });

        $this->assertSame('init', $body['state'] ?? null);
        $html = $body['html'] ?? null;
        $this->assertIsString($html);
        $xp = self::dom($html);
        $gross = self::element($xp, 'omnisyn-gross');
        $this->assertSame('300.30', $gross->getAttribute('value'));
        $this->assertTrue($gross->hasAttribute('readonly'));
        $this->assertSame('1', self::element($xp, 'omnisyn-toolbar')->getAttribute('data-saved'));
        foreach (['omnisyn-claim-type', 'omnisyn-care-setting'] as $id) {
            $this->assertFalse(self::element($xp, $id)->hasAttribute('disabled'), $id . ' stays editable');
            $selected = $xp->query('//*[@id="' . $id . '"]//option[@selected]');
            $this->assertNotFalse($selected);
            $this->assertSame(0, $selected->length, $id . ' has nothing selected');
        }
        $demo = $xp->query('//*[@id="omnisyn-demo-scenario"]');
        $this->assertNotFalse($demo);
        $this->assertSame(0, $demo->length, 'no demo dropdown on a saved sheet');
        $this->assertGreaterThanOrEqual(1, count($rig->logger->records), 'the failed read is logged');
        foreach ($rig->logger->records as $record) {
            $this->assertSame(ControllerRig::PID, $record['context']['pid'] ?? null);
            $this->assertSame(ControllerRig::ENCOUNTER, $record['context']['encounter'] ?? null);
        }
    }
}
