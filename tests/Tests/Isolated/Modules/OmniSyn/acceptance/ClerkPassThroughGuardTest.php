<?php

/**
 * Plan omnisyn-clerk-passthrough, round 2: the token identity guard (NRIC/FIN shape anywhere, digit-only segments, strict
 * token shape), reachability of every posted key through the claim-type disclosure, and the parser's resistance to junk.
 *
 * Guard rules under test:
 *  (a) a value containing /[STFGM][0-9]{7}[A-Z]/i is rejected;
 *  (b) a value whose [-._:] separated segments are all digits, with at least 7 digits in total, is rejected;
 *  (c) a token must match ^[A-Z0-9]{1,16}(-[A-Z0-9]{1,16}){0,7}$ (case-sensitive, at most 64 characters).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use DOMDocument;
use DOMElement;
use DOMXPath;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldCatalog;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ClerkChain;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ClerkPost;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ParityReference;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ToolbarTwig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class ClerkPassThroughGuardTest extends TestCase
{
    private const NOTE = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;

    private const REJECTED = [
        'Lim.Mei.Ling', 'TanAhKow', 'tan:wei:ming', 'john_doe_91234567', '9123-4567', '9123.4567',
        'SG-S1234567A', 'NRIC:S1234567A', 'S1234567A1', 'S12345678',
        // rules (e) to (h)
        '9123-4567-X', 'X-9123-4567', 'S12-34567-A', 'S123-4567A', 'S1234-567A', '91-23-45-67-A', 'TAN-9123-4567',
        'LIMMEILING', 'TAN-AH-KOW', 'JOHN-TAN', 'TANWEIMING-LEE', 'MEILING',
        // rules (i) to (k): digit totals and scattered digits
        '9123-X-4567', '9123-A-4567', '9123-AB-4567', '91-X-23-X-45-X-67', '9123-4567X', 'X9123-4567', 'S12-X-34567-A',
        'S1234-X-567A', '9-1-2-3-4-5-6-X', 'TAN-9-1-2-3-4-5-6', 'WICA-2024-0099', 'OMN-EP-ADM-2026-0001',
        // earlier rules
        'A12345678', 'ACC1234567-1',
    ];

    private const ACCEPTED = ['PA-ACC-P01-S44', 'WICA-P16-SCALD', 'WICA-P06-CHRONIC', 'WICA-P06-DISPUTED', 'WICA-P06-WRIST', 'OMN-EP-ADM-2026-001', 'A123456', 'ACC123456-1'];

    /**
     * @return list<mixed>
     */
    private static function leaves(mixed $value): array
    {
        if (!is_array($value)) {
            return [$value];
        }
        $out = [];
        foreach ($value as $item) {
            $out = [...$out, ...self::leaves($item)];
        }
        return $out;
    }

    /**
     * Where a reference can be typed: both token fields and both line row code fields.
     *
     * @return iterable<string, array{string, string}> target, rejected sample
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function rejectedProvider(): iterable
    {
        foreach (['accident_ref', 'admission_token', 'line code', 'line drug_code'] as $target) {
            foreach (self::REJECTED as $sample) {
                yield $target . ' ' . $sample => [$target, $sample];
            }
        }
    }

    #[Test]
    #[DataProvider('rejectedProvider')]
    public function aValueThatCouldCarryAnIdentityIsDroppedWithOneNote(string $target, string $sample): void
    {
        if ($target === 'line code' || $target === 'line drug_code') {
            $row = ['type' => 'SERVICE', 'amount' => '10', substr($target, 5) => $sample];
            $result = ClerkChain::run(['omnisyn_lines' => [$row]]);
        } else {
            $result = ClerkChain::run(['omnisyn_extra' => [$target => $sample]]);
        }

        $this->assertNotContains($sample, self::leaves($result['body']), $target . ' = ' . $sample . ' must not be sent');
        $this->assertNotSame([], $result['notes'], 'the clerk is told');
        foreach ($result['notes'] as $note) {
            $this->assertSame(self::NOTE, $note);
        }
    }

    /**
     * @return iterable<string, array{string, string}> target key, fixture value
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function fixtureReferenceProvider(): iterable
    {
        foreach (ParityReference::entries() as $entry) {
            foreach (['accident_ref', 'admission_token'] as $key) {
                $value = $entry['payload'][$key] ?? null;
                if (is_string($value)) {
                    yield $entry['id'] . ' ' . $key . ' ' . $value => [$key, $value];
                }
            }
            foreach ((array) ($entry['payload']['line_items'] ?? []) as $n => $item) {
                if (!is_array($item)) {
                    continue;
                }
                foreach (['code', 'drug_code'] as $key) {
                    if (is_string($item[$key] ?? null)) {
                        yield $entry['id'] . ' line ' . $n . ' ' . $key . ' ' . $item[$key] => ['line ' . $key, $item[$key]];
                    }
                }
            }
        }
    }

    #[Test]
    #[DataProvider('fixtureReferenceProvider')]
    public function everyReferenceValueOfTheFixtureIsAccepted(string $target, string $value): void
    {
        if (str_starts_with($target, 'line ')) {
            $result = ClerkChain::run(['omnisyn_lines' => [['type' => 'SERVICE', 'amount' => '10', substr($target, 5) => $value]]]);
            $this->assertContains($value, self::leaves($result['body']['line_items'] ?? []), $target . ' ' . $value);
        } else {
            $result = ClerkChain::run(['omnisyn_extra' => [$target => $value]]);
            $this->assertSame($value, $result['body'][$target] ?? null, $target . ' ' . $value);
        }
        $this->assertSame([], $result['notes']);
    }

    /**
     * @return iterable<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function shortAcceptedProvider(): iterable
    {
        foreach (['accident_ref', 'admission_token', 'line code', 'line drug_code'] as $target) {
            foreach (self::ACCEPTED as $value) {
                yield $target . ' ' . $value => [$target, $value];
            }
        }
    }

    #[Test]
    #[DataProvider('shortAcceptedProvider')]
    public function shortOpaqueReferencesAreAccepted(string $target, string $value): void
    {
        $this->everyReferenceValueOfTheFixtureIsAccepted($target, $value);
    }

    /**
     * Property of every value the module lets through: at most 7 digits in total, and with 7 digits a run of at least 3 in a
     * row (so digits cannot be scattered to smuggle a phone or NRIC number). Candidates are the rejected and accepted
     * samples and every fixture reference; the property is checked on whichever the module accepts.
     *
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function candidateProvider(): iterable
    {
        $all = [...self::REJECTED, ...self::ACCEPTED];
        foreach (self::fixtureReferenceProvider() as [, $value]) {
            $all[] = $value;
        }
        foreach (array_values(array_unique($all)) as $value) {
            yield $value => [$value];
        }
    }

    #[Test]
    #[DataProvider('candidateProvider')]
    public function everyAcceptedReferenceHasFewDigitsAndNoScatteredDigits(string $value): void
    {
        foreach (['accident_ref', 'admission_token'] as $key) {
            $accepted = (ClerkChain::run(['omnisyn_extra' => [$key => $value]])['body'][$key] ?? null) === $value;
            $line = ClerkChain::run(['omnisyn_lines' => [['type' => 'SERVICE', 'amount' => '1', 'code' => $value]]])['body']['line_items'] ?? [];
            $acceptedAsCode = in_array($value, self::leaves($line), true);
            foreach ([$accepted, $acceptedAsCode] as $isAccepted) {
                $this->assertSame(in_array($value, self::ACCEPTED, true) || $this->isFixtureValue($value), $isAccepted, $value . ' acceptance matches the samples');
                if (!$isAccepted) {
                    continue;
                }
                $digits = preg_match_all('/\d/', $value);
                preg_match_all('/\d+/', $value, $runs);
                $longest = max(array_map('strlen', $runs[0] ?: ['']));
                $this->assertLessThanOrEqual(7, $digits, $value);
                $this->assertTrue($digits < 7 || $longest >= 3, $value . ' has ' . $digits . ' digits with a longest run of ' . $longest);
            }
        }
    }

    private function isFixtureValue(string $value): bool
    {
        foreach (self::fixtureReferenceProvider() as [, $fixture]) {
            if ($fixture === $value) {
                return true;
            }
        }
        return false;
    }

    #[Test]
    public function theFixtureHasReferenceValuesToTest(): void
    {
        $count = iterator_count(self::fixtureReferenceProvider());
        $this->assertGreaterThanOrEqual(15, $count, 'accident and admission references of the reference payloads');
    }

    // ---- reachability ------------------------------------------------------------------------------------------

    /**
     * @return array<string, list<string>> data-group => claim types that show it, as rendered in the toolbar
     */
    private static function renderedGroups(): array
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><body>' . ToolbarTwig::render() . '</body>');
        libxml_clear_errors();
        $groups = [];
        $nodes = (new DOMXPath($doc))->query('//fieldset[@data-group]');
        if ($nodes === false) {
            return $groups;
        }
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $types = preg_split('/\s+/', trim($node->getAttribute('data-claim-types')), -1, PREG_SPLIT_NO_EMPTY);
                $groups[$node->getAttribute('data-group')] = $types === false ? [] : $types;
            }
        }
        return $groups;
    }

    #[Test]
    public function theRenderedDisclosureListsAreTheCatalogLists(): void
    {
        $rendered = self::renderedGroups();

        foreach (ClerkFieldCatalog::groups() as $group) {
            $this->assertSame($group->claimTypes, $rendered[$group->id] ?? null, 'data-claim-types of group ' . $group->id);
        }
        $this->assertSame(ClerkFieldCatalog::lineItemClaimTypes(), $rendered['lines'] ?? null, 'data-claim-types of the oncology rows');
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function postedScenarioProvider(): iterable
    {
        foreach (ParityReference::entries() as $entry) {
            if (in_array($entry['id'], ClerkPost::IDENTITY_IDS, true)) {
                continue;
            }
            yield $entry['id'] => [$entry['id'], $entry['patient'], $entry['payload']];
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[Test]
    #[DataProvider('postedScenarioProvider')]
    public function everyKeyAScenarioPostsBelongsToAGroupThatIsVisibleForItsClaimType(string $id, string $patient, array $payload): void
    {
        $post = ClerkPost::fromPayload($payload);
        $claimType = is_string($payload['claim_type'] ?? null) ? $payload['claim_type'] : '';
        $rendered = self::renderedGroups();

        $groupOf = [];
        foreach (ClerkFieldCatalog::groups() as $group) {
            foreach ($group->fields as $field) {
                $groupOf[$field->key] = $group->id;
            }
        }
        $posted = array_keys($post['omnisyn_extra']);
        if ($post['omnisyn_lines'] !== []) {
            $groupOf['line_items'] = 'lines';
            $posted[] = 'line_items';
        }
        $this->assertSame(array_values(array_unique($posted)), $posted, $id . ': each posted key once');
        foreach ($posted as $key) {
            $this->assertArrayHasKey($key, $groupOf, $id . ': ' . $key . ' is not in any catalog group');
            $types = $rendered[$groupOf[$key]] ?? null;
            $this->assertNotNull($types, $id . ': group ' . $groupOf[$key] . ' is not rendered');
            $visible = $types === [] || ($claimType !== '' && in_array($claimType, $types, true));
            $this->assertTrue($visible, $id . ': ' . $key . ' sits in group "' . $groupOf[$key] . '" which is hidden for claim type "' . $claimType . '"');
        }
    }

    // ---- junk ---------------------------------------------------------------------------------------------------

    #[Test]
    public function aHundredThousandJunkKeysYieldAtMostElevenDistinctNotes(): void
    {
        $extra = [];
        for ($i = 0; $i < 100000; ++$i) {
            $extra['junk' . $i] = 'x';
        }
        $result = ClerkChain::run(['omnisyn_extra' => $extra]);

        $notes = $result['notes'];
        $this->assertLessThanOrEqual(11, count($notes));
        $this->assertSame(array_values(array_unique($notes)), $notes, 'identical notes are de-duplicated');
        $this->assertNotSame([], $notes, 'the clerk is still told');
        if (count($notes) > 10) {
            $this->assertStringContainsString('more', $notes[10], 'the eleventh note says how many more were dropped');
        }
        $this->assertSame(ClerkChain::run([])['body'], $result['body'], 'no junk key reaches the body');
    }

    #[Test]
    public function repeatedIdenticalDropsAreNotListedTwice(): void
    {
        $result = ClerkChain::run(['omnisyn_extra' => ['mc_days' => '-1', 'light_duty_days' => '-1', 'scheme' => 'NOPE', 'screening' => 'maybe']]);

        $this->assertSame(array_values(array_unique($result['notes'])), $result['notes']);
        $this->assertNotSame([], $result['notes']);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function scalarFieldProvider(): iterable
    {
        yield 'omnisyn_extra' => ['omnisyn_extra'];
        yield 'omnisyn_lines' => ['omnisyn_lines'];
    }

    #[Test]
    #[DataProvider('scalarFieldProvider')]
    public function aScalarPostedWhereAnArrayIsExpectedIsDroppedWithOneNoteAndTheCheckStillRuns(string $field): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('CLEARED')));

        $response = ControllerRig::decode($rig->check()->handle($rig->post([
            'source' => 'post',
            'bill' => [['code_type' => 'TOSP', 'code' => '1B', 'units' => '1']],
            $field => 'not-an-array',
        ])));

        $this->assertSame('checked', $response['state'] ?? null);
        $this->assertCount(2, $rig->h->http->requests(), 'the validate call was still made');
        $json = $rig->h->http->requests()[1]->json();
        $this->assertIsArray($json);
        $this->assertArrayNotHasKey('line_items', $json);
        $html = $response['html'] ?? null;
        $this->assertIsString($html);
        $this->assertSame(1, substr_count($html, self::NOTE), 'one dropped note');
    }
}
