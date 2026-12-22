<?php

/**
 * Encrypts module sensitive notes to the author card key and the escrow key.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Notes;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Key\KeyRegistryInterface;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;

final class SensitiveNoteService
{
    public function __construct(
        private readonly OpenPgpModuleSettings $settings,
        private readonly KeyRegistryInterface $registry,
        private readonly NoteEncryptorInterface $encryptor,
        private readonly SensitiveNoteStoreInterface $store,
    ) {
    }

    public function create(int $pid, int $authorUserId, string $plaintext, string $authorFingerprint): SensitiveNote
    {
        if (!$this->settings->canEnableSensitiveNotes()) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: escrow key required');
        }
        if (!$this->settings->isSensitiveNotesEnabled()) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: sensitive notes disabled');
        }
        $escrowFp = $this->settings->getEscrowKeyFingerprint();
        $escrow = $this->registry->findByFingerprint($escrowFp);
        $author = $this->registry->findByFingerprint($authorFingerprint);
        if ($escrow === null) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: escrow key missing from registry');
        }
        if ($author === null) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: author key missing from registry');
        }
        $cipher = $this->encryptor->encryptTo($plaintext, [
            $author->armoredPublicKey,
            $escrow->armoredPublicKey,
        ]);
        return $this->store->insert($pid, $authorUserId, $cipher);
    }

    /**
     * @return list<SensitiveNote>
     */
    public function listForPatient(int $pid): array
    {
        return $this->store->forPatient($pid);
    }
}
