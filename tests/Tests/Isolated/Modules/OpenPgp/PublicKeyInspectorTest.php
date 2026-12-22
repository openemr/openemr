<?php

/**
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

    use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
    use OpenEMR\Modules\OpenPgp\Key\PublicKeyInspector;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;

    #[Group('isolated')]
    final class PublicKeyInspectorTest extends TestCase
    {
        public function testReadsFingerprintFromArmoredPublicKey(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $key = TestKeyFactory::generate($gpg);
            $fp = (new PublicKeyInspector($gpg))->fingerprintFromArmored($key['public']);
            $this->assertSame($key['fingerprint'], $fp);
        }

        public function testRejectsArmoredSecretKeyMaterial(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $key = TestKeyFactory::generate($gpg);
            $this->expectException(OpenPgpCryptoException::class);
            (new PublicKeyInspector($gpg))->fingerprintFromArmored($key['secret']);
        }
    }
}
