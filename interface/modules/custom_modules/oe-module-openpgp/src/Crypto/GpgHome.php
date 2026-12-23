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
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Symfony\Component\Process\Process;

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
        $this->stopDaemons();
        (new Filesystem())->remove($this->path);
    }

    /**
     * @param list<string> $command
     * @return array{0: int, 1: string, 2: string}
     */
    public function run(string $gpgBinary, array $command, string $stdin = ''): array
    {
        $process = new Process(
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

    /**
     * gpg starts a long-lived agent for each GNUPGHOME. Removing the directory
     * without stopping that agent leaves a daemon whose home is already gone.
     */
    private function stopDaemons(): void
    {
        $gpgconf = $this->findGpgconf();
        if ($gpgconf === null) {
            return;
        }
        foreach (['gpg-agent', 'dirmngr'] as $component) {
            $process = new Process(
                [$gpgconf, '--kill', $component],
                null,
                [
                    'GNUPGHOME' => $this->path,
                    'LC_ALL' => 'C',
                ],
                null,
                10,
            );
            try {
                $process->run();
            } catch (ProcessExceptionInterface) {
                // The directory is removed even if the daemon is already gone.
            }
        }
    }

    private function findGpgconf(): ?string
    {
        foreach (['/usr/bin/gpgconf', '/usr/local/bin/gpgconf', '/bin/gpgconf'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }
        $pathEnv = getenv('PATH');
        if (!is_string($pathEnv) || $pathEnv === '') {
            return null;
        }
        foreach (explode(PATH_SEPARATOR, $pathEnv) as $dir) {
            if ($dir === '') {
                continue;
            }
            $candidate = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'gpgconf';
            if (is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }
}
