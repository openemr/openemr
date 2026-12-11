<?php

/**
 * Collects the inbox pages behind the main screen's Services menu
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Messaging;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Core shows the Pending Faxes and Pending SMS entries only for the inboxes a
 * listener supplies, so a disabled or missing messaging module leaves no link.
 * The menu also hides while its pending counts are zero, and only the Fax/SMS
 * module reports counts so far (#15912), so another module's inbox stays hidden.
 */
final class ServiceInboxEvent extends Event
{
    public const EVENT_NAME = 'messaging.service_inbox';

    private ?string $faxInboxUrl = null;
    private ?string $smsInboxUrl = null;

    /** @param string $url Absolute path, including the web root, of the page listing pending faxes. */
    public function setFaxInboxUrl(string $url): void
    {
        $this->faxInboxUrl = $url;
    }

    /** @param string $url Absolute path, including the web root, of the page listing pending SMS messages. */
    public function setSmsInboxUrl(string $url): void
    {
        $this->smsInboxUrl = $url;
    }

    public function getFaxInboxUrl(): ?string
    {
        return $this->faxInboxUrl;
    }

    public function getSmsInboxUrl(): ?string
    {
        return $this->smsInboxUrl;
    }
}
