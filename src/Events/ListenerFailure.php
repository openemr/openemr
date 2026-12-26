<?php

/**
 * A listener that failed while FailOpenEventDispatch told it about work that already succeeded.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events;

use OpenEMR\Common\Crypto\CryptoGenException;

final readonly class ListenerFailure
{
    /**
     * @param string $listener the listener, as Class::method, a class, or "closure"
     */
    public function __construct(
        public string $listener,
        public \RuntimeException|CryptoGenException $exception,
    ) {
    }
}
