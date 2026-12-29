<?php

/**
 * Mutator that records the context it gets, for the branch-cut command tests
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Command;

use OpenEMR\Common\Command\ReleasePrep\MutatorContext;
use OpenEMR\Common\Command\ReleasePrep\MutatorInterface;
use OpenEMR\Common\Command\ReleasePrep\MutatorResult;

final class BranchCutContextRecordingMutator implements MutatorInterface
{
    public ?MutatorContext $lastContext = null;

    public function name(): string
    {
        return 'context-recording-mutator';
    }

    public function apply(MutatorContext $context): MutatorResult
    {
        $this->lastContext = $context;
        return MutatorResult::noop();
    }
}
