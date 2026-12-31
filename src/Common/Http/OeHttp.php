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
 * extends OeOAuth
 *
 * @package OpenEMR\Common\Http
 *
 * Static methods forwarded via __callStatic to OeHttpRequest:
 * @method static OeHttpRequest usingHeaders(array $headers)
 * @method static OeHttpRequest setOptions(array $options)
 * @method static OeHttpRequest setDebug(string $port = '')
 * @method static OeHttpRequest asJson()
 * @method static OeHttpRequest asFormParams()
 * @method static OeHttpRequest contentType(string $contentType)
 * @method static OeHttpRequest accept(string $header)
 * @method static OeHttpRequest setParams(array $params)
 * @method static OeHttpRequest usingBaseUri(string $baseUri)
 * @method static OeHttpResponse get(string $url, array $queryParams = [])
 * @method static OeHttpResponse getCurlOptions(string $url, array $queryParams = [], array $curlOptions = [])
 * @method static OeHttpResponse post(string $url, array $params = [])
 * @method static OeHttpResponse patch(string $url, array $params = [])
 * @method static OeHttpResponse put(string $url, array $params = [])
 * @method static OeHttpResponse delete(string $url, array $params = [])
 */
class OeHttp extends OeOAuth
{
    /**
     * @param array<mixed> $args
     */
    public static function __callStatic(string $method, array $args)
    {
        return (new OeHttpRequest(static::client()))->{$method}(...$args);
    }

    public static function client(): ClientInterface
    {
        return ServiceContainer::getGuzzle();
    }
}
