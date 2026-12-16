<?php

/**
 * Recognise a ZIP archive of DICOM images and give its entries the .dcm extension the viewer needs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Zip;

use ZipArchive;

final class DicomZip
{
    /**
     * Entries that are not images and do not decide whether an archive is DICOM: folders, the
     * __MACOSX/ resource forks and dot files (".DS_Store", "._1.dcm") that macOS adds when it zips a folder.
     */
    public static function isIgnoredEntry(string $name): bool
    {
        if (str_ends_with($name, '/')) {
            return true;
        }
        if (preg_match('#(^|/)__MACOSX/#', $name) === 1) {
            return true;
        }
        return str_starts_with(basename($name), '.');
    }

    /**
     * True when every entry other than the ignored ones is a DICOM file (the "DICM" marker at offset 128),
     * and there is at least one. Entries whose name does not end in lowercase .dcm are renamed in place (keeping their folder): a .DCM
     * suffix is lowercased, any other name gets .dcm appended, so the viewer accepts them. False is also returned
     * when an entry cannot be read or renamed.
     */
    public static function normalizeIfDicom(ZipArchive $zip): bool
    {
        $images = 0;
        $renames = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                return false;
            }
            $name = $stat['name'];
            if (self::isIgnoredEntry($name)) {
                continue;
            }
            $stream = $zip->getStreamIndex($i);
            if ($stream === false) {
                return false;
            }
            $head = fread($stream, 256);
            fclose($stream);
            // The marker is fixed at offset 128. One non-DICOM file makes the archive not a DICOM archive.
            if ($head === false || substr($head, 128, 4) !== 'DICM') {
                return false;
            }
            $images++;
            if (!str_ends_with($name, '.dcm')) {
                // Only a .DCM suffix (any case) is replaced. Anything else gets .dcm appended to the whole name,
                // so UID-named files such as "1.2.840.1.5" and "1.2.840.1.6" stay distinct.
                $base = preg_match('/\.dcm\z/i', $name) === 1 ? substr($name, 0, -4) : $name;
                $renames[$i] = $base . '.dcm';
            }
        }
        if ($images === 0) {
            return false;
        }
        foreach ($renames as $index => $newName) {
            if (!$zip->renameIndex($index, $newName)) {
                // Drop the renames already made, so closing the archive leaves it as uploaded.
                $zip->unchangeAll();
                return false;
            }
        }
        return true;
    }
}
