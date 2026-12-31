<?php

/**
 * Mutator that records each call for the release-prep command tests
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Command\ReleasePrep;

use OpenEMR\Common\Command\ReleasePrep\MutatorContext;
use OpenEMR\Common\Command\ReleasePrep\MutatorInterface;
use OpenEMR\Common\Command\ReleasePrep\MutatorResult;

final class RecordingMutator implements MutatorInterface
{
    private static int $sequence = 0;

    public int $callCount = 0;
    public int $lastCalledAt = -1;

    public function __construct(private readonly string $label)
    {
    }

    public function name(): string
    {
        return $this->label;
    }

    public function apply(MutatorContext $context): MutatorResult
    {
        $this->callCount++;
        $this->lastCalledAt = self::$sequence++;
        return MutatorResult::noop();
    }
}
