<?php

namespace OpenEMR\Tests\Rector\Fixture;

function readInFinally(string $value): ?string
{
    $raw = null;
    try {
        $raw = base64_decode($value, true);
        if ($raw === false) {
            return null;
        }

        return $raw;
    } finally {
        logResult($raw);
    }
}

function logResult(string|false|null $raw): void
{
}
