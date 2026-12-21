<?php

/**
 * Isolated LegacyKeychainLoader Test
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\BC\Crypto;

use OpenEMR\BC\Crypto\Key;
use OpenEMR\BC\Crypto\LegacyKeychainLoader;
use OpenEMR\Encryption\Plaintext;
use OpenEMR\Tests\Fixtures\InMemoryKeyStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @deprecated The SUT is deprecated
 */
final class LegacyKeychainLoaderTest extends TestCase
{
    private string $storageDir;

    protected function setUp(): void
    {
        $this->storageDir = sys_get_temp_dir() . '/openemr-keychain-' . bin2hex(random_bytes(8));
        (new Filesystem())->mkdir($this->storageDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->storageDir);
    }

    public function testLoadsDriveKeyFilesWithLineBreaks(): void
    {
        $filesystemStorage = new InMemoryKeyStorage();
        $databaseStorage = new InMemoryKeyStorage();
        $first = LegacyKeychainLoader::loadWithEngines($filesystemStorage, $databaseStorage, $this->storageDir);
        $ciphertext = $first->getCipher(Key::v7Drive->getId())->encrypt(new Plaintext('patient document'));

        $filesystem = new Filesystem();
        foreach (['sevena', 'sevenb'] as $name) {
            $path = "{$this->storageDir}/{$name}";
            $filesystem->dumpFile($path, chunk_split($filesystem->readFile($path), 16, chr(13) . chr(10)));
        }

        $second = LegacyKeychainLoader::loadWithEngines($filesystemStorage, $databaseStorage, $this->storageDir);
        $decrypted = $second->getCipher(Key::v7Drive->getId())->decrypt($ciphertext);

        self::assertSame('patient document', $decrypted->bytes);
    }
}
