<?php

/**
 * Fired after a patient document has been persisted so listeners can act on
 * the new document ID (for example attaching an OpenPGP signature).
 *
 * With no listeners attached, document storage behaviour is unchanged.
 *
 * Not dispatched when createDocument() stores the file only via
 * PatientDocumentStoreOffsite remote storage (that path returns before
 * persist). Not dispatched for non-patient documents (foreign_id 0) or when
 * persist did not yield a positive document id.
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

    /** @var \Closure(): string */
    private readonly \Closure $plaintextProvider;

    /**
     * @param callable(): string $plaintextProvider Returns the plaintext document bytes
     */
    public function __construct(
        private readonly int $documentId,
        private readonly string $uuid,
        private readonly int|string $pid,
        private readonly string $mimetype,
        private readonly string $hash,
        callable $plaintextProvider,
    ) {
        $this->plaintextProvider = $plaintextProvider instanceof \Closure
            ? $plaintextProvider
            : \Closure::fromCallable($plaintextProvider);
    }

    public function getDocumentId(): int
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
        $plaintext = ($this->plaintextProvider)();
        if (!is_string($plaintext)) {
            throw new \TypeError('Plaintext provider must return a string');
        }
        return $plaintext;
    }
}
