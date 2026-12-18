<?php

/**
 * Header
 *
 * @package OpenEMR
 */

namespace OpenEMR\Tests\Rector\Fixture;

function acceptsInt(int $value): int
{
    return $value;
}

acceptsInt(5);
-----
<?php

/**
 * Header
 *
 * @package OpenEMR
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Rector\Fixture;

function acceptsInt(int $value): int
{
    return $value;
}

acceptsInt(5);
