<?php

/**
 * Zip archive of manifest.json + payload files (unsigned cleartext inner package).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use ZipArchive;

final class TransferInnerArchive
{
    public const MAX_ENTRIES = 100;
    public const MAX_ENTRY_BYTES = 25_000_000;
    public const MAX_TOTAL_BYTES = 50_000_000;

    /**
     * @param list<TransferFile> $files
     */
    public function build(array $files): string
    {
        $manifest = TransferManifest::fromFiles($files);
        $manifestJson = $manifest->toJson();
        $this->assertWithinLimits($files, $manifestJson);
        $dir = $this->privateTempDir();
        $zipPath = $dir . '/package.zip';
        $zip = new ZipArchive();
        $opened = false;
        try {
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: open archive');
            }
            $opened = true;
            $zip->addFromString('manifest.json', $manifestJson);
            foreach ($files as $file) {
                $zip->addFromString($file->path, $file->contents);
            }
            $this->closeZip($zip, $opened);
            $opened = false;
            @chmod($zipPath, 0600);
            $bytes = file_get_contents($zipPath);
            if ($bytes === false || $bytes === '') {
                throw new OpenPgpCryptoException('OpenPGP operation failed: read archive');
            }
            return $bytes;
        } finally {
            if ($opened) {
                $this->closeZip($zip, true);
            }
            $this->removeTempDir($dir);
        }
    }

    /**
     * @return array{manifest: TransferManifest, files: array<string, string>}
     */
    public function parse(string $zipBytes): array
    {
        if (strlen($zipBytes) > self::MAX_TOTAL_BYTES) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: archive too large');
        }
        $dir = $this->privateTempDir();
        $zipPath = $dir . '/package.zip';
        $zip = new ZipArchive();
        $opened = false;
        try {
            if (file_put_contents($zipPath, $zipBytes) === false) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: write archive');
            }
            @chmod($zipPath, 0600);
            if ($zip->open($zipPath) !== true) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: open archive');
            }
            $opened = true;
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: archive entry limit');
            }
            $manifestJson = $zip->getFromName('manifest.json');
            if ($manifestJson === false) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: missing manifest');
            }
            $manifest = TransferManifest::fromJson($manifestJson);
            $files = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name) || $name === '' || $name === 'manifest.json' || str_ends_with($name, '/')) {
                    continue;
                }
                $stat = $zip->statIndex($i);
                $size = is_array($stat) ? $stat['size'] : 0;
                if ($size > self::MAX_ENTRY_BYTES) {
                    throw new OpenPgpCryptoException('OpenPGP operation failed: archive entry too large');
                }
                $total += $size;
                if ($total > self::MAX_TOTAL_BYTES) {
                    throw new OpenPgpCryptoException('OpenPGP operation failed: archive too large');
                }
                $contents = $zip->getFromIndex($i);
                if ($contents === false) {
                    throw new OpenPgpCryptoException('OpenPGP operation failed: read archive entry');
                }
                $files[$name] = $contents;
            }
            return ['manifest' => $manifest, 'files' => $files];
        } finally {
            $this->closeZip($zip, $opened);
            $this->removeTempDir($dir);
        }
    }

    /**
     * @param list<TransferFile> $files
     */
    private function assertWithinLimits(array $files, string $manifestJson): void
    {
        $entries = 1 + count($files);
        if ($entries > self::MAX_ENTRIES) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: archive entry limit');
        }
        $manifestBytes = strlen($manifestJson);
        if ($manifestBytes > self::MAX_ENTRY_BYTES) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: archive entry too large');
        }
        $total = $manifestBytes;
        foreach ($files as $file) {
            $size = strlen($file->contents);
            if ($size > self::MAX_ENTRY_BYTES) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: archive entry too large');
            }
            $total += $size;
            if ($total > self::MAX_TOTAL_BYTES) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: archive too large');
            }
        }
    }

    private function closeZip(ZipArchive $zip, bool $opened): void
    {
        if (!$opened) {
            return;
        }
        $zip->close();
    }

    private function privateTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/oe-xfer-' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700) && !is_dir($dir)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: temp archive');
        }
        @chmod($dir, 0700);
        return $dir;
    }

    private function removeTempDir(string $dir): void
    {
        $zipPath = $dir . '/package.zip';
        if (is_file($zipPath)) {
            @unlink($zipPath);
        }
        if (is_dir($dir)) {
            @rmdir($dir);
        }
    }
}
