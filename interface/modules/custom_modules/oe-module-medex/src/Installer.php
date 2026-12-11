<?php

/**
 * MedEx Onboarding - install the full MedEx module once onboarding is complete.
 *
 * MedEx releases the package only to a practice that has accepted its agreements and activated a
 * subscription (or an authorized demo). Every package is checked twice before anything is written:
 * its SHA-256 must match the manifest, and the manifest must carry a valid Ed25519 signature from
 * MedEx's release key (public half below). The package then replaces this onboarding module in place.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\MedExOnboarding;

final readonly class Installer
{
    /** MedEx release signing key (Ed25519, public). */
    public const RELEASE_PUBLIC_KEY = 'o/7l4obO7zSg2eiyyyDKgK9KhqvpRTVTk+JgCpRTfoI=';

    public function __construct(
        private Client $client,
        private string $moduleDir
    ) {
    }

    /**
     * @return array{ok:bool,error:string,version:string}
     */
    public function install(Credentials $credentials, string $openemrVersion): array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached') || !class_exists(\ZipArchive::class)) {
            return $this->fail('This server needs the PHP sodium and zip extensions to install MedEx.');
        }
        $fields = $credentials->authFields() + ['openemr_version' => $openemrVersion, 'php_version' => PHP_VERSION];

        $manifest = $this->client->post('entitled_manifest', $fields);
        if (($manifest['success'] ?? false) !== true) {
            $err = $manifest['error'] ?? 'MedEx did not release the module.';
            return $this->fail(is_string($err) ? $err : 'MedEx did not release the module.');
        }
        $sha256 = is_string($manifest['sha256'] ?? null) ? strtolower($manifest['sha256']) : '';
        $version = is_string($manifest['version'] ?? null) ? $manifest['version'] : '';
        $filename = is_string($manifest['package_filename'] ?? null) ? $manifest['package_filename'] : '';
        $signatureDecoded = base64_decode(is_string($manifest['signature'] ?? null) ? $manifest['signature'] : '', true);
        $publicKeyDecoded = base64_decode(self::RELEASE_PUBLIC_KEY, true);
        $signed = $sha256 . '|' . $version . '|' . $filename;
        $signature = $signatureDecoded ?: '';
        $publicKey = $publicKeyDecoded ?: '';
        if (
            $signature === ''
            || $publicKey === ''
            || !preg_match('/^[0-9a-f]{64}$/', $sha256)
            || !sodium_crypto_sign_verify_detached($signature, $signed, $publicKey)
        ) {
            return $this->fail('The MedEx release signature did not verify. Nothing was installed.');
        }

        $zipPath = tempnam(sys_get_temp_dir(), 'medex_');
        $extractDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'medex_' . bin2hex(random_bytes(6));
        if ($zipPath === false || !mkdir($extractDir, 0700, true)) {
            return $this->fail('Could not create temporary files.');
        }
        try {
            $download = $this->client->download('entitled_download', $fields, $zipPath);
            if (!$download['ok']) {
                return $this->fail($download['error']);
            }
            if (!hash_equals($sha256, strtolower((string) hash_file('sha256', $zipPath)))) {
                return $this->fail('The downloaded package did not match the signed checksum. Nothing was installed.');
            }
            $zip = new \ZipArchive();
            if ($zip->open($zipPath) !== true) {
                return $this->fail('The downloaded package could not be opened.');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                // Refuse any entry that could land outside the extraction folder.
                if ($name === '' || str_starts_with($name, '/') || str_contains($name, '\\') || preg_match('#(^|/)\.\.(/|$)#', $name)) {
                    $zip->close();
                    return $this->fail('The package contains an unsafe path. Nothing was installed.');
                }
            }
            if (!$zip->extractTo($extractDir)) {
                $zip->close();
                return $this->fail('The downloaded package could not be extracted. Nothing was installed.');
            }
            $zip->close();

            $source = $this->packageRoot($extractDir);
            if ($source === null) {
                return $this->fail('The package is not a MedEx module. Nothing was installed.');
            }
            try {
                $this->installStaged($source);
            } catch (\RuntimeException $e) {
                // Details go to the log, not the screen (file paths, permissions).
                \OpenEMR\BC\ServiceContainer::getLogger()->error('MedEx onboarding: install copy failed', ['exception' => $e]);
                return $this->fail('The MedEx package was verified but could not be written to this server. Check that the web server can write to the module folder, then try again.');
            }
            return ['ok' => true, 'error' => '', 'version' => $version];
        } finally {
            @unlink($zipPath);
            $this->removeTree($extractDir);
        }
    }

    /** The folder holding openemr.bootstrap.php: the extraction root or its single subfolder. */
    private function packageRoot(string $dir): ?string
    {
        if (is_file($dir . '/openemr.bootstrap.php')) {
            return $dir;
        }
        $entries = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
        if (count($entries) === 1 && is_file($dir . '/' . $entries[0] . '/openemr.bootstrap.php')) {
            return $dir . '/' . $entries[0];
        }
        return null;
    }

    /**
     * Install the verified package by swapping directories: copy to a staging
     * sibling first, then rename the live module aside and the staging dir
     * into its place, so a failed copy never leaves a half-replaced module.
     * Falls back to a direct copy when the parent folder is not writable
     * enough for the swap (the live folder itself is).
     */
    private function installStaged(string $source): void
    {
        $parent = dirname($this->moduleDir);
        $suffix = str_replace('.', '', uniqid('', true));
        $staging = $parent . '/.oe-module-medex-staging-' . $suffix;
        $backup = $parent . '/.oe-module-medex-backup-' . $suffix;
        try {
            $this->copyTree($source, $staging);
        } catch (\RuntimeException) {
            $this->removeTree($staging);
            $this->copyTree($source, $this->moduleDir);
            return;
        }
        if (!rename($this->moduleDir, $backup)) {
            $this->removeTree($staging);
            $this->copyTree($source, $this->moduleDir);
            return;
        }
        if (!rename($staging, $this->moduleDir)) {
            rename($backup, $this->moduleDir);
            $this->removeTree($staging);
            $this->copyTree($source, $this->moduleDir);
            return;
        }
        $this->removeTree($backup);
    }

    private function copyTree(string $src, string $dst): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $target = $dst . DIRECTORY_SEPARATOR . $items->getSubPathname();
            if ($item->isDir()) {
                if (!is_dir($target) && !mkdir($target, 0755, true)) {
                    throw new \RuntimeException('Could not create a module folder.');
                }
                continue;
            }
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0755, true);
            }
            if (!copy($item->getPathname(), $target)) {
                throw new \RuntimeException('Could not write a module file.');
            }
            chmod($target, 0644);
        }
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    /** @return array{ok:false,error:string,version:string} */
    private function fail(string $error): array
    {
        return ['ok' => false, 'error' => $error, 'version' => ''];
    }
}
