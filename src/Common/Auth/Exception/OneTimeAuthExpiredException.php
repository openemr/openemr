<?php

/**
 * Thrown when a one-time authentication token has expired
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2023 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Exception;

class OneTimeAuthExpiredException extends OneTimeAuthException
{
    public function __construct(string $message = "", $pid = null, int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $pid, $code, $previous);
    }
}
