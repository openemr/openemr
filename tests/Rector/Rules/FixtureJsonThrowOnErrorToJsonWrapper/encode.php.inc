<?php

namespace OpenEMR\Tests\Rector\Fixture;

function encodeIt(array $data): string
{
    $plain = json_encode($data, JSON_THROW_ON_ERROR);
    $pretty = json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $deep = json_encode($data, JSON_THROW_ON_ERROR, 512);
    return $plain . $pretty . $deep;
}
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function encodeIt(array $data): string
{
    $plain = \OpenEMR\Common\Utils\Json::encode($data);
    $pretty = \OpenEMR\Common\Utils\Json::encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $deep = \OpenEMR\Common\Utils\Json::encode($data);
    return $plain . $pretty . $deep;
}
