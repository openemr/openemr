<?php

/**
 * A TaskSettingsLock for tests: free or held elsewhere as the test sets it, and recording what
 * was asked of it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Task;

use OpenEMR\Task\TaskSettingsLock;

final class FakeTaskSettingsLock implements TaskSettingsLock
{
    /** @var list<string> each call, as "acquire:{wait}" or "release" */
    public array $calls = [];

    /** Whether this side holds it now. */
    public bool $held = false;

    /**
     * @param bool $heldElsewhere true when another process holds it, so acquiring fails
     */
    public function __construct(public bool $heldElsewhere = false)
    {
    }

    public function acquire(int $waitSeconds): bool
    {
        $this->calls[] = 'acquire:' . $waitSeconds;
        $this->held = !$this->heldElsewhere;
        return $this->held;
    }

    public function release(): void
    {
        $this->calls[] = 'release';
        $this->held = false;
    }
}
