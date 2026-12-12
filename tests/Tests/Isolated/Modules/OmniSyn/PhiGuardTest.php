<?php

/**
 * PHI guard: nothing outside the OpenAPI allow-list ever leaves the module.
 *
 * The allow-list is read from docs/omnisyn/openapi.json at test time. Covers plan acceptance
 * criteria 22 and 25 (client side) for validate, patient PUT and event bodies.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use LogicException;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OpenApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class PhiGuardTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function identityKeyProvider(): iterable
    {
        foreach (['nric', 'name', 'patient_name', 'dob', 'date_of_birth', 'address', 'phone', 'email', 'injury_description', 'note', 'notes', 'free_text', 'comment', 'diagnosis_text', 'drug_name_free', 'pid', 'ssn', 'policy_number', 'decided_by'] as $key) {
            yield $key => [$key];
        }
    }

    #[Test]
    public function theAllowListIsReadFromTheContractAndIsNotEmpty(): void
    {
        $validate = OpenApi::topLevelKeys(OpenApi::VALIDATE);
        $this->assertContains('patient_token', $validate);
        $this->assertContains('encounter_ref', $validate);
        $this->assertNotContains('nric', $validate);
        $this->assertNotContains('name', $validate);
        $this->assertSame(['kind', 'encounter_ref', 'reason', 'occurred_at'], OpenApi::topLevelKeys(OpenApi::EVENT));
        $this->assertSame(['age', 'residency'], array_slice(OpenApi::topLevelKeys(OpenApi::PATIENT), 0, 2));
    }

    #[Test]
    public function contractCompliantBodiesGoOutUnchanged(): void
    {
        $h = new Harness($this);
        $h->http->enqueue(
            FakeHttpClient::json(200, Fixtures::claim()),
            FakeHttpClient::json(201, ['patient_token' => 'OEMR-0001', 'created' => true]),
            FakeHttpClient::json(201, ['recorded' => true, 'event_id' => '1']),
        );
        $h->validate(Fixtures::validateBody());
        $h->putPatient('OEMR-0001', Fixtures::patientBody());
        $h->postEvent(Fixtures::eventBody(), 'oe-skip:0123456789abcdef');

        $this->assertCount(3, $h->http->requests());
        $h->assertAllRequestsContractClean($this);
    }

    #[Test]
    #[DataProvider('identityKeyProvider')]
    public function validateRefusesAnUnknownTopLevelKeyAndSendsNothing(string $key): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $threw = false;
        try {
            $h->validate([...Fixtures::validateBody(), $key => 'x']);
        } catch (LogicException) {
            $threw = true;
        }
        $this->assertTrue($threw, 'guard must throw a LogicException-derived error for key ' . $key);
        $this->assertSame(0, $h->http->count(), 'nothing may be sent when the guard fires');
    }

    #[Test]
    #[DataProvider('identityKeyProvider')]
    public function validateRefusesAnUnknownKeyNestedInALineItem(string $key): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $threw = false;
        try {
            $h->validate([
                ...Fixtures::validateBody(),
                'line_items' => [['type' => 'SERVICE', 'amount' => 10, $key => 'x']],
            ]);
        } catch (LogicException) {
            $threw = true;
        }
        $this->assertTrue($threw, 'nested key ' . $key . ' must be refused');
        $this->assertSame(0, $h->http->count());
    }

    #[Test]
    #[DataProvider('identityKeyProvider')]
    public function patientPutRefusesAnUnknownKeyAndSendsNothing(string $key): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(201, ['patient_token' => 'OEMR-0001', 'created' => true]));
        $threw = false;
        try {
            $h->putPatient('OEMR-0001', [...Fixtures::patientBody(), $key => 'x']);
        } catch (LogicException) {
            $threw = true;
        }
        $this->assertTrue($threw);
        $this->assertSame(0, $h->http->count());
    }

    #[Test]
    #[DataProvider('identityKeyProvider')]
    public function eventPostRefusesAnUnknownKeyAndSendsNothing(string $key): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(201, ['recorded' => true, 'event_id' => '1']));
        $threw = false;
        try {
            $h->postEvent([...Fixtures::eventBody(), $key => 'x'], 'oe-skip:0123456789abcdef');
        } catch (LogicException) {
            $threw = true;
        }
        $this->assertTrue($threw);
        $this->assertSame(0, $h->http->count());
    }

    #[Test]
    public function theGuardErrorNeverEchoesTheOffendingValue(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $secretValue = 'S1234567D-synthetic-identity-value';
        $message = '';
        try {
            $h->validate([...Fixtures::validateBody(), 'nric' => $secretValue]);
        } catch (LogicException $e) {
            $message = $e->getMessage();
        }
        $this->assertNotSame('', $message, 'guard did not fire');
        $this->assertStringNotContainsString($secretValue, $message);
    }

    #[Test]
    public function aPathTokenThatIsNotAContractTokenIsNotSent(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(201, ['patient_token' => 'x', 'created' => true]));
        foreach (['S1234567D', '../claims/validate', 'OEMR-', 'OEMR-a b', 'XYZ-1234', 'OEMR-' . str_repeat('a', 41)] as $bad) {
            $threw = false;
            try {
                $h->putPatient($bad, Fixtures::patientBody());
            } catch (LogicException) {
                $threw = true;
            }
            $this->assertTrue($threw, 'path token must be validated: ' . $bad);
        }
        $this->assertSame(0, $h->http->count());
    }

    #[Test]
    public function aClaimRefThatIsNotAContractRefIsNotSent(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        foreach (['../x', 'a b', '', 'CLM/1', str_repeat('a', 65)] as $bad) {
            $threw = false;
            try {
                $h->getClaim($bad);
            } catch (LogicException) {
                $threw = true;
            }
            $this->assertTrue($threw, 'ref must be validated: ' . $bad);
        }
        $this->assertSame(0, $h->http->count());
    }

    #[Test]
    public function theTokenPatternFromTheContractAcceptsOnlySynAndOemrPrefixes(): void
    {
        $pattern = OpenApi::regex('PatientToken');
        $this->assertSame(1, preg_match($pattern, 'SYN-P01'));
        $this->assertSame(1, preg_match($pattern, 'OEMR-0123456789abcdef01234567'));
        $this->assertSame(0, preg_match($pattern, 'S1234567D'));
        $this->assertSame(0, preg_match($pattern, 'OEMR-a'));
        $this->assertSame(0, preg_match($pattern, 'John Tan'));
    }

    #[Test]
    public function theSchemaViolationCheckerItselfCatchesAnExtraKey(): void
    {
        $body = [...Fixtures::validateBody(), 'nric' => 'S1234567D'];
        $this->assertNotSame([], OpenApi::violations(OpenApi::VALIDATE, $body));
        $this->assertNotSame([], OpenApi::violations(OpenApi::VALIDATE, [...Fixtures::validateBody(), 'line_items' => [['type' => 'SERVICE', 'amount' => 1, 'name' => 'x']]]));
        $this->assertNotSame([], OpenApi::violations(OpenApi::VALIDATE, [...Fixtures::validateBody(), 'patient_token' => 'S1234567D']));
        $this->assertSame([], OpenApi::violations(OpenApi::VALIDATE, Fixtures::validateBody()));
    }
}
