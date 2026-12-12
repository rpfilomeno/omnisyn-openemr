<?php

/**
 * Crypto fake that visibly transforms values: ciphertext is the plaintext behind an "enc:" prefix.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Crypto\KeySource;

final class PrefixCrypto implements CryptoInterface
{
    public const PREFIX = 'enc:';

    /** @var list<string> every plaintext handed to encryptForDatabase */
    public array $encrypted = [];

    public function encryptStandard(?string $value, KeySource $keySource = KeySource::Drive): string
    {
        return self::PREFIX . ($value ?? '');
    }

    public function decryptStandard(?string $value, KeySource $keySource = KeySource::Drive, ?int $minimumVersion = null): false|string
    {
        return $this->strip($value);
    }

    public function cryptCheckStandard(?string $value): bool
    {
        return $value !== null && str_starts_with($value, self::PREFIX);
    }

    public function encryptForDatabase(?string $value): string
    {
        $this->encrypted[] = $value ?? '';
        return self::PREFIX . ($value ?? '');
    }

    public function encryptForFilesystem(?string $value): string
    {
        return self::PREFIX . ($value ?? '');
    }

    /**
     * @throws CryptoGenException when the value does not carry the prefix (as a key mismatch would)
     */
    public function decryptFromDatabase(?string $value, ?int $minimumVersion = null): string
    {
        $plain = $this->strip($value);
        if ($plain === false) {
            throw new CryptoGenException('cannot decrypt');
        }
        return $plain;
    }

    public function decryptFromFilesystem(?string $value): string
    {
        return $this->decryptFromDatabase($value);
    }

    public function isDatabaseValueLatest(string $value): bool
    {
        return true;
    }

    public function isFilesystemValueLatest(string $value): bool
    {
        return true;
    }

    private function strip(?string $value): false|string
    {
        if ($value === null || !str_starts_with($value, self::PREFIX)) {
            return false;
        }
        return substr($value, strlen(self::PREFIX));
    }
}
