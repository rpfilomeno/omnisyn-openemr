<?php

/**
 * Lists the catalogue demo users that exist, are active and carry the demo marker.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Login;

use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Modules\OmniSyn\Provision\DemoUsers;
use Psr\Log\LoggerInterface;

final readonly class QueryUtilsDemoLoginUserProvider implements DemoLoginUserProvider
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function available(): array
    {
        $catalogue = DemoUsers::all();
        $names = array_map(static fn($user): string => $user->username, $catalogue);
        // Only catalogue names are bound, so no other username can come back; the list placeholders are the only
        // part of the statement built at run time.
        $sql = str_replace(
            '@names',
            implode(', ', array_fill(0, count($names), '?')),
            <<<'SQL'
            SELECT username FROM users
            WHERE active = 1 AND info = ? AND username IN (@names)
            SQL
        );
        try {
            $rows = QueryUtils::fetchRecords($sql, [DemoUsers::LABEL, ...$names]);
        } catch (SqlQueryException | DbalException $e) {
            // The login page must never break because of this convenience: log the cause and offer nothing.
            $this->logger->error('The demo login accounts could not be listed', ['exception' => $e]);
            return [];
        }
        $present = [];
        foreach ($rows as $row) {
            if (is_string($row['username'] ?? null)) {
                $present[$row['username']] = true;
            }
        }
        $entries = [];
        foreach ($catalogue as $user) {
            if (isset($present[$user->username])) {
                $entries[] = new DemoLoginEntry($user->username, $user->firstName . ' ' . $user->lastName);
            }
        }
        return $entries;
    }
}
