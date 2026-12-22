<?php

/**
 * Builds oe-transfer-*.pgp packages: inner zip, sign, encrypt.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

use OpenEMR\Modules\OpenPgp\Crypto\GpgPackageCryptor;
use OpenEMR\Modules\OpenPgp\Crypto\S2kCapability;
use OpenEMR\Modules\OpenPgp\Crypto\S2kMethod;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Key\SigningKeyMaterial;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;

final readonly class TransferPackageBuilder
{
    public function __construct(
        private GpgPackageCryptor $cryptor,
        private OpenPgpModuleSettings $settings,
        private PasswordFallbackPassphraseFactory $passwordFallback,
        private TransferInnerArchive $archive = new TransferInnerArchive(),
        private S2kCapability $s2k = new S2kCapability(),
        private string $gpgBinary = '',
    ) {
    }

    /**
     * Asymmetric export to a verified recipient key.
     *
     * @param list<TransferFile> $files
     *
     * @throws OpenPgpCryptoException
     */
    public function buildForRecipient(
        array $files,
        SigningKeyMaterial $sender,
        TransferRecipient $recipient,
        bool $alsoEncryptToSender = false,
    ): BuiltTransferPackage {
        if (!$recipient->verified) {
            throw new OpenPgpCryptoException(
                'OpenPGP operation failed: recipient key not verified'
            );
        }
        $inner = $this->archive->build($files);
        $manifestJson = TransferManifest::fromFiles($files)->toJson();
        $ciphertext = $this->cryptor->signAndEncryptToRecipients(
            $inner,
            $sender->armoredSecretKey,
            $sender->passphrase,
            [$recipient->armoredPublicKey],
            $alsoEncryptToSender,
            $alsoEncryptToSender ? $sender->armoredPublicKey : null,
        );
        return $this->wrap($ciphertext, $manifestJson, null);
    }

    /**
     * Password-fallback package (requires reviewed passphrase language).
     *
     * @param list<TransferFile> $files
     *
     * @throws OpenPgpCryptoException
     */
    public function buildPasswordProtected(
        array $files,
        SigningKeyMaterial $sender,
        ?string $gpgBinaryForS2k = null,
    ): BuiltTransferPackage {
        $passphrase = $this->passwordFallback->generate();
        $inner = $this->archive->build($files);
        $manifestJson = TransferManifest::fromFiles($files)->toJson();
        $binary = $gpgBinaryForS2k !== null && $gpgBinaryForS2k !== ''
            ? $gpgBinaryForS2k
            : $this->gpgBinary;
        $method = $binary !== ''
            ? $this->s2k->resolve(
                $binary,
                $this->settings->preferSymmetricAeadForGnuPg24Recipients(),
            )
            : S2kMethod::IteratedSaltedMax;
        $ciphertext = $this->cryptor->signAndEncryptSymmetric(
            $inner,
            $sender->armoredSecretKey,
            $sender->passphrase,
            $passphrase,
            $method,
        );
        return $this->wrap($ciphertext, $manifestJson, $passphrase);
    }

    private function wrap(string $ciphertext, string $manifestJson, ?string $passphrase): BuiltTransferPackage
    {
        return new BuiltTransferPackage(
            TransferPackageName::generate(),
            $ciphertext,
            hash('sha3-512', $ciphertext),
            $manifestJson,
            $passphrase,
        );
    }
}
