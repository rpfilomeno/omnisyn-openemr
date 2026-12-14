<?php

/**
 * Test double: the fee-sheet access group store. Records every call and can be told to fail.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Provision\DemoAccessGroupStore;

final class FakeAccessGroupStore implements DemoAccessGroupStore
{
    /** @var list<string> */
    public array $calls = [];

    public ?\Throwable $ensureFailure = null;

    /** Called at the start of ensureGroup(), to let a test look at the world at that moment. */
    public ?\Closure $onEnsure = null;

    public bool $hasAcl;

    /**
     * @param ?bool $hasAcl whether the group's ACL exists; defaults to whether the group exists
     */
    public function __construct(public bool $exists = false, ?bool $hasAcl = null)
    {
        $this->hasAcl = $hasAcl ?? $exists;
    }

    public function groupExists(): bool
    {
        $this->calls[] = 'groupExists';
        return $this->exists;
    }

    public function ensureGroup(): bool
    {
        $this->calls[] = 'ensureGroup';
        if ($this->onEnsure !== null) {
            ($this->onEnsure)();
        }
        if ($this->ensureFailure !== null) {
            throw $this->ensureFailure;
        }
        $wrote = !$this->exists || !$this->hasAcl;
        $this->exists = true;
        $this->hasAcl = true;
        return $wrote;
    }
}
