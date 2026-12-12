<?php

/**
 * DemoPatientStore over patient_data and the core PatientService.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\PatientService;

final readonly class PatientServiceDemoStore implements DemoPatientStore
{
    /**
     * @param \Closure(): PatientService $serviceFactory called when a patient is created, so the service reads the
     *        patient_data columns after the residency column was added
     */
    public function __construct(private \Closure $serviceFactory)
    {
    }

    public function hasColumn(string $column): bool
    {
        QueryUtils::clearSchemaCache();
        return in_array($column, QueryUtils::listTableFields('patient_data'), true);
    }

    public function findPid(string $pubpid): ?int
    {
        $pid = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT pid FROM patient_data
            WHERE pubpid = ?
            ORDER BY id
            LIMIT 1
            SQL,
            'pid',
            [$pubpid]
        );
        return is_numeric($pid) ? (int) $pid : null;
    }

    public function create(string $pubpid, string $firstName, string $lastName, string $dateOfBirth, string $sex, string $residencyColumn, string $residencyValue): int
    {
        $result = ($this->serviceFactory)()->insert([
            'pubpid' => $pubpid,
            'fname' => $firstName,
            'lname' => $lastName,
            'DOB' => $dateOfBirth,
            'sex' => $sex,
            $residencyColumn => $residencyValue,
        ]);
        $data = $result->getData();
        $first = is_array($data) ? ($data[0] ?? null) : null;
        $pid = is_array($first) ? ($first['pid'] ?? null) : null;
        if (!$result->isValid() || $result->hasInternalErrors() || !is_numeric($pid)) {
            throw new \RuntimeException('The patient service refused a demo patient.');
        }
        return (int) $pid;
    }
}
