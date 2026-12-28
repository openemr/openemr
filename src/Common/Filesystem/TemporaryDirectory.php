<?php

/**
 * A temporary directory that belongs to one request
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Filesystem;

use OpenEMR\BC\ServiceContainer;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

final readonly class TemporaryDirectory
{
    private function __construct(
        public string $path,
        private Filesystem $filesystem,
    ) {
    }

    /**
     * Makes a directory with a random name that only the current system user can open.
     *
     * PHP removes it when the request ends. A shutdown function does this, because `finally` blocks and
     * destructors don't run after every `exit`, timeout or dropped connection.
     *
     * @param string $prefix start of the directory name, to say what made it
     *
     * @throws IOException if the directory cannot be made
     */
    public static function create(string $prefix, Filesystem $filesystem = new Filesystem()): self
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(16));
        $directory = new self($path, $filesystem);
        register_shutdown_function($directory->removeAtShutdown(...));
        $filesystem->mkdir($path, 0700);

        return $directory;
    }

    /**
     * Makes a subdirectory and returns its path.
     *
     * @throws IOException if the subdirectory cannot be made
     */
    public function makeSubdirectory(string $name): string
    {
        $path = $this->path . DIRECTORY_SEPARATOR . $name;
        $this->filesystem->mkdir($path, 0700);

        return $path;
    }

    /**
     * Removes a subdirectory and everything in it, when its files are no longer needed.
     *
     * @throws IOException if something in the subdirectory cannot be removed
     */
    public function removeSubdirectory(string $name): void
    {
        $this->filesystem->remove($this->path . DIRECTORY_SEPARATOR . $name);
    }

    /**
     * Removes the directory and everything in it. A long-running process calls this instead of waiting for shutdown.
     *
     * @throws IOException if something in the directory cannot be removed
     */
    public function remove(): void
    {
        $this->filesystem->remove($this->path);
    }

    private function removeAtShutdown(): void
    {
        try {
            $this->remove();
        } catch (IOException $e) {
            ServiceContainer::getLogger()->error(
                'Could not remove a temporary directory, which may hold patient data',
                ['path' => $this->path, 'exception' => $e]
            );
        }
    }
}
