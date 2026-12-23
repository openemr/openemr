<?php

/**
 * Archive a manually uploaded remittance after the parser accepts the whole file.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

enum ManualEraArchive
{
    case Incomplete;
    case InvalidName;
    case NewUpload;
    case PreviouslyUploaded;
    case PreviouslyProcessed;

    public static function store(?string $parseResult, string $upload, string $documents, string $name): self
    {
        if ($parseResult !== '') {
            return self::Incomplete;
        }
        $eraDir = $documents . '/era';
        $archive = EraFilenameValidator::resolveWithinDirectory($eraDir, $name, '.edi');
        $report = EraFilenameValidator::resolveWithinDirectory($eraDir, $name, '.html');
        if ($archive === null || $report === null) {
            return self::InvalidName;
        }
        $result = self::NewUpload;
        if (is_file($archive)) {
            $result = is_file($report) ? self::PreviouslyProcessed : self::PreviouslyUploaded;
        }
        rename($upload, $archive);
        $history = EraFilenameValidator::resolveWithinDirectory($documents . '/edi/history/f835', $name, '.835');
        if ($history !== null) {
            copy($archive, $history);
        }
        return $result;
    }
}
