<?php

/**
 * Plan omnisyn-clerk-passthrough, round 2: the token identity guard (NRIC/FIN shape anywhere, digit-only segments, strict
 * token shape), reachability of every posted key through the claim-type disclosure, and the parser's resistance to junk.
 *
 * The guard is tested by behaviour, not by rule: an NRIC or FIN shape (also once separators are removed), a run of seven
 * digits, adjacent digit-only segments totalling eight, eight or more digits in all, fragmented digits, names and the like
 * are refused; short upper-case references with one of the three allowed prefixes are accepted. Reference fields only
 * accept PA-ACC-, WICA- or OMN-EP-ADM- as prefix; line item codes have no prefix allow-list.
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
        // NRIC shape after separators, adjacent digit segments, bare names, long letter segments
        '9123-4567-X', 'X-9123-4567', 'S12-34567-A', 'S123-4567A', 'S1234-567A', '91-23-45-67-A', 'TAN-9123-4567',
        'LIMMEILING', 'TAN-AH-KOW', 'JOHN-TAN', 'TANWEIMING-LEE', 'MEILING',
        // digit totals and scattered digits
        '9123-X-4567', '9123-A-4567', '9123-AB-4567', '91-X-23-X-45-X-67', '9123-4567X', 'X9123-4567', 'S12-X-34567-A',
        'S1234-X-567A', '9-1-2-3-4-5-6-X', 'TAN-9-1-2-3-4-5-6', 'WICA-2024-0099', 'OMN-EP-ADM-2026-0001',
        // earlier samples
        'A12345678', 'ACC1234567-1',
    ];

    /** Rejected for accident_ref and admission_token only: they must start with an allowed prefix. Line codes have no allow-list. */
    private const REJECTED_REFS_ONLY = [
        'AS-12X-34567-B', 'S123-X-4567', 'AB-123-4567', 'TAN-123-4567', 'ABC-123-DEF-4567', 'TAN-AH-KOW-1', 'JOHN-DOE-1',
        'LEE-WEI-MING-7', 'MUHAMMAD-ALI-1', 'LIM-MEI-LING-2024', 'PA-ACC-', 'WICA-', 'OMN-EP-ADM-', 'pa-acc-p01-s44',
        'XYZ-ACC-P01-S44', 'A123456', 'ACC123456-1',
        // behaviour at the boundaries: seven digits in a row, NRIC shape after separators, adjacent digit segments of 8
        'PA-ACC-1234567', 'PA-ACC-S12-34567-A', 'PA-ACC-1234-5678', 'PA-ACC-91234567', 'PA-ACC-1-2-3-4-5-6-7',
        'PA-ACC-ABCDEFGHI-1', 'WICA-ABCDEFGHI-1', 'OMN-EP-ADM-ABCDEFGHI-1',
    ];

    private const PREFIXES = ['PA-ACC-', 'WICA-', 'OMN-EP-ADM-'];

    private const ACCEPTED = ['PA-ACC-P01-S44', 'WICA-P16-SCALD', 'WICA-P06-CHRONIC', 'WICA-P06-DISPUTED', 'WICA-P06-WRIST', 'OMN-EP-ADM-2026-001'];

    /** Line item codes have no prefix allow-list, so short plain codes pass there too. */
    private const LINE_ACCEPTED = [...self::ACCEPTED, 'A123456', 'ACC123456-1'];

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
        foreach (['accident_ref', 'admission_token'] as $target) {
            foreach (self::REJECTED_REFS_ONLY as $sample) {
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
        foreach (['accident_ref', 'admission_token'] as $target) {
            foreach (self::ACCEPTED as $value) {
                yield $target . ' ' . $value => [$target, $value];
            }
        }
        foreach (['line code', 'line drug_code'] as $target) {
            foreach (self::LINE_ACCEPTED as $value) {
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

    // ---- seeded generator ---------------------------------------------------------------------------------------

    /**
     * Does the value satisfy every structural requirement and the prefix allow-list? Written here, independently of the catalog.
     */
    private static function satisfiesSpec(string $value): bool
    {
        $prefixed = false;
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($value, $prefix) && strlen($value) > strlen($prefix)) {
                $prefixed = true;
            }
        }
        if (!$prefixed || preg_match('/^[A-Z0-9]{1,16}(-[A-Z0-9]{1,16}){0,7}$/D', $value) !== 1 || strlen($value) > 64) {
            return false;
        }
        $digits = preg_match_all('/\d/', $value);
        preg_match_all('/\d+/', $value, $runs);
        $longest = $runs[0] === [] ? 0 : max(array_map(strlen(...), $runs[0]));
        if ($digits < 1 || $digits > 7 || $longest >= 7 || ($digits >= 7 && $longest <= 2)) {
            return false;
        }
        if (preg_match('/[STFGM]\d{7}[A-Z]/i', $value) === 1) {
            return false;
        }
        $stripped = (string) preg_replace('/[^A-Za-z0-9]/', '', $value);
        if (preg_match('/[STFGM]\d{7}[A-Z]/i', $stripped) === 1) {
            return false;
        }
        if (preg_match('/^[STFGM]/i', $stripped) === 1 && preg_match('/[A-Za-z]$/', $stripped) === 1 && preg_match_all('/\d/', $stripped) === 7) {
            return false;
        }
        foreach (explode('-', $value) as $segment) {
            if (preg_match('/^[A-Z]+$/', $segment) === 1 && strlen($segment) > 8) {
                return false;
            }
        }
        return true;
    }

    /**
     * Seeded NRIC-like and phone-like values with random separators, letters and prefixes. A case must be rejected when it is
     * built from an 8 digit number (any insertion keeps 8 digits) or from an NRIC shape that was only given separators or
     * outside letters, never letters inside it. Other cases are only held to the invariant: whatever is accepted satisfies the spec.
     *
     * @return list<array{string, bool, string}> value, must be rejected, category (phone_like, nric_contiguous_or_separated, nric_letters_inside, valid)
     */
    private static function generated(): array
    {
        mt_srand(20261214);
        $letters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $pick = static fn (string $set): string => $set[mt_rand(0, strlen($set) - 1)];
        $cases = [];
        for ($i = 0; $i < 3000; ++$i) {
            $nric = mt_rand(0, 1) === 1;
            if ($nric) {
                $core = $pick('STFGM');
                for ($d = 0; $d < 7; ++$d) {
                    $core .= (string) mt_rand(0, 9);
                }
                $core .= $pick($letters);
            } else {
                $core = $pick('3689');
                for ($d = 0; $d < 7; ++$d) {
                    $core .= (string) mt_rand(0, 9);
                }
            }
            $must = true;
            $inserts = mt_rand(0, 4);
            for ($n = 0; $n < $inserts; ++$n) {
                $pos = mt_rand(0, strlen($core));
                $kind = mt_rand(0, 2);
                $ins = $kind === 0 ? '-' : ($kind === 1 ? '.' : $pick($letters));
                if ($nric && $kind === 2 && $pos > 0 && $pos < strlen($core)) {
                    $must = false;
                }
                $core = substr($core, 0, $pos) . $ins . substr($core, $pos);
            }
            $junk = [...self::PREFIXES, '', $pick($letters) . $pick($letters) . '-', strtolower($pick($letters)) . '-', 'X' . $pick($letters) . $pick($letters) . '-'][mt_rand(0, 6)];
            $cases[] = [$junk . $core, $must, $nric ? ($must ? 'nric_contiguous_or_separated' : 'nric_letters_inside') : 'phone_like'];
        }
        // Valid-looking references, built without the catalog: an allowed prefix and one to three short segments of one to
        // three letters and one or two digits (at most 6 digits in all, so no digit limit can apply).
        for ($i = 0; $i < 800; ++$i) {
            $value = self::PREFIXES[mt_rand(0, 2)];
            $segments = [];
            for ($n = mt_rand(1, 3); $n > 0; --$n) {
                $segment = '';
                for ($l = mt_rand(1, 3); $l > 0; --$l) {
                    $segment .= $pick($letters);
                }
                for ($d = mt_rand(1, 2); $d > 0; --$d) {
                    $segment .= (string) mt_rand(0, 9);
                }
                $segments[] = $segment;
            }
            $cases[] = [$value . implode('-', $segments), false, 'valid'];
        }
        return $cases;
    }

    #[Test]
    public function seededNricAndPhoneLikeValuesAreNeverAcceptedUnlessTheyMeetTheWholeSpec(): void
    {
        $made = [];
        $accepted = [];
        foreach (self::generated() as [$value, $must, $category]) {
            $made[$category] = ($made[$category] ?? 0) + 1;
            foreach (['accident_ref', 'admission_token'] as $key) {
                $got = ClerkChain::run(['omnisyn_extra' => [$key => $value]])['body'][$key] ?? null;
                $isAccepted = $got === $value;
                $accepted[$category] = ($accepted[$category] ?? 0) + ($isAccepted ? 1 : 0);
                if ($must) {
                    $this->assertFalse($isAccepted, $key . ' accepted ' . $value . ' (' . $category . '), which hides a phone or an NRIC');
                }
                if ($category === 'valid') {
                    $this->assertTrue(self::satisfiesSpec($value), 'the generator built an invalid "valid" value ' . $value);
                    $this->assertTrue($isAccepted, $key . ' refused the well-formed reference ' . $value);
                }
                if (!$isAccepted) {
                    continue;
                }
                $this->assertTrue(self::satisfiesSpec($value), $key . ' accepted ' . $value . ' (' . $category . '), which breaks the spec');
                $this->assertSame(0, preg_match('/[STFGM]\\d{7}[A-Z]/i', (string) preg_replace('/[-._: ]/', '', $value)), $value . ' carries an NRIC shape once separators are removed');
                $this->assertLessThanOrEqual(7, preg_match_all('/\\d/', $value), $value . ' has 8 or more digits');
            }
        }
        ksort($made);
        foreach (['nric_contiguous_or_separated' => 800, 'nric_letters_inside' => 550, 'phone_like' => 1300] as $category => $floor) {
            $this->assertGreaterThanOrEqual($floor, $made[$category] ?? 0, $category . ' is produced in at least ' . $floor . ' cases');
        }
        $this->assertSame(800, $made['valid'] ?? 0, 'the valid category comes from the 800 iteration loop in generated()');
        foreach (['phone_like', 'nric_contiguous_or_separated'] as $category) {
            $this->assertGreaterThan(0, $made[$category] ?? 0, $category . ' is produced');
            $this->assertSame(0, $accepted[$category] ?? 0, 'no ' . $category . ' value is accepted');
        }
        $this->assertSame(0, $accepted['nric_letters_inside'] ?? 0, 'nric_letters_inside covers NRIC-shaped values with letters inserted inside the core; the guard refuses them all (any that were accepted would have to satisfy the spec, checked per value above)');
        $this->assertSame(2 * $made['valid'], $accepted['valid'] ?? 0, 'every valid reference is accepted on both fields');
    }

    /**
     * @return iterable<string, array{string, bool}> reference, accepted
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function boundaryProvider(): iterable
    {
        foreach (self::PREFIXES as $prefix) {
            yield $prefix . 'ABCDEFGH-1 (8 letters)' => [$prefix . 'ABCDEFGH-1', true];
            yield $prefix . 'ABCDEFGHI-1 (9 letters)' => [$prefix . 'ABCDEFGHI-1', false];
        }
        yield 'seven digits in runs of 3 and 4' => ['PA-ACC-123-4567', true];
        yield 'eight digits in runs of 4 and 4' => ['PA-ACC-1234-5678', false];
        yield 'eight digits in a row' => ['PA-ACC-91234567', false];
        yield 'seven digits in a row' => ['PA-ACC-1234567', false];
        yield 'seven digits one at a time' => ['PA-ACC-1-2-3-4-5-6-7', false];
    }

    #[Test]
    #[DataProvider('boundaryProvider')]
    public function theLetterAndDigitBoundariesOfAReference(string $value, bool $accepted): void
    {
        foreach (['accident_ref', 'admission_token'] as $key) {
            $got = ClerkChain::run(['omnisyn_extra' => [$key => $value]]);
            if ($accepted) {
                $this->assertSame($value, $got['body'][$key] ?? null, $key . ' ' . $value);
                $this->assertSame([], $got['notes']);
            } else {
                $this->assertArrayNotHasKey($key, $got['body'], $key . ' ' . $value);
                $this->assertSame([self::NOTE], $got['notes']);
            }
        }
    }

    /**
     * RESIDUAL RISK, DOCUMENTED. These name-like references are ACCEPTED today: the guard is structural and cannot tell a
     * name from a code. They are pinned so that a change to this behaviour is noticed; they are not a statement that the
     * values are safe. Replace this test if a vocabulary of reference segments is agreed with OmniSyn.
     *
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function residualRiskReferenceProvider(): iterable
    {
        foreach (['PA-ACC-TAN-AH-KOW-1', 'WICA-AH-KOW-2', 'OMN-EP-ADM-TAN-1'] as $value) {
            yield $value => [$value];
        }
    }

    #[Test]
    #[DataProvider('residualRiskReferenceProvider')]
    public function residualRiskDocumentationNameLikeReferencesAreAcceptedToday(string $value): void
    {
        foreach (['accident_ref', 'admission_token'] as $key) {
            $this->assertSame($value, ClerkChain::run(['omnisyn_extra' => [$key => $value]])['body'][$key] ?? null, 'known accepted residual risk: ' . $key . ' ' . $value);
        }
    }

    /**
     * RESIDUAL RISK, DOCUMENTED, for line item codes (no prefix allow-list). Accepted today; pinned for visibility, not as
     * a safety claim. Replace if a vocabulary is agreed with OmniSyn.
     *
     * @return iterable<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function residualRiskLineProvider(): iterable
    {
        foreach (['code', 'drug_code'] as $key) {
            foreach (['JOHN-DOE-1', 'AB-123-4567'] as $value) {
                yield $key . ' ' . $value => [$key, $value];
            }
        }
    }

    #[Test]
    #[DataProvider('residualRiskLineProvider')]
    public function residualRiskDocumentationNameLikeLineCodesAreAcceptedToday(string $key, string $value): void
    {
        $line = ClerkChain::run(['omnisyn_lines' => [['type' => 'SERVICE', 'amount' => '1', $key => $value]]])['body']['line_items'] ?? [];
        $this->assertContains($value, self::leaves($line), 'known accepted residual risk: line ' . $key . ' ' . $value);
    }

    /**
     * Values the removed rules (e) and (f) used to refuse. They stay refused through rules (i) and (j): 8 or more digits
     * in all, or exactly 7 digits ending in a letter.
     *
     * @return iterable<string, array{string, string}> target, bare value
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function formerRuleRejectProvider(): iterable
    {
        $bare = ['S12-34567-A', '1234-5678', 'S1-234-567-D', '12-34-56-78', 'A-1234-5678'];
        foreach (['line code', 'line drug_code'] as $target) {
            foreach ($bare as $value) {
                yield $target . ' ' . $value => [$target, $value];
            }
        }
        foreach (['accident_ref', 'admission_token'] as $target) {
            foreach (self::PREFIXES as $prefix) {
                foreach ($bare as $value) {
                    yield $target . ' ' . $prefix . $value => [$target, $prefix . $value];
                }
            }
        }
    }

    #[Test]
    #[DataProvider('formerRuleRejectProvider')]
    public function valuesTheRemovedRulesEAndFUsedToRefuseAreStillRefused(string $target, string $value): void
    {
        if ($target === 'line code' || $target === 'line drug_code') {
            $result = ClerkChain::run(['omnisyn_lines' => [['type' => 'SERVICE', 'amount' => '10', substr($target, 5) => $value]]]);
        } else {
            $result = ClerkChain::run(['omnisyn_extra' => [$target => $value]]);
        }
        $this->assertNotContains($value, self::leaves($result['body']), $target . ' = ' . $value . ' must not be sent');
        $this->assertSame([self::NOTE], $result['notes'], $target . ' = ' . $value . ' is dropped with one note');
    }

    #[Test]
    public function anAllowedPrefixAloneOrInAnotherCaseOrWithoutOneIsRejectedForReferencesOnly(): void
    {
        foreach (['accident_ref', 'admission_token'] as $key) {
            foreach (['PA-ACC-', 'pa-acc-p01-s44', 'XYZ-ACC-P01-S44', 'ACC-P01-S44'] as $value) {
                $this->assertArrayNotHasKey($key, ClerkChain::run(['omnisyn_extra' => [$key => $value]])['body'], $key . ' ' . $value);
            }
            $this->assertSame('PA-ACC-P01-S44', ClerkChain::run(['omnisyn_extra' => [$key => 'PA-ACC-P01-S44']])['body'][$key] ?? null);
        }
        $row = ClerkChain::run(['omnisyn_lines' => [['type' => 'SERVICE', 'amount' => '1', 'code' => 'XYZ-ACC-P01-S44']]]);
        $this->assertContains('XYZ-ACC-P01-S44', self::leaves($row['body']['line_items'] ?? []), 'line codes have no prefix allow-list');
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

        $response = ControllerRig::decode($rig->check()->handle($rig->checkPost([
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
