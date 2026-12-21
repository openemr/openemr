<?php

namespace OpenEMR\Tests\Rector\Fixture;

function leaveAlone(array $data, string $text, ?string $maybe, bool $assoc, int $flags): array
{
    return [
        // No JSON_THROW_ON_ERROR: the call can return false or null, so the wrapper would change behavior.
        json_encode($data),
        json_decode($text, true),
        // Partial output wins over throwing, and the wrapper drops it.
        json_encode($data, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR),
        // The wrapper takes no encode depth.
        json_encode($data, JSON_THROW_ON_ERROR, 16),
        // Flags in a variable may or may not include JSON_THROW_ON_ERROR.
        json_encode($data, $flags),
        // A variable beside the throw flag could hold JSON_PARTIAL_OUTPUT_ON_ERROR.
        json_encode($data, JSON_THROW_ON_ERROR | $flags),
        // A non-int term works in the bitwise OR but not in the wrapper's int parameter.
        json_encode($data, JSON_THROW_ON_ERROR | '128'),
        // A user constant could alias JSON_PARTIAL_OUTPUT_ON_ERROR, whatever its name.
        json_encode($data, JSON_THROW_ON_ERROR | JSON_CUSTOM),
        // The wrapper takes no extra decode flags.
        json_decode($text, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING),
        // The wrapper always decodes arrays at depth 512.
        json_decode($text, true, 16, JSON_THROW_ON_ERROR),
        // A non-literal $associative could be either mode.
        json_decode($text, $assoc, 512, JSON_THROW_ON_ERROR),
        // A null would reach Json::decode(string) as a TypeError instead of a JsonException.
        json_decode($maybe, true, 512, JSON_THROW_ON_ERROR),
        // Named arguments.
        json_encode(value: $data, flags: JSON_THROW_ON_ERROR),
        // First-class callable.
        array_map(json_encode(...), [$data]),
    ];
}
