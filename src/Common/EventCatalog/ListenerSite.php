<?php

/**
 * A listener registration: an addListener() call or a getSubscribedEvents() key
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\EventCatalog;

final readonly class ListenerSite
{
    /**
     * @param EventNameRef $name the event the listener is registered for
     */
    public function __construct(
        public CodeSite $site,
        public EventNameRef $name,
    ) {
    }
}
