<?php

/**
 * Resolves and reads claim batch files from shared site storage, falling back
 * to partner local directories, legacy documents/edi, or temporary storage.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aashna <aashna.v01@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\BillingProcessor;

use Composer\Pcre\Preg;
use League\Flysystem\FilesystemException;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Storage\Location;
use OpenEMR\Services\Storage\ManagerInterface;

class ClaimFileLocator
{
    private const TEMP_BATCH_PATTERN = '/^\d{4}-\d{2}-\d{2}-\d{6}-batch(?:-[a-zA-Z0-9_-]+)?\.(pdf|txt)$/';

    public function __construct(
        private readonly ?ManagerInterface $storageManager = null,
    ) {
    }

    /**
     * Read a claim batch file's contents and optionally delete temporary previews.
     *
     * @return array{contents: string, contentType: string}|null
     */
    public function read(string $filename, string $location = '', mixed $partnerId = null, bool $deleteTemp = false): ?array
    {
        $filesystem = ($this->storageManager ?? ServiceContainer::getStorageManager())->getStorage(Location::Documents);
        $storagePath = null;
        $localPath = null;
        $isTemporary = false;

        if ($location === 'tmp') {
            // Only serve temporary filenames matching BillingClaimBatch's pattern so a
            // billing user cannot pull unrelated tmp artifacts by basename.
            if (Preg::isMatch(self::TEMP_BATCH_PATTERN, $filename)) {
                $tmpStoragePath = 'edi/tmp/' . $filename;
                try {
                    if ($filesystem->fileExists($tmpStoragePath)) {
                        $storagePath = $tmpStoragePath;
                        $isTemporary = true;
                    }
                } catch (FilesystemException) {
                    // Fall through to local tmp fallback
                }

                if ($storagePath === null) {
                    $tmpDir = rtrim(OEGlobalsBag::getInstance()->getString('temporary_files_dir'), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                    if (is_file($tmpDir . $filename)) {
                        $localPath = $tmpDir . $filename;
                        $isTemporary = true;
                    }
                }
            }
        } else {
            // Read shared storage first, then fall back to partner folder and local documents/edi
            $ediStoragePath = 'edi/' . $filename;
            try {
                if ($filesystem->fileExists($ediStoragePath)) {
                    $storagePath = $ediStoragePath;
                }
            } catch (FilesystemException) {
                // Fall through to local filesystem fallbacks
            }

            if ($storagePath === null && $partnerId !== null && $partnerId !== '') {
                $row = QueryUtils::querySingleRow(
                    'SELECT `id`, `x12_sftp_local_dir` FROM `x12_partners` WHERE `id` = ? LIMIT 1',
                    [$partnerId]
                );
                if (is_array($row)) {
                    $partnerDir = $row['x12_sftp_local_dir'] ?? null;
                    $claimFileDir = is_string($partnerDir) && $partnerDir !== '' ? BillingClaimBatch::directoryPrefix($partnerDir) : '';
                    if ($claimFileDir !== '' && is_file($claimFileDir . $filename)) {
                        $localPath = $claimFileDir . $filename;
                    }
                }
            }

            if ($storagePath === null && $localPath === null) {
                $ediLocalPath = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR') . '/documents/edi/' . $filename;
                if (is_file($ediLocalPath)) {
                    $localPath = $ediLocalPath;
                }
            }
        }

        $contents = null;
        if ($storagePath !== null) {
            try {
                $contents = $filesystem->read($storagePath);
            } catch (FilesystemException) {
                $contents = null;
            }
        } elseif ($localPath !== null) {
            $read = file_get_contents($localPath);
            $contents = $read === false ? null : $read;
        }

        if ($contents === null) {
            return null;
        }

        if ($isTemporary && $deleteTemp) {
            if ($storagePath !== null) {
                try {
                    $filesystem->delete($storagePath);
                } catch (FilesystemException) {
                    // Best effort cleanup of temporary preview
                }
            } elseif ($localPath !== null) {
                @unlink($localPath);
            }
        }

        $contentType = str_ends_with(strtolower($filename), '.pdf') ? 'application/pdf' : 'text/plain';

        return [
            'contents' => $contents,
            'contentType' => $contentType,
        ];
    }
}
