<?php

/**
 * Lets a fax module supply the viewer for faxes attached to messages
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
 * The message inbox posts the supplied fields plus `docid` to the viewer URL
 * and shows the `base64` and `mime` members of the JSON reply. With no viewer
 * set, core shows the attachment's title without a link.
 */
final class FaxAttachmentViewEvent extends Event
{
    public const EVENT_NAME = 'messages.fax_attachment.view';

    private ?string $viewerUrl = null;

    /** @var array<string, string> */
    private array $viewerFields = [];

    /**
     * @param string $url Absolute path, including the web root, that accepts the POST.
     * @param array<string, string> $fields Sent with every request, such as a CSRF token.
     */
    public function setViewer(string $url, array $fields): void
    {
        $this->viewerUrl = $url;
        $this->viewerFields = $fields;
    }

    public function getViewerUrl(): ?string
    {
        return $this->viewerUrl;
    }

    /** @return array<string, string> */
    public function getViewerFields(): array
    {
        return $this->viewerFields;
    }
}
