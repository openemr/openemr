<?php

/**
 * Guzzle middleware that records each request and the options it was sent with.
 *
 * Guzzle's own Middleware::history() types its container too loosely for a
 * typed test property.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;

final class RequestRecorder
{
    /** @var list<array{request: RequestInterface, options: array<mixed>}> */
    public array $sent = [];

    /**
     * @param callable(RequestInterface, array<mixed>): PromiseInterface $next
     * @return callable(RequestInterface, array<mixed>): PromiseInterface
     */
    public function __invoke(callable $next): callable
    {
        return function (RequestInterface $request, array $options) use ($next): PromiseInterface {
            $this->sent[] = ['request' => $request, 'options' => $options];
            return $next($request, $options);
        };
    }
}
