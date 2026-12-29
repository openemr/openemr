<?php

/*
 * Header written as a plain block comment
 *
 * @package OpenEMR
 */

namespace OpenEMR\Tests\Rector\Fixture;

function acceptsBool(bool $value): bool
{
    return $value;
}
-----
<?php

/*
 * Header written as a plain block comment
 *
 * @package OpenEMR
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Rector\Fixture;

function acceptsBool(bool $value): bool
{
    return $value;
}
