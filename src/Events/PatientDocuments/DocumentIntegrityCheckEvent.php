<?php

/**
 * Fired after C_Document::validate_action_process() compares document hashes.
 * Listeners may append status messages (for example OpenPGP verification).
 *
 * With no listeners attached, the integrity-check UI is unchanged.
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

final class DocumentIntegrityCheckEvent extends Event
{
    public const EVENT_NAME = 'patient.document.integrity_check';

    /**
     * @param list<string> $extraMessages
     */
    public function __construct(
        private readonly int|string $documentId,
        private readonly int|string|null $pid,
        private readonly string $storedHash,
        private readonly string $currentHash,
        private readonly bool $hashMatches,
        private readonly string $messages,
        private array $extraMessages = [],
    ) {
    }

    public function getDocumentId(): int|string
    {
        return $this->documentId;
    }

    public function getPid(): int|string|null
    {
        return $this->pid;
    }

    public function getStoredHash(): string
    {
        return $this->storedHash;
    }

    public function getCurrentHash(): string
    {
        return $this->currentHash;
    }

    public function hashMatches(): bool
    {
        return $this->hashMatches;
    }

    public function getMessages(): string
    {
        $parts = [$this->messages, ...$this->extraMessages];
        return implode(' | ', array_values(array_filter(
            $parts,
            static fn (string $part): bool => $part !== '',
        )));
    }

    public function appendMessage(string $message): void
    {
        if ($message === '') {
            return;
        }
        $this->extraMessages[] = $message;
    }

    /**
     * @return list<string>
     */
    public function getExtraMessages(): array
    {
        return $this->extraMessages;
    }
}
