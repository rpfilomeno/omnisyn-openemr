<?php

/**
 * PasswordHasher fake: records every plaintext it was handed and returns a value that does not contain it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Provision\PasswordHasher;

final class FakePasswordHasher implements PasswordHasher
{
    public const HASH_PREFIX = 'FAKE-HASH-';

    /** @var list<string> plaintexts received, in order */
    public array $received = [];

    public ?\Throwable $failure = null;

    public function hash(string $password): string
    {
        $this->received[] = $password;
        if ($this->failure !== null) {
            throw $this->failure;
        }
        return self::HASH_PREFIX . sha1('fake-salt' . $password);
    }
}
