<?php

namespace OpenEMR\Tests\Rector\Fixture;

function acceptsString(string $value): string
{
    return $value;
}
-----
<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Rector\Fixture;

function acceptsString(string $value): string
{
    return $value;
}
