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

    use OpenEMR\Modules\OpenPgp\Crypto\GpgHome;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;

    #[Group('isolated')]
    final class GpgHomeTest extends TestCase
    {
        public function testDestroyStopsAgentForTemporaryHome(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $home = GpgHome::createTemporary();
            $path = $home->path;
            try {
                [$code, , $err] = $home->run($gpg, [
                    '--batch',
                    '--passphrase-fd', '0',
                    '--pinentry-mode', 'loopback',
                    '--quick-generate-key',
                    'gpghome-destroy@example.invalid',
                    'default',
                    'default',
                    '0',
                ], "test-pass-phrase\n");
                $this->assertSame(0, $code, $err);
                $this->assertTrue($this->agentIsRunningFor($path));
            } finally {
                $home->destroy();
            }

            $this->assertDirectoryDoesNotExist($path);
            $this->assertFalse($this->agentIsRunningFor($path));
        }

        private function agentIsRunningFor(string $homePath): bool
        {
            $cmdlines = glob('/proc/[0-9]*/cmdline');
            if ($cmdlines === false) {
                $this->markTestSkipped('process list is not available');
            }
            foreach ($cmdlines as $file) {
                $cmdline = file_get_contents($file);
                if (!is_string($cmdline) || $cmdline === '') {
                    continue;
                }
                if (str_contains($cmdline, 'gpg-agent') && str_contains($cmdline, $homePath)) {
                    return true;
                }
            }
            return false;
        }
    }
}
