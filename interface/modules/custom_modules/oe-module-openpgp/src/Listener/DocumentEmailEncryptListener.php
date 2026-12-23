<?php

/**
 * Encrypts (or blocks) ordinary document email when OpenPGP email settings are on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Listener;

use Composer\Pcre\Preg;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Events\PatientDocuments\PatientDocumentBeforeEmailEvent;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Key\SiteSigningKeyProviderInterface;
use OpenEMR\Modules\OpenPgp\Key\VerifiedRecipientResolverInterface;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
use OpenEMR\Modules\OpenPgp\Transfer\BuiltTransferPackage;
use OpenEMR\Modules\OpenPgp\Transfer\TransferAuditRecord;
use OpenEMR\Modules\OpenPgp\Transfer\TransferAuditRepositoryInterface;
use OpenEMR\Modules\OpenPgp\Transfer\TransferFile;
use OpenEMR\Modules\OpenPgp\Transfer\TransferPackageBuilder;
use Psr\Log\LoggerInterface;

final readonly class DocumentEmailEncryptListener
{
    /**
     * @param \Closure(): int $currentUserId
     * @param \Closure(int|string): int $patientIdForDocument
     */
    public function __construct(
        private OpenPgpModuleSettings $settings,
        private VerifiedRecipientResolverInterface $recipients,
        private SiteSigningKeyProviderInterface $siteKeys,
        private TransferPackageBuilder $builder,
        private TransferAuditRepositoryInterface $audit,
        private LoggerInterface $logger,
        private \Closure $currentUserId,
        private \Closure $patientIdForDocument,
    ) {
    }

    public function __invoke(PatientDocumentBeforeEmailEvent $event): void
    {
        $encrypt = $this->settings->isEmailEncryptEnabled();
        $block = $this->settings->isBlockPlainEmailEnabled();
        if (!$encrypt && !$block) {
            return;
        }

        try {
            $recipient = $this->recipients->findVerifiedByEmail($event->getRecipientEmail());
        } catch (SqlQueryException $e) {
            $this->logger->error('OpenPGP recipient key lookup failed', ['exception' => $e]);
            $event->cancel(
                'Cannot send document email: verified OpenPGP recipient key could not be looked up.'
            );
            return;
        }
        if ($recipient === null) {
            if ($block) {
                $event->cancel(
                    'Unencrypted document email is blocked: the recipient has no verified OpenPGP key.'
                );
                return;
            }
            // $encrypt is true here: both flags off already returned above.
            $event->addWarning(
                'Document emailed without OpenPGP encryption: recipient has no verified key.'
            );
            return;
        }

        if (!$encrypt) {
            return;
        }

        try {
            $sender = $this->siteKeys->getSiteKey();
        } catch (OpenPgpCryptoException | CryptoGenException $e) {
            $this->logger->error('OpenPGP site key lookup failed', ['exception' => $e]);
            if ($block) {
                $event->cancel('Cannot encrypt document email: site OpenPGP signing key could not be loaded.');
            } else {
                $event->addWarning(
                    'Document emailed without OpenPGP encryption: site signing key could not be loaded.'
                );
            }
            return;
        }
        if ($sender === null) {
            if ($block) {
                $event->cancel('Cannot encrypt document email: site OpenPGP signing key is not configured.');
            } else {
                $event->addWarning(
                    'Document emailed without OpenPGP encryption: site signing key is not configured.'
                );
            }
            return;
        }

        $docId = $event->getDocumentId();
        $safeName = 'document-' . Preg::replace('/[^A-Za-z0-9._-]/', '_', (string) $docId) . '.bin';
        $origName = $event->getAttachmentFilename();
        if ($origName !== '' && !str_contains($origName, '..') && !str_contains($origName, '/')) {
            $safeName = $origName;
        }

        try {
            $built = $this->builder->buildForRecipient(
                [new TransferFile('docs/' . $safeName, $event->getAttachmentContents())],
                $sender,
                $recipient,
            );
        } catch (OpenPgpCryptoException | CryptoGenException $e) {
            $this->logger->error('OpenPGP document email encryption failed', ['exception' => $e]);
            if ($block) {
                $event->cancel('Document email encryption failed; send was blocked.');
            } else {
                $event->addWarning('Document email encryption failed; sent without encryption.');
            }
            return;
        }

        $event->replaceAttachment(
            $built->ciphertext,
            $built->filename,
            'application/pgp-encrypted',
        );
        $this->recordAudit($built, $recipient->fingerprint, $event->getDocumentId());
    }

    private function recordAudit(
        BuiltTransferPackage $built,
        string $recipientFingerprint,
        int|string $documentId,
    ): void {
        $userId = ($this->currentUserId)();
        $pid = ($this->patientIdForDocument)($documentId);
        if ($userId <= 0) {
            return;
        }
        try {
            $this->audit->record(new TransferAuditRecord(
                'export',
                'email',
                max(0, $pid),
                $recipientFingerprint,
                $built->packageSha3_512,
                $built->manifestJson,
                $userId,
            ));
        } catch (\Throwable $e) {
            if (!($e instanceof \ErrorException)) {
                $this->logger->error('OpenPGP transfer audit write failed', ['exception' => $e]);
                return;
            }
            throw $e;
        }
    }
}
