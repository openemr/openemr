<?php

/**
 * Http Rest and OAuth 2 Clients
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018-2019 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Http;

use GuzzleHttp\ClientInterface;
use OpenEMR\BC\ServiceContainer;

/**
 * Class oeHttp
 * extends oeOAuth
 *
 * @package OpenEMR\Common\Http
 *
 * Static methods forwarded via __callStatic to oeHttpRequest:
 * @method static oeHttpRequest usingHeaders(array $headers)
 * @method static oeHttpRequest setOptions(array $options)
 * @method static oeHttpRequest setDebug(string $port = '')
 * @method static oeHttpRequest asJson()
 * @method static oeHttpRequest asFormParams()
 * @method static oeHttpRequest contentType(string $contentType)
 * @method static oeHttpRequest accept(string $header)
 * @method static oeHttpRequest setParams(array $params)
 * @method static oeHttpRequest usingBaseUri(string $baseUri)
 * @method static oeHttpResponse get(string $url, array $queryParams = [])
 * @method static oeHttpResponse getCurlOptions(string $url, array $queryParams = [], array $curlOptions = [])
 * @method static oeHttpResponse post(string $url, array $params = [])
 * @method static oeHttpResponse patch(string $url, array $params = [])
 * @method static oeHttpResponse put(string $url, array $params = [])
 * @method static oeHttpResponse delete(string $url, array $params = [])
 */
class oeHttp extends oeOAuth
{
    /**
     * @param array<mixed> $args
     */
    public static function __callStatic(string $method, array $args)
    {
        return (new oeHttpRequest(static::client()))->{$method}(...$args);
    }

    public static function client(): ClientInterface
    {
        return ServiceContainer::getGuzzle();
    }
}
