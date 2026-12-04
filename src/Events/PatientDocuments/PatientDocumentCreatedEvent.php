<?php

/**
 * Fired after a patient document has been persisted so listeners can act on
 * the new document ID (for example attaching an OpenPGP signature).
 *
 * With no listeners attached, document storage behaviour is unchanged.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\PatientDocuments;

use Symfony\Contracts\EventDispatcher\Event;

final class PatientDocumentCreatedEvent extends Event
{
    public const EVENT_NAME = 'patient.document.created';

    /**
     * @param callable(): string $plaintextProvider Returns the plaintext document bytes
     */
    public function __construct(
        private readonly int|string $documentId,
        private readonly string $uuid,
        private readonly int|string $pid,
        private readonly string $mimetype,
        private readonly string $hash,
        private $plaintextProvider,
    ) {
    }

    public function getDocumentId(): int|string
    {
        return $this->documentId;
    }

    /**
     * UUID in canonical string form (xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx).
     */
    public function getUuid(): string
    {
        return $this->uuid;
    }

    public function getPid(): int|string
    {
        return $this->pid;
    }

    public function getMimetype(): string
    {
        return $this->mimetype;
    }

    public function getHash(): string
    {
        return $this->hash;
    }

    /**
     * Plaintext document bytes (the same data that was hashed).
     */
    public function getPlaintext(): string
    {
        /** @var callable(): string $provider */
        $provider = $this->plaintextProvider;
        return $provider();
    }
}
