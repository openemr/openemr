<?php

/**
 * Header
 */

namespace OpenEMR\Tests\Rector\Fixture;

function acceptsIntOnly(int $value): void
{
}

acceptsIntOnly('5');
