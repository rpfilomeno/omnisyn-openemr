<?php

/**
 * Independent HS256 reference implementation. Shares no code with the module.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

final class ReferenceJwt
{
    public static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function unb64(string $text): string
    {
        $padded = strtr($text, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
        $raw = base64_decode($padded, true);
        if ($raw === false) {
            throw new \InvalidArgumentException('not base64url');
        }
        return $raw;
    }

    public static function sign(string $signingInput, string $key): string
    {
        return self::b64(hash_hmac('sha256', $signingInput, $key, true));
    }

    /**
     * Mints a token the way the spec says, for cross-checking vectors.
     *
     * @param array<string, mixed> $claims
     */
    public static function mint(array $claims, string $key): string
    {
        $head = self::b64('{"alg":"HS256","typ":"JWT"}');
        $body = self::b64(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        return $head . '.' . $body . '.' . self::sign($head . '.' . $body, $key);
    }

    public static function verify(string $jwt, string $key): bool
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return false;
        }
        return hash_equals(self::sign($parts[0] . '.' . $parts[1], $key), $parts[2]);
    }

    /**
     * @return array{header_raw: string, claims: array<string, mixed>, claims_raw: string, signature: string}
     */
    public static function parse(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new \InvalidArgumentException('a compact JWT has three segments');
        }
        $claimsRaw = self::unb64($parts[1]);
        $claims = json_decode($claimsRaw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($claims)) {
            throw new \InvalidArgumentException('claims are not an object');
        }
        $typed = [];
        foreach ($claims as $name => $claim) {
            $typed[(string) $name] = $claim;
        }
        return [
            'header_raw' => self::unb64($parts[0]),
            'claims' => $typed,
            'claims_raw' => $claimsRaw,
            'signature' => $parts[2],
        ];
    }

    public static function claimInt(string $jwt, string $name): int
    {
        $value = self::parse($jwt)['claims'][$name] ?? null;
        if (!is_int($value)) {
            throw new \UnexpectedValueException('claim ' . $name . ' is not an int');
        }
        return $value;
    }

    public static function claimString(string $jwt, string $name): string
    {
        $value = self::parse($jwt)['claims'][$name] ?? null;
        if (!is_string($value)) {
            throw new \UnexpectedValueException('claim ' . $name . ' is not a string');
        }
        return $value;
    }
}
