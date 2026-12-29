<?php

/**
 * This class represents a claim batch file that may have
 * many claims written to it.
 *
 * Though many of the functions are specific to x-12 format,
 * this class also handles the PDF
 *
 * It's job is to manage the state of the filename, location and
 * writing the file to disk. In the case of X-12 it also manages
 * the claim separators and the trailing indicators.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing\BillingProcessor;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Storage\Location;
use OpenEMR\Services\Storage\ManagerInterface;

class BillingClaimBatch
{
    protected $bat_type = ''; // will be edi or hcfa
    protected $bat_sendid = '';
    protected $bat_recvid = '';
    protected $bat_content = '';
    protected int $bat_gscount = 0;
    protected int $bat_stcount = 0;
    protected $bat_time;
    protected $bat_hhmm;
    protected $bat_yymmdd;
    protected $bat_yyyymmdd;
    protected $bat_icn;
    protected string $bat_filename;
    protected $bat_filedir;
    protected $bat_gs06;

    private const EDI_PREFIX = 'edi/';
    private const EDI_TMP_PREFIX = 'edi/tmp/';

    private ?ManagerInterface $storageManager;
    private ?string $exportError = null;
    /** @var (\Closure(array<mixed>, string, string): void)|null */
    private ?\Closure $claimProcessFileUpdater = null;

    /**
     * Array of claims contained in this batch
     *
     * @var array
     */
    protected $claims = [];

    public function __construct(
        protected string $ext = '.txt',
        private readonly array $context = [],
        ?ManagerInterface $storageManager = null
    ) {
        $this->storageManager = $storageManager;
        $this->bat_type = ''; // will be edi or hcfa
        $this->bat_sendid = '';
        $this->bat_recvid = '';
        $this->bat_content = '';
        $this->bat_gscount = 0;
        $this->bat_stcount = 0;
        $this->bat_time = time();
        $this->bat_hhmm = date('Hi', $this->bat_time);
        $this->bat_yymmdd = date('ymd', $this->bat_time);
        $this->bat_yyyymmdd = date('Ymd', $this->bat_time);
        $this->bat_icn = (str_contains($this->context['claims'][0]->action ?? '', 'validate')) ? '000000001' : BillingClaimBatchControlNumber::getIsa13();
        $this->bat_filename = date("Y-m-d-His", $this->bat_time) . "-batch-" . bin2hex(random_bytes(4)) . $this->ext;
        $this->bat_filedir = '';
        $this->bat_gs06 = (str_contains($this->context['claims'][0]->action ?? '', 'validate')) ? '2' : BillingClaimBatchControlNumber::getGs06();
    }

    public function getClaims(): array
    {
        return $this->claims;
    }

    public function setClaims(array $claims): void
    {
        $this->claims = $claims;
    }

    /**
     * @param array $claims
     */
    public function addClaim($claim): void
    {
        $this->claims[] = $claim;
    }

    public function getBatContent(): string
    {
        return $this->bat_content;
    }

    public function setBatContent(string $bat_content): void
    {
        $this->bat_content = $bat_content;
    }

    public function setStorageManager(ManagerInterface $storageManager): void
    {
        $this->storageManager = $storageManager;
    }

    protected function getStorageManager(): ManagerInterface
    {
        return $this->storageManager ??= ServiceContainer::getStorageManager();
    }

    public function getExportError(): ?string
    {
        return $this->exportError;
    }

    /**
     * @param (\Closure(array<mixed>, string, string): void)|null $updater
     */
    public function setClaimProcessFileUpdater(?\Closure $updater): void
    {
        $this->claimProcessFileUpdater = $updater;
    }

    public function getBatFiledir(): string
    {
        return $this->bat_filedir;
    }

    public function setBatFiledir(string $bat_filedir): void
    {
        $this->bat_filedir = $bat_filedir;
    }

    /**
     * The directory, ready to have a batch filename appended. A partner's local
     * directory may be saved with or without its trailing slash.
     */
    public static function directoryPrefix(string $directory): string
    {
        return rtrim($directory, '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    }

    public function getBatIcn(): string
    {
        return $this->bat_icn;
    }

    public function getBatFilename(): string
    {
        return $this->bat_filename;
    }

    public function setBatFilename(string $bat_filename): void
    {
        $this->bat_filename = $bat_filename;
    }

    /**
     * Write the batch file to shared site storage (edi/ under Location::Documents),
     * optionally write an export copy to bat_filedir, and if enabled, queue the
     * file to be sent to remote SFTP servers.
     *
     * Never overwrites or merges an existing batch file.
     */
    public function write_batch_file(bool $queueSftp = true): bool
    {
        $this->exportError = null;
        $filesystem = $this->getStorageManager()->getStorage(Location::Documents);
        $originalFilename = $this->bat_filename;
        $content = $this->getBatContent();

        try {
            $this->bat_filename = $this->ensureUniqueFilename($filesystem, $originalFilename);
            $storagePath = self::EDI_PREFIX . $this->bat_filename;
            $filesystem->write($storagePath, $content);
        } catch (FilesystemException $e) {
            ServiceContainer::getLogger()->error(
                'Failed to write claim batch file to shared storage',
                ['filename' => $this->bat_filename, 'exception' => $e]
            );
            return false;
        }

        if ($this->bat_filename !== $originalFilename && $this->claims !== []) {
            $this->syncClaimProcessFilenames($originalFilename, $this->bat_filename);
        }

        // Optional local directory export copy (e.g. X12 Partner's SFTP Local Directory).
        // Skip if bat_filedir points to the site's documents/edi directory where Location::Documents already wrote it.
        // Failure here does not invalidate the stored batch or block SFTP sending.
        if (is_string($this->bat_filedir) && $this->bat_filedir !== '' && !$this->isSiteEdiDirectoryWithFile($this->bat_filedir, $this->bat_filename)) {
            $this->writeExportCopy($this->bat_filedir, $this->bat_filename, $content);
        }

        // If we are automatically uploading claims to X12 partners, do that here right after we
        // write the 'official' batch file. Paper claims (e.g. HCFA text/PDF) are never queued for SFTP.
        if ($queueSftp && $this->ext !== '.pdf' && OEGlobalsBag::getInstance()->getBoolean('auto_sftp_claims_to_x12_partner')) {
            $unique_x12_partners = $this->extractUniqueX12PartnersFromClaims($this->claims);
            // Queue the batchfile to send to all x-12 partners
            foreach ($unique_x12_partners as $x12_partner_id) {
                X12RemoteTracker::create([
                    'x12_partner_id' => $x12_partner_id,
                    'x12_filename' => $this->bat_filename,
                    'status' => X12RemoteTracker::STATUS_WAITING,
                    'claims' => json_encode($this->claims)
                ]);
            }
        }

        return true;
    }

    /**
     * Write a temporary preview file (e.g. CMS-1500 PDF preview) to shared site
     * storage under edi/tmp/ so any app server can serve and delete it.
     */
    public function writeTempPreview(string $content): bool
    {
        $filesystem = $this->getStorageManager()->getStorage(Location::Documents);
        try {
            $this->bat_filename = $this->ensureUniqueFilenameInPrefix($filesystem, self::EDI_TMP_PREFIX, $this->bat_filename);
            $filesystem->write(self::EDI_TMP_PREFIX . $this->bat_filename, $content);
            return true;
        } catch (FilesystemException $e) {
            ServiceContainer::getLogger()->error(
                'Failed to write temporary claim preview to shared storage',
                ['filename' => $this->bat_filename, 'exception' => $e]
            );
            return false;
        }
    }

    private function syncClaimProcessFilenames(string $oldFilename, string $newFilename): void
    {
        if ($this->claimProcessFileUpdater !== null) {
            ($this->claimProcessFileUpdater)($this->claims, $oldFilename, $newFilename);
            return;
        }

        foreach ($this->claims as $claim) {
            if ($claim instanceof BillingClaim) {
                QueryUtils::sqlStatementThrowException(
                    'UPDATE `billing` SET `process_file` = ? WHERE `pid` = ? AND `encounter` = ? AND `process_file` = ?',
                    [$newFilename, $claim->getPid(), $claim->getEncounter(), $oldFilename]
                );
            }
        }
    }

    private function isSiteEdiDirectoryWithFile(string $directory, string $filename): bool
    {
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir === '') {
            return false;
        }
        $siteEdiDir = rtrim($siteDir, '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'documents' . DIRECTORY_SEPARATOR . 'edi';
        $normalizedDir = rtrim($directory, '/' . DIRECTORY_SEPARATOR);
        $realDir = realpath($normalizedDir);
        $realSiteEdi = realpath($siteEdiDir);
        $matches = $realDir !== false && $realSiteEdi !== false
            ? $realDir === $realSiteEdi
            : $normalizedDir === $siteEdiDir;

        return $matches && is_file(self::directoryPrefix($directory) . $filename);
    }

    private function ensureUniqueFilename(FilesystemOperator $filesystem, string $filename): string
    {
        return $this->ensureUniqueFilenameInPrefix($filesystem, self::EDI_PREFIX, $filename);
    }

    private function ensureUniqueFilenameInPrefix(FilesystemOperator $filesystem, string $prefix, string $filename): string
    {
        if (!$filesystem->fileExists($prefix . $filename)) {
            return $filename;
        }

        $dotPos = strrpos($filename, '.');
        $stem = $dotPos !== false ? substr($filename, 0, $dotPos) : $filename;
        $ext = $dotPos !== false ? substr($filename, $dotPos) : '';

        do {
            $candidate = $stem . '-' . bin2hex(random_bytes(4)) . $ext;
        } while ($filesystem->fileExists($prefix . $candidate));

        return $candidate;
    }

    private function writeExportCopy(string $directory, string $filename, string $content): void
    {
        $exportPath = self::directoryPrefix($directory) . $filename;
        $fh = @fopen($exportPath, 'xb');
        if ($fh === false) {
            $this->exportError = "Could not write export copy to local directory: `$exportPath`";
            ServiceContainer::getLogger()->warning(
                'Failed to write optional claim batch export copy',
                ['path' => $exportPath]
            );
            return;
        }

        $failed = false;
        try {
            $written = fwrite($fh, $content);
            if ($written === false || $written < strlen($content)) {
                $failed = true;
                $this->exportError = "Could not write export copy to local directory: `$exportPath`";
                ServiceContainer::getLogger()->warning(
                    'Incomplete write for optional claim batch export copy',
                    ['path' => $exportPath]
                );
            }
        } finally {
            fclose($fh);
            if ($failed) {
                @unlink($exportPath);
            }
        }
    }

    protected function extractUniqueX12PartnersFromClaims($claims): array
    {
        $unique_x12_partners = [];
        foreach ($claims as $claim) {
            if (!in_array($claim->getPartner(), $unique_x12_partners)) {
                $unique_x12_partners[] = $claim->getPartner();
            }
        }
        return $unique_x12_partners;
    }

    public function append_claim(&$segs, $hcfa_txt = false)
    {
        if ($hcfa_txt) {
            $this->bat_content .= $segs;
            return;
        }

        foreach ($segs as $seg) {
            if (!$seg) {
                continue;
            }
            $elems = explode('*', (string) $seg);
            if ($elems[0] == 'ISA') {
                if (!$this->bat_content) {
                    $this->bat_content = substr((string) $seg, 0, 70) . "$this->bat_yymmdd*$this->bat_hhmm*" . $elems[11] .
                        "*" . $elems[12] . "*" . $this->bat_icn . "*" . $elems[14] . "*" . $elems[15] . "*:~";
                    // remove the tilde from the isa count check
                    $isa_length = strlen($this->bat_content) - 1;
                    if ($isa_length !== 105) {
                        die("Error:<br />\n ISA must be 105 characters in length; " . "found $isa_length instead");
                    }
                }
                continue;
            } elseif (!$this->bat_content) {
                die("Error:<br />\nInput must begin with 'ISA'; " . "found '" . text($elems[0]) . "' instead");
            }

            if ($elems[0] == 'GS') {
                if ($this->bat_gscount == 0) {
                    ++$this->bat_gscount;
                    // We increment the ICN to use as the batch counter.
                    // We lose the zero padding to 9 digits but that's okay.
                    $this->bat_content .= "GS*HC*" . $elems[2] . "*" . $elems[3] . "*" .
                        $this->bat_yyyymmdd . "*" . $this->bat_hhmm . "*" . $this->bat_gs06 . "*" .
                        "X" . "*" . $elems[8] . "~";
                }
                continue;
            }
            if ($elems[0] == 'ST') {
                ++$this->bat_stcount;
                $bat_st_02 = sprintf("%04d", $this->bat_stcount);
                $this->bat_content .= "ST*837*" . $bat_st_02;
                if (!empty($elems[3])) {
                    $this->bat_content .= "*" . $elems[3];
                }

                $this->bat_content .= "~";
                continue;
            }

            if ($elems[0] == 'BHT') {
                // needle is set in OpenEMR\Billing\X125010837P
                $this->bat_content .= substr_replace($seg, '*' . "1" . '*', strpos((string) $seg, '*0123*'), 6);
                $this->bat_content .= "~";
                continue;
            }

            if ($elems[0] == 'SE') {
                $this->bat_content .= sprintf("SE*%d*%04d~", $elems[1], $this->bat_stcount);
                continue;
            }

            if ($elems[0] == 'GE' || $elems[0] == 'IEA') {
                continue;
            }

            $this->bat_content .= $seg . '~';
        }
    }

    public function append_claim_close()
    {
        if ($this->bat_gscount) {
            $this->bat_content .= "GE" . "*" . $this->bat_stcount . "*" . $this->bat_gs06 . "~";
        }

        $this->bat_content .= "IEA" . "*" . $this->bat_gscount . "*" . $this->bat_icn . "~";
    }
}
