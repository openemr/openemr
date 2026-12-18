<?php

/**
 * Fixture for ForbiddenSessionAllowWriteRuleTest.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan\data;

function optIn(): bool
{
    return true;
}

function optInWithInt(): int
{
    return 1;
}

function optInConditionally(bool $write): bool
{
    return $write;
}

// Always falsy, so the session stays read-only — the rule must not flag these.
function stayReadOnly(): bool
{
    return false;
}

function stayReadOnlyWithInt(): int
{
    return 0;
}

function stayReadOnlyWithNull(): ?int
{
    return null;
}

function otherVariable(): bool
{
    // Not $sessionAllowWrite — the rule must leave other variables alone.
    $allowWrite = true;
    return $allowWrite;
}

function optInIfUnset(): bool
{
    $sessionAllowWrite ??= true;
    return $sessionAllowWrite;
}

function stayReadOnlyIfUnset(): bool
{
    // ??= with a falsy value still leaves the session read-only.
    $sessionAllowWrite ??= false;
    return $sessionAllowWrite;
}
