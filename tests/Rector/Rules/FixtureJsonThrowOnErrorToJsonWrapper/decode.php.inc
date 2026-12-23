<?php

namespace OpenEMR\Tests\Rector\Fixture;

function decodeIt(string $text): array
{
    $rows = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
    $object = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
    $nullAssoc = json_decode($text, null, 512, JSON_THROW_ON_ERROR);
    $shallow = json_decode($text, false, 8, JSON_THROW_ON_ERROR);
    return [$rows, $object, $nullAssoc, $shallow];
}
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function decodeIt(string $text): array
{
    $rows = \OpenEMR\Common\Utils\Json::decode($text);
    $object = \OpenEMR\Common\Utils\Json::decodeObjects($text);
    $nullAssoc = \OpenEMR\Common\Utils\Json::decodeObjects($text);
    $shallow = \OpenEMR\Common\Utils\Json::decodeObjects($text, 8);
    return [$rows, $object, $nullAssoc, $shallow];
}
