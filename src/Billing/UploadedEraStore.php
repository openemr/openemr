<?php

/**
 * Keeps an ERA (X12 835) uploaded on the EOB Posting page for posting.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use League\Flysystem\Config;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Visibility;
use Psr\Log\LoggerInterface;

/**
 * The posting screens read documents/era/<name>.edi, and EDI History reads a
 * copy once a site has its f835 folder. Give this only an ERA that parsed
 * without error: whatever it stores is offered for posting.
 */
final readonly class UploadedEraStore
{
    private const HISTORY = 'edi/history/f835';

    /**
     * @param FilesystemOperator $documents the site's documents storage
     */
    public function __construct(
        private FilesystemOperator $documents,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Writes over an earlier upload of the same name, and says so in the message.
     *
     * @param string $eraName the GS date, ISA control number and payer id from the file, untrusted
     */
    public function store(string $eraName, string $contents): UploadedEraOutcome
    {
        $name = EraFilenameValidator::sanitize($eraName);
        if ($name === null) {
            return new UploadedEraOutcome(false, xl('Invalid ERA file name.') . ' ');
        }

        $path = "era/$name.edi";
        // Rename a finished file into place, so a failed write can't damage an earlier upload
        // and posting never reads half a file.
        $staged = $path . '.' . bin2hex(random_bytes(8)) . '.part';
        $message = '';
        try {
            $message = $this->earlierUpload($name);
            $this->documents->write($staged, $contents, [Config::OPTION_VISIBILITY => Visibility::PRIVATE]);
            $this->documents->move($staged, $path);
        } catch (FilesystemException $e) {
            $this->logger->error('Failed to save an uploaded ERA', ['exception' => $e]);
            $this->discard($staged);
            return new UploadedEraOutcome(false, $message . xl('Unable to save the ERA file.') . ' ');
        }

        try {
            if ($this->documents->directoryExists(self::HISTORY)) {
                $this->documents->copy($path, self::HISTORY . "/$name.835");
            }
        } catch (FilesystemException $e) {
            $this->logger->error('Failed to copy an uploaded ERA to EDI History', ['exception' => $e]);
            $message .= xl('Unable to copy the ERA file to EDI history.') . ' ';
        }
        return new UploadedEraOutcome(true, $message);
    }

    private function discard(string $staged): void
    {
        try {
            $this->documents->delete($staged);
        } catch (FilesystemException $e) {
            $this->logger->warning('Failed to remove a partly saved ERA', ['exception' => $e]);
        }
    }

    /**
     * @throws FilesystemException when the storage cannot be read
     */
    private function earlierUpload(string $name): string
    {
        if (!$this->documents->fileExists("era/$name.edi")) {
            return '';
        }
        // Posting an ERA leaves its report beside it as <name>.html.
        $warning = $this->documents->fileExists("era/$name.html")
            ? xl('Warning: Set %s was already uploaded and processed.')
            : xl('Warning: Set %s was already uploaded but not yet processed.');
        return sprintf($warning, $name) . ' ';
    }
}
