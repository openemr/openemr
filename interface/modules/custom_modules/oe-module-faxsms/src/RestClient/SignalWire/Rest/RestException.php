<?php

/**
 * Thrown when a SignalWire REST request fails (transport error or non-2xx).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\RestClient\SignalWire\Rest;

/**
 * Thrown when a SignalWire REST request fails (transport error or non-2xx).
 */
class RestException extends \Exception
{
    public function __construct(string $message, private readonly int $statusCode = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}
