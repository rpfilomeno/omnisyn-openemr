<?php

/**
 * Validates the settings form. Nothing is stored when any field is refused.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use OpenEMR\Modules\OmniSyn\Settings\SettingsRepository;
use Symfony\Component\HttpFoundation\Request;

final readonly class SettingsValidator
{
    public const ERR_URL = 'The base URL must be https (http only for localhost) and must not contain credentials, a query or a fragment.';
    public const ERR_NUMBER = 'A numeric setting is out of range.';
    public const ERR_FIELD = 'The residency field name may only contain letters, digits and underscores.';
    public const ERR_RESIDENCY_MAP = 'Each residency mapping line must be VALUE=SC, PR, EP or MDW.';
    public const ERR_OVERRIDES = 'Each patient token override must be PID=TOKEN in the OmniSyn token format.';
    public const ERR_ROLE = 'A role mapping value is not allowed.';
    public const ERR_CODE_TYPES = 'Code types may only contain letters, digits, underscores and commas.';
    public const ERR_INCOMPLETE = 'Base URL, integration id and key are required before turning the check on.';

    /**
     * @param list<string> $knownGroups ACL group titles offered on the form
     */
    public function __construct(private array $knownGroups, private bool $keyAlreadyStored)
    {
    }

    public function parse(Request $request): SettingsInput
    {
        $errors = [];
        $baseUrl = trim($request->request->getString('base_url'));
        if ($baseUrl !== '' && !$this->validUrl($baseUrl)) {
            $errors[] = self::ERR_URL;
        }
        $integrationId = trim($request->request->getString('integration_id'));
        $key = $request->request->getString('integration_key');
        $newKey = $key === '' ? null : $key;

        $numbers = [];
        foreach ([
            SettingsRepository::KEY_TIMEOUT_MS => [100, 5000],
            SettingsRepository::KEY_FAILURES => [1, 100],
            SettingsRepository::KEY_COOLDOWN => [1, 86400],
            SettingsRepository::KEY_BACKOFF_CAP => [60, 86400],
        ] as $name => [$min, $max]) {
            $parsed = filter_var($request->request->getString($name), FILTER_VALIDATE_INT);
            if (!is_int($parsed) || $parsed < $min || $parsed > $max) {
                $errors[] = self::ERR_NUMBER;
                continue;
            }
            $numbers[$name] = (string) $parsed;
        }

        $codeTypes = trim($request->request->getString('tosp_code_types'));
        if ($codeTypes !== '' && preg_match('/^[A-Za-z0-9_, ]+$/D', $codeTypes) !== 1) {
            $errors[] = self::ERR_CODE_TYPES;
        }

        $field = trim($request->request->getString('residency_field_id'));
        if ($field !== '' && preg_match('/^[A-Za-z0-9_]+$/D', $field) !== 1) {
            $errors[] = self::ERR_FIELD;
        }

        $residencyMap = $this->lines($request->request->getString('residency_map'), $this->residencyLine(...), $errors, self::ERR_RESIDENCY_MAP);
        $overrides = $this->lines($request->request->getString('patient_token_overrides'), $this->overrideLine(...), $errors, self::ERR_OVERRIDES);

        $roleMap = [];
        foreach ($request->request->all('role_map') as $group => $role) {
            if (!is_string($role) || $role === '') {
                continue;
            }
            if (!in_array((string) $group, $this->knownGroups, true) || !in_array($role, ['CLINIC_CLERK', 'CLINIC_DOCTOR'], true)) {
                $errors[] = self::ERR_ROLE;
                continue;
            }
            $roleMap[(string) $group] = $role;
        }

        $enabled = $request->request->getBoolean('enabled');
        if ($enabled && ($baseUrl === '' || $integrationId === '' || ($newKey === null && !$this->keyAlreadyStored))) {
            $errors[] = self::ERR_INCOMPLETE;
        }

        $values = $numbers + [
            SettingsRepository::KEY_ENABLED => $enabled ? '1' : '0',
            SettingsRepository::KEY_BASE_URL => rtrim($baseUrl, '/'),
            SettingsRepository::KEY_INTEGRATION_ID => $integrationId,
            SettingsRepository::KEY_TOSP => $codeTypes,
            SettingsRepository::KEY_RESIDENCY_FIELD => $field,
            SettingsRepository::KEY_RESIDENCY_MAP => json_encode($residencyMap, JSON_THROW_ON_ERROR),
            SettingsRepository::KEY_TOKEN_OVERRIDES => json_encode($overrides, JSON_THROW_ON_ERROR),
            SettingsRepository::KEY_ROLE_MAP => json_encode($roleMap, JSON_THROW_ON_ERROR),
        ];
        return new SettingsInput($values, $newKey, array_values(array_unique($errors)));
    }

    private function validUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (str_contains($url, '?') || str_contains($url, '#')) {
            return false;
        }
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $host = $parts['host'] ?? '';
        $scheme = $parts['scheme'] ?? '';
        if ($host === '') {
            return false;
        }
        // Allow-list first: plain ASCII names, or an IP literal in brackets. No percent escapes, non-ASCII
        // characters, backslashes, control characters or zone ids can get past this.
        if (preg_match('/^[A-Za-z0-9.-]+$|^\[[0-9A-Fa-f:.]+\]$/D', $host) !== 1) {
            return false;
        }
        if ($scheme === 'https') {
            return !$this->isLinkLocalLiteral($host);
        }
        return $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /**
     * Hosts must be plain ASCII names or IP literals (checked before this method is reached). Refuses IP
     * literals in the link-local ranges (169.254.0.0/16, fe80::/10), the AWS IPv6 metadata address
     * fd00:ec2::254, and IPv6 forms that embed a link-local IPv4 address: IPv4-mapped (::ffff:0:0/96),
     * IPv4-translated (::ffff:0:0:0/96), NAT64 (64:ff9b::/96), 6to4 (2002::/16, address in bytes 2 to 5) and
     * IPv4-compatible (::a.b.c.d). A bracketed literal that inet_pton cannot read is refused. Cloud metadata
     * services live in these ranges. Loopback and private ranges stay allowed: on-premise and local test
     * servers are legitimate. One trailing dot is ignored. A host made only of numeric parts (decimal,
     * octal or 0x hex, such as 2852039166 or 0xa9fea9fe) is read as inet_aton does and refused when it is
     * link-local or cannot be read. DNS names are not resolved and are not checked here.
     */
    private function isLinkLocalLiteral(string $host): bool
    {
        if (str_starts_with($host, '[')) {
            return $this->isLinkLocalIpv6(substr($host, 1, -1));
        }
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }
        $parts = explode('.', $host);
        foreach ($parts as $part) {
            if ($part !== '' && preg_match('/^(0[xX][0-9a-fA-F]*|[0-9]+)$/D', $part) !== 1) {
                return false;
            }
        }
        // Looks like a numeric IPv4 spelling that curl resolves like inet_aton; refuse when it cannot be read.
        $address = $this->parseNumericIpv4($parts);
        return $address === null || ((($address >> 24) & 0xff) === 169 && (($address >> 16) & 0xff) === 254);
    }

    private function isLinkLocalIpv6(string $literal): bool
    {
        $packed = inet_pton($literal);
        if ($packed === false || strlen($packed) !== 16) {
            return true;
        }
        if (ord($packed[0]) === 0xfe && (ord($packed[1]) & 0xc0) === 0x80) {
            return true;
        }
        if ($packed === inet_pton('fd00:ec2::254')) {
            return true;
        }
        $zeros = static fn (int $count): string => str_repeat("\0", $count);
        $first10Zero = substr($packed, 0, 10) === $zeros(10);
        $mapped = $first10Zero && substr($packed, 10, 2) === "\xff\xff";
        $compatible = substr($packed, 0, 12) === $zeros(12);
        $translated = substr($packed, 0, 8) === $zeros(8) && substr($packed, 8, 4) === "\xff\xff\0\0";
        $nat64 = substr($packed, 0, 4) === "\0\x64\xff\x9b" && substr($packed, 4, 8) === $zeros(8);
        if ($mapped || $compatible || $translated || $nat64) {
            return $this->isLinkLocalV4Bytes($packed, 12);
        }
        if (substr($packed, 0, 2) === "\x20\x02") {
            return $this->isLinkLocalV4Bytes($packed, 2);
        }
        return false;
    }

    private function isLinkLocalV4Bytes(string $packed, int $offset): bool
    {
        return ord($packed[$offset]) === 169 && ord($packed[$offset + 1]) === 254;
    }

    /**
     * Reads 1 to 4 dot-separated decimal, octal (leading 0) or hex (0x) parts the way inet_aton does.
     * The last part fills all the remaining bytes. Returns the 32-bit address, or null when unreadable.
     *
     * @param list<string> $parts
     */
    private function parseNumericIpv4(array $parts): ?int
    {
        $count = count($parts);
        if ($count < 1 || $count > 4) {
            return null;
        }
        $address = 0;
        foreach ($parts as $index => $part) {
            $value = $this->numericPart($part);
            if ($value === null) {
                return null;
            }
            if ($index < $count - 1) {
                if ($value > 255) {
                    return null;
                }
                $address |= $value << (8 * (3 - $index));
                continue;
            }
            if ($value >= 1 << (8 * (5 - $count))) {
                return null;
            }
            $address |= $value;
        }
        return $address;
    }

    private function numericPart(string $part): ?int
    {
        if (preg_match('/^0[xX]([0-9a-fA-F]+)$/D', $part, $hex) === 1) {
            $digits = ltrim($hex[1], '0');
            if (strlen($digits) > 8) {
                return null;
            }
            $value = hexdec($digits === '' ? '0' : $digits);
            return is_int($value) ? $value : null;
        }
        if (preg_match('/^0([0-7]+)$/D', $part, $oct) === 1) {
            $digits = ltrim($oct[1], '0');
            if (strlen($digits) > 11) {
                return null;
            }
            $value = octdec($digits === '' ? '0' : $digits);
            return is_int($value) ? $value : null;
        }
        if (preg_match('/^(0|[1-9][0-9]{0,9})$/D', $part) === 1) {
            return (int) $part;
        }
        return null;
    }

    /**
     * @param callable(string): ?array{string, string} $parse
     * @param list<string> $errors
     * @return array<string, string>
     */
    private function lines(string $text, callable $parse, array &$errors, string $error): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $pair = $parse($line);
            if ($pair === null) {
                $errors[] = $error;
                continue;
            }
            $out[$pair[0]] = $pair[1];
        }
        return $out;
    }

    /**
     * @return array{string, string}|null
     */
    private function residencyLine(string $line): ?array
    {
        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) {
            return null;
        }
        $value = trim($parts[0]);
        $code = strtoupper(trim($parts[1]));
        return $value !== '' && in_array($code, ['SC', 'PR', 'EP', 'MDW'], true) ? [$value, $code] : null;
    }

    /**
     * @return array{string, string}|null
     */
    private function overrideLine(string $line): ?array
    {
        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) {
            return null;
        }
        $pid = trim($parts[0]);
        $token = trim($parts[1]);
        if (preg_match('/^\d+$/D', $pid) !== 1 || preg_match('/^(SYN|OEMR)-[A-Za-z0-9-]{2,40}$/D', $token) !== 1) {
            return null;
        }
        return [$pid, $token];
    }
}
