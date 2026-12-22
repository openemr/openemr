<?php

/**
 * Temporary GNUPGHOME helper for isolated gpg invocations.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Crypto;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use Symfony\Component\Filesystem\Filesystem;

final readonly class GpgHome
{
    private function __construct(
        public string $path,
    ) {
    }

    public static function createTemporary(): self
    {
        $fs = new Filesystem();
        $dir = sys_get_temp_dir() . '/openpgp-' . bin2hex(random_bytes(8));
        $fs->mkdir($dir, 0700);
        return new self($dir);
    }

    public function destroy(): void
    {
        (new Filesystem())->remove($this->path);
    }

    /**
     * @param list<string> $command
     * @return array{0: int, 1: string, 2: string}
     */
    public function run(string $gpgBinary, array $command, string $stdin = ''): array
    {
        $process = new \Symfony\Component\Process\Process(
            [$gpgBinary, ...$command],
            null,
            [
                'GNUPGHOME' => $this->path,
                'LC_ALL' => 'C',
            ],
            $stdin,
            60,
        );
        try {
            $process->run();
        } catch (\Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'gpg process');
        }
        return [$process->getExitCode() ?? 1, $process->getOutput(), $process->getErrorOutput()];
    }
}
