<?php

function stringable(\Stringable $label, callable $next): string
{
    return 'x.php?a=' . urlencode($label) . '&b=' . urlencode((string) $next());
}

function mixedValue(mixed $label, callable $next): string
{
    return 'x.php?a=' . urlencode($label) . '&b=' . urlencode((string) $next());
}

function floatValue(float $amount, callable $next): string
{
    return 'x.php?a=' . urlencode($amount) . '&b=' . urlencode((string) $next());
}
