<?php

/**
 * PatientRetrieveOffsiteDocument
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2024 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\PatientDocuments;

use Document;
use Symfony\Contracts\EventDispatcher\Event;

class PatientRetrieveOffsiteDocument extends Event
{
    const REMOTE_DOCUMENT_LOCATION = 'remote.document.retrieve.location';
    private ?string $offsiteUrl = null;
    public function __construct(private readonly string $url, private readonly ?Document $document = null)
    {
    }

    /**
     * Returns the OpenEMR document class that represents this document in the file system
     */
    public function getOpenEMRDocument(): ?Document
    {
        return $this->document;
    }

    public function getOpenEMRDocumentUrl(): string
    {
        return $this->url;
    }

    public function setOffsiteUrl(string $offsiteUrl): void
    {
        $this->offsiteUrl = $offsiteUrl;
    }

    public function getOffsiteUrl(): ?string
    {
        return $this->offsiteUrl;
    }
}
