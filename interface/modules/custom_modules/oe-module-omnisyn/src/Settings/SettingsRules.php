<?php

/**
 * Value rules shared by the settings form and the provisioning step. Request free, no state.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Settings;

final readonly class SettingsRules
{
    public const ROLES = ['CLINIC_CLERK', 'CLINIC_DOCTOR'];
    public const RESIDENCY_CODES = ['SC', 'PR', 'EP', 'MDW'];

    public function isValidFieldId(string $field): bool
    {
        return preg_match('/^[A-Za-z0-9_]+$/D', $field) === 1;
    }

    public function isValidCodeTypes(string $codeTypes): bool
    {
        return preg_match('/^[A-Za-z0-9_, ]+$/D', $codeTypes) === 1;
    }

    public function isAllowedRole(string $role): bool
    {
        return in_array($role, self::ROLES, true);
    }

    public function isValidBaseUrl(string $url): bool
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
        $nat64 = str_starts_with($packed, "\0\x64\xff\x9b") &&substr($packed, 4, 8) === $zeros(8);
        if ($mapped || $compatible || $translated || $nat64) {
            return $this->isLinkLocalV4Bytes($packed, 12);
        }
        if (str_starts_with($packed, "\x20\x02")) {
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
     * @return array{string, string}|null
     */
    public function residencyLine(string $line): ?array
    {
        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) {
            return null;
        }
        $value = trim($parts[0]);
        $code = strtoupper(trim($parts[1]));
        return $value !== '' && in_array($code, self::RESIDENCY_CODES, true) ? [$value, $code] : null;
    }

    /**
     * @return array{string, string}|null
     */
    public function overrideLine(string $line): ?array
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
