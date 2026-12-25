<?php

/**
 * Pure helper for Document filesystem storage path assembly.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Documents;

use OpenEMR\Common\Utils\ValidationUtils;

final class DocumentStoragePath
{
    /**
     * @return array{relativePath: string, depth: int, patientId: int|string}
     */
    public static function calculate(
        string $higherLevelPath,
        int|string $patientId,
        int $pathDepth,
        int $randomSubdir,
    ): array {
        $higherLevelPath = preg_replace("/[^A-Za-z0-9\/]/", "_", $higherLevelPath);
        $validPatientId = ValidationUtils::validateInt($patientId, min: 1);

        if ($higherLevelPath !== '' && $validPatientId !== false) {
            $relativePath = $higherLevelPath . '/';
        } elseif ($higherLevelPath !== '') {
            $relativePath = $higherLevelPath . '/' . $randomSubdir . '/';
            ++$pathDepth;
        } elseif ($validPatientId === false) {
            $relativePath = $patientId . '/' . $randomSubdir . '/';
            $pathDepth = 2;
            $patientId = 0;
        } else {
            $relativePath = $patientId . '/';
            $pathDepth = 1;
        }

        return [
            'relativePath' => $relativePath,
            'depth' => $pathDepth,
            'patientId' => $patientId,
        ];
    }
}
