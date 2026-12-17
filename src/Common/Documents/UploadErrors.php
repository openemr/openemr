<?php

/**
 * Collects the error messages of one document upload request, one line per problem.
 *
 * A request can carry several files. Each file adds its own lines, so the user sees every problem and not only the
 * one of the last file.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Documents;

final class UploadErrors
{
    private string $text = '';

    /** @var \Closure(literal-string): string */
    private readonly \Closure $translate;

    /**
     * @param (\Closure(literal-string): string)|null $translate translation function; defaults to xl() when it exists
     */
    public function __construct(?\Closure $translate = null)
    {
        $this->translate = $translate ?? (function_exists('xl') ? xl(...) : static fn(string $s): string => $s);
    }

    /** Text of a value that comes from the request ($_FILES), where PHP does not guarantee a type. */
    private static function scalarText(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** Add one message. A missing trailing newline is added so the next message starts on its own line. */
    public function add(string $message): void
    {
        if ($message === '') {
            return;
        }
        $this->text .= $message;
        if (!str_ends_with($message, "\n")) {
            $this->text .= "\n";
        }
    }

    /** PHP reported an upload error, or the file has no name or no content. */
    public function uploadFailed(mixed $errorNumber, mixed $displayName, bool $zeroSize): void
    {
        $t = $this->translate;
        $this->add($t('Error number') . ': ' . self::scalarText($errorNumber) . ' ' . $t('occurred while uploading file named') . ': ' . self::scalarText($displayName));
        if ($zeroSize) {
            $this->add($t('The system does not permit uploading files of with size 0.'));
        }
    }

    /** The secure upload setting does not allow the content type of this file. */
    public function contentTypeNotPermitted(string|false $contentType, string $fileName): void
    {
        if ($contentType === false) {
            // the type could not be read at all: say that instead of printing an empty type
            $this->mimeTypeNotFound($fileName);
            return;
        }
        $t = $this->translate;
        $this->add($t('The system does not permit uploading files with MIME content type') . ' - ' . $contentType . ' (' . $fileName . ').');
    }

    /** No MIME type could be found for this file, so it was not stored. */
    public function mimeTypeNotFound(string $fileName): void
    {
        $t = $this->translate;
        $this->add($t('Unable to discover mimetype, so did not upload') . ' ' . $fileName . '.');
    }

    /** The pass phrase did not decrypt this file, so nothing was stored (an empty document would look like a success). */
    public function decryptionFailed(string $fileName): void
    {
        $t = $this->translate;
        $this->add($t('Unable to decrypt the file, so did not upload') . ' ' . $fileName . '. ' . $t('Check the pass phrase.'));
    }

    /** The folder of DICOM images could not be zipped, so there is nothing to upload. */
    public function dicomZipFailed(): void
    {
        $t = $this->translate;
        $this->add($t('The folder of DICOM images could not be zipped, so nothing was uploaded.'));
    }

    /** A message returned by createDocument() or by the site's documentUploadPostProcess() plugin; anything but text is ignored. */
    public function addIfText(mixed $message): void
    {
        if (is_string($message)) {
            $this->add($message);
        }
    }

    public function text(): string
    {
        return $this->text;
    }
}
