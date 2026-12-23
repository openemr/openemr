<?php

/**
 * NFD-typed passphrases must decrypt after the module NFC-normalizes input.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/OpenPgpTestAutoload.php';
}

namespace OpenEMR\Tests\Isolated\Modules\OpenPgp {

    use Normalizer;
    use OpenEMR\Modules\OpenPgp\Crypto\S2kCapability;
    use OpenEMR\Modules\OpenPgp\Crypto\SymmetricEncryptor;
    use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseEncoding;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;

    #[Group('isolated')]
    final class PassphraseNfcDecryptTest extends TestCase
    {
        public function testNfdTypedPassphraseDecryptsViaModule(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();

            // Norwegian å as precomposed (NFC) vs a + combining ring (NFD).
            $nfcWord = 'blåbær';
            $nfcPass = PassphraseEncoding::nfc($nfcWord . '-hest-batteri-stift');
            $nfdPass = Normalizer::normalize($nfcPass, Normalizer::FORM_D);
            self::assertIsString($nfdPass);
            $this->assertNotSame($nfcPass, $nfdPass, 'fixture must differ between NFC and NFD');
            $this->assertSame($nfcPass, PassphraseEncoding::nfc($nfdPass));

            $plaintext = "openemr-openpgp-nfc\n";
            $cap = new S2kCapability();
            $enc = new SymmetricEncryptor($gpg, $cap);
            $ciphertext = $enc->encrypt($plaintext, $nfcPass, $cap->defaultMethod());

            $recovered = $enc->decrypt($ciphertext, $nfdPass);
            $this->assertSame($plaintext, $recovered);
        }
    }
}
