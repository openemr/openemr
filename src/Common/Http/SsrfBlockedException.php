<?php

/**
 * SsrfSafeHttpClient throws this when it refuses to send a request.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Http;

use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;

final class SsrfBlockedException extends \RuntimeException implements RequestExceptionInterface
{
    public function __construct(
        public readonly SsrfBlockReason $reason,
        private readonly RequestInterface $request,
    ) {
        parent::__construct('Outbound request blocked: ' . $reason->value);
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
