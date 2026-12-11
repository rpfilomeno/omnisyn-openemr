<?php

/**
 * Isolated XmlUtils Test
 *
 * Tests XmlUtils::loadString() and XmlUtils::tryLoadString(): parse results,
 * flag and class handling, failure reporting, LIBXML_NONET network hardening
 * and restoration of the caller's libxml error-handling state.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    rpfilomeno <rpfilomeno@gmail.com>
 * @copyright Copyright (c) 2026 rpfilomeno <rpfilomeno@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Utils;

use OpenEMR\Common\Utils\XmlParseException;
use OpenEMR\Common\Utils\XmlUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;
use SimpleXMLIterator;

class XmlUtilsTest extends TestCase
{
    private const SOURCE_FILE = __DIR__ . '/../../../../../src/Common/Utils/XmlUtils.php';

    private bool $originalInternalErrors = false;

    /** @var list<resource> */
    private array $sockets = [];

    private string|false|null $originalSocketTimeout = null;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->originalInternalErrors = libxml_use_internal_errors();
        libxml_clear_errors();
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
        $this->sockets = [];
        if (is_string($this->originalSocketTimeout)) {
            ini_set('default_socket_timeout', $this->originalSocketTimeout);
        }
        $this->originalSocketTimeout = null;
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
        libxml_clear_errors();
        libxml_use_internal_errors($this->originalInternalErrors);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function malformedXmlProvider(): array
    {
        return [
            'unclosed tag' => ['<root><a>'],
            'mismatched tags' => ['<root><a></b></root>'],
            'empty string' => [''],
            'plain text' => ['this is not xml'],
        ];
    }

    /**
     * @return array<string, array{bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function initialErrorStateProvider(): array
    {
        return [
            'internal errors disabled' => [false],
            'internal errors enabled' => [true],
        ];
    }

    /**
     * Parse $xml independently with libxml and return the first error message
     * the way libxml reports it on this machine.
     */
    private function libxmlFirstMessage(string $xml): string
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $errors !== [] ? trim($errors[0]->message) : 'unknown error';
    }

    /**
     * Write a local DTD declaring a default attribute and return an XML
     * document referencing it. The file is removed in tearDown.
     */
    private function dtdAttributeDocument(): string
    {
        $path = sys_get_temp_dir() . '/xmlutils-dtd-' . bin2hex(random_bytes(8)) . '.dtd';
        $this->tempFiles[] = $path;
        $this->assertNotFalse(file_put_contents($path, '<!ATTLIST r a CDATA "dflt">'));

        return '<!DOCTYPE r SYSTEM "file://' . $path . '"><r/>';
    }

    // Criterion 1

    public function testSourceDeclaresStrictTypesBeforeNamespace(): void
    {
        $source = file_get_contents(self::SOURCE_FILE);
        $this->assertIsString($source);

        // Concatenate the significant tokens (skipping the open tag, comments and
        // whitespace) up to the namespace keyword.
        $code = '';
        foreach (\PhpToken::tokenize($source) as $token) {
            if ($token->isIgnorable()) {
                continue;
            }
            if ($token->is(T_NAMESPACE)) {
                break;
            }
            $code .= $token->text;
        }
        $this->assertSame(
            'declare(strict_types=1);',
            $code,
            'declare(strict_types=1) must be the first statement, before namespace'
        );
    }

    // Criterion 2

    public function testLoadStringParsesElementsAndAttributes(): void
    {
        $xml = XmlUtils::loadString('<root><a>1</a><b id="x">two</b></root>');

        $this->assertSame('root', $xml->getName());
        $this->assertSame('1', (string) $xml->a);
        $this->assertSame('two', (string) $xml->b);
        $this->assertSame('x', (string) $xml->b['id']);
    }

    // Criterion 3

    public function testLoadStringWithNoCdataFlattensCdata(): void
    {
        $xml = XmlUtils::loadString('<r><![CDATA[hi <b>]]></r>', LIBXML_NOCDATA);

        $this->assertSame('hi <b>', (string) $xml);
        $out = $xml->asXML();
        $this->assertIsString($out);
        $this->assertStringNotContainsString('<![CDATA[', $out);
    }

    public function testLoadStringWithoutNoCdataKeepsCdata(): void
    {
        $xml = XmlUtils::loadString('<r><![CDATA[hi <b>]]></r>');

        $this->assertSame('hi <b>', (string) $xml);
        $out = $xml->asXML();
        $this->assertIsString($out);
        $this->assertStringContainsString('<![CDATA[', $out);
    }

    // Flag-accepted tests only: LIBXML_NOEMPTYTAG shares its value (4) with
    // LIBXML_DTDLOAD and has no observable effect on asXML(), so these tests
    // only check that the flag is accepted without breaking the parse. Merging
    // of extra flags is proven by the LIBXML_DTDATTR tests below.
    public function testLoadStringAcceptsNoEmptyTagFlag(): void
    {
        $xml = XmlUtils::loadString('<r><e/></r>', LIBXML_NOEMPTYTAG);

        $this->assertSame('r', $xml->getName());
        $this->assertCount(1, $xml);
        $this->assertSame('e', $xml->e->getName());
        $this->assertSame('', (string) $xml->e);
    }

    public function testLoadStringWithoutNoEmptyTagKeepsSelfClosing(): void
    {
        $xml = XmlUtils::loadString('<r><e/></r>');

        $out = $xml->asXML();
        $this->assertIsString($out);
        $this->assertStringContainsString('<e/>', $out);
    }

    public function testLoadStringMergesDtdAttrExtraFlag(): void
    {
        $doc = $this->dtdAttributeDocument();

        $default = XmlUtils::loadString($doc);
        $this->assertFalse(isset($default['a']));
        $this->assertSame('', (string) $default['a']);

        $withFlag = XmlUtils::loadString($doc, LIBXML_DTDATTR);
        $this->assertTrue(isset($withFlag['a']));
        $this->assertSame('dflt', (string) $withFlag['a']);
    }

    public function testTryLoadStringMergesDtdAttrExtraFlag(): void
    {
        $doc = $this->dtdAttributeDocument();

        $default = XmlUtils::tryLoadString($doc);
        $this->assertNotNull($default);
        $this->assertSame('', (string) $default['a']);

        $withFlag = XmlUtils::tryLoadString($doc, LIBXML_DTDATTR);
        $this->assertNotNull($withFlag);
        $this->assertSame('dflt', (string) $withFlag['a']);
    }

    // Criterion 5

    public function testLoadStringReturnsRequestedSubclass(): void
    {
        $xml = XmlUtils::loadString('<r/>', 0, SimpleXMLIterator::class);

        $this->assertSame(SimpleXMLIterator::class, $xml::class);
    }

    public function testLoadStringDefaultsToExactlySimpleXmlElement(): void
    {
        $xml = XmlUtils::loadString('<r/>');

        $this->assertSame(SimpleXMLElement::class, $xml::class);
    }

    // Criterion 6

    #[DataProvider('malformedXmlProvider')]
    public function testLoadStringThrowsWithLibxmlMessageOnMalformedInput(string $input): void
    {
        $expectedMessage = $this->libxmlFirstMessage($input);

        try {
            XmlUtils::loadString($input);
            $this->fail('Expected XmlParseException was not thrown');
        } catch (XmlParseException $e) {
            $prefix = 'Failed to parse XML: ';
            $this->assertStringStartsWith($prefix, $e->getMessage());
            $remainder = substr($e->getMessage(), strlen($prefix));
            $this->assertNotSame('', $remainder);
            $this->assertStringContainsStringIgnoringCase($expectedMessage, $remainder);
        }
    }

    public function testXmlParseExceptionIsARuntimeException(): void
    {
        $this->assertTrue((new \ReflectionClass(XmlParseException::class))->isSubclassOf(\RuntimeException::class));
    }

    // Criterion 7

    #[DataProvider('malformedXmlProvider')]
    public function testTryLoadStringReturnsNullOnMalformedInput(string $input): void
    {
        $this->assertNull(XmlUtils::tryLoadString($input));
    }

    public function testTryLoadStringMatchesLoadStringForValidInput(): void
    {
        $input = '<root><a>1</a><b id="x">two</b></root>';

        $tried = XmlUtils::tryLoadString($input);

        $this->assertNotNull($tried);
        $this->assertSame(XmlUtils::loadString($input)->asXML(), $tried->asXML());
    }

    public function testTryLoadStringHonoursExtraFlags(): void
    {
        $cdata = XmlUtils::tryLoadString('<r><![CDATA[hi <b>]]></r>', LIBXML_NOCDATA);
        $this->assertNotNull($cdata);
        $this->assertSame('hi <b>', (string) $cdata);
        $cdataOut = $cdata->asXML();
        $this->assertIsString($cdataOut);
        $this->assertStringNotContainsString('<![CDATA[', $cdataOut);

        $keptCdata = XmlUtils::tryLoadString('<r><![CDATA[hi <b>]]></r>');
        $this->assertNotNull($keptCdata);
        $keptOut = $keptCdata->asXML();
        $this->assertIsString($keptOut);
        $this->assertStringContainsString('<![CDATA[', $keptOut);

        // Flag-accepted check only (see testLoadStringAcceptsNoEmptyTagFlag).
        $passedThrough = XmlUtils::tryLoadString('<r><e/></r>', LIBXML_NOEMPTYTAG);
        $this->assertNotNull($passedThrough);
        $this->assertSame('r', $passedThrough->getName());
        $this->assertSame('e', $passedThrough->e->getName());

        $selfClosing = XmlUtils::tryLoadString('<r><e/></r>');
        $this->assertNotNull($selfClosing);
        $selfClosingOut = $selfClosing->asXML();
        $this->assertIsString($selfClosingOut);
        $this->assertStringContainsString('<e/>', $selfClosingOut);
    }

    public function testTryLoadStringHonoursClass(): void
    {
        $sub = XmlUtils::tryLoadString('<r/>', 0, SimpleXMLIterator::class);
        $this->assertNotNull($sub);
        $this->assertSame(SimpleXMLIterator::class, $sub::class);

        $default = XmlUtils::tryLoadString('<r/>');
        $this->assertNotNull($default);
        $this->assertSame(SimpleXMLElement::class, $default::class);
    }

    // Criterion 8

    // LIBXML_NOENT (entity case) and LIBXML_DTDLOAD (DTD case) make the attack
    // live: without them libxml never tries to fetch, so NONET would be untested.
    // Either a parse failure or a successful parse without the fetch is fine;
    // a connection to the listener or any served content is not.

    public function testExternalEntityOverNetworkIsNotFetched(): void
    {
        $server = $this->listenOnEphemeralPort($port);

        try {
            $xml = XmlUtils::loadString(
                '<!DOCTYPE r [<!ENTITY x SYSTEM "http://127.0.0.1:' . $port . '/secret">]><r>&x;</r>',
                LIBXML_NOENT
            );
            $this->assertStringNotContainsString('secret', (string) $xml);
        } catch (XmlParseException) {
            // Failing to load the blocked entity is an acceptable outcome.
        } finally {
            $this->assertNoConnection($server);
        }
    }

    public function testExternalDtdOverNetworkIsNotFetched(): void
    {
        $server = $this->listenOnEphemeralPort($port);

        try {
            $xml = XmlUtils::loadString(
                '<!DOCTYPE r SYSTEM "http://127.0.0.1:' . $port . '/d.dtd"><r>content</r>',
                LIBXML_DTDLOAD
            );
            $this->assertSame('r', $xml->getName());
            $this->assertSame('content', (string) $xml);
        } catch (XmlParseException) {
            // Failing to load the blocked DTD is an acceptable outcome.
        } finally {
            $this->assertNoConnection($server);
        }
    }

    /**
     * Listener is registered for closing in tearDown so a failed assertion
     * cannot leak it.
     *
     * @param-out int $port
     * @return resource
     */
    private function listenOnEphemeralPort(?int &$port)
    {
        // A regression makes libxml connect and then wait for a reply that never
        // comes; shorten the stream timeout so that fails in seconds, not 60s.
        if ($this->originalSocketTimeout === null) {
            $this->originalSocketTimeout = ini_set('default_socket_timeout', '2');
        }

        $errno = 0;
        $errstr = '';
        set_error_handler(static fn(): bool => true);
        try {
            $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        } finally {
            restore_error_handler();
        }
        if ($server === false) {
            $this->markTestSkipped('Cannot bind a local listening socket: ' . $errstr);
        }
        $name = stream_socket_get_name($server, false);
        if ($name === false) {
            fclose($server);
            $this->markTestSkipped('Cannot determine local socket port');
        }
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        stream_set_blocking($server, false);
        $this->sockets[] = $server;

        return $server;
    }

    /**
     * @param resource $server
     */
    private function assertNoConnection($server): void
    {
        set_error_handler(static fn(): bool => true);
        try {
            // Warns "Accept failed" when nothing is pending; that is the expected case.
            $client = stream_socket_accept($server, 0);
        } finally {
            restore_error_handler();
        }
        if ($client !== false) {
            fclose($client);
        }
        $this->assertFalse($client, 'XmlUtils must not open a network connection while parsing');
    }

    // Criterion 9
    //
    // LIBXML_NONET does not itself block file:// entities. This test pins that
    // the default flags omit LIBXML_NOENT, so a local file entity is never
    // expanded into the document. Either a parse failure or a successful parse
    // is acceptable; the file contents must not appear.

    public function testLocalFileEntityIsNotExpandedWithDefaultFlags(): void
    {
        $marker = 'XMLUTILS-LOCAL-FILE-MARKER-' . bin2hex(random_bytes(8));
        $path = sys_get_temp_dir() . '/xmlutils-entity-' . bin2hex(random_bytes(8)) . '.txt';
        $this->tempFiles[] = $path;
        $this->assertNotFalse(file_put_contents($path, $marker));

        try {
            $xml = XmlUtils::loadString(
                '<!DOCTYPE r [<!ENTITY x SYSTEM "file://' . $path . '">]><r>&x;</r>'
            );
            $this->assertStringNotContainsString($marker, (string) $xml);
            $out = $xml->asXML();
            $this->assertIsString($out);
            $this->assertStringNotContainsString($marker, $out);
        } catch (XmlParseException) {
            // Refusing to parse is an acceptable outcome.
        }
    }

    // Criterion 10

    #[DataProvider('initialErrorStateProvider')]
    public function testErrorStateRestoredAfterSuccessfulLoad(bool $initial): void
    {
        libxml_use_internal_errors($initial);

        XmlUtils::loadString('<r/>');

        $this->assertSame($initial, libxml_use_internal_errors());
    }

    #[DataProvider('initialErrorStateProvider')]
    public function testErrorStateRestoredAfterFailingLoad(bool $initial): void
    {
        libxml_use_internal_errors($initial);

        try {
            XmlUtils::loadString('<root><a>');
            $this->fail('Expected XmlParseException was not thrown');
        } catch (XmlParseException) {
            $this->assertSame($initial, libxml_use_internal_errors());
        }
    }

    #[DataProvider('initialErrorStateProvider')]
    public function testErrorStateRestoredAfterFailingTryLoad(bool $initial): void
    {
        libxml_use_internal_errors($initial);

        $this->assertNull(XmlUtils::tryLoadString('<root><a>'));

        $this->assertSame($initial, libxml_use_internal_errors());
    }

    // Criterion 11

    #[DataProvider('initialErrorStateProvider')]
    public function testNoLibxmlErrorsLeakAfterFailingParse(bool $initial): void
    {
        libxml_use_internal_errors($initial);

        try {
            XmlUtils::loadString('<root><a>');
            $this->fail('Expected XmlParseException was not thrown');
        } catch (XmlParseException) {
            $this->assertSame([], libxml_get_errors());
        }

        $this->assertNull(XmlUtils::tryLoadString('<root><a></b></root>'));
        $this->assertSame([], libxml_get_errors());
    }
}
