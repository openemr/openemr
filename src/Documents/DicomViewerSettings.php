<?php

/**
 * Reads and saves the DICOM viewer settings kept with a document.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Documents;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\LenientBase64;

final class DicomViewerSettings
{
    /**
     * Save the settings, unless the document holds a C-CDA validation report.
     *
     * Both are kept in document_data. The settings are base64, and a report is a JSON object or
     * array, so the first character tells them apart. The UPDATE itself checks it, because an import
     * can save its report after the caller has checked the document and before this runs.
     *
     * @return bool whether the document now holds these settings
     */
    public static function save(int $documentId, string $settings): bool
    {
        $encoded = base64_encode($settings);
        $sql = <<<'SQL'
            UPDATE documents SET document_data = ?
            WHERE id = ? AND LEFT(COALESCE(document_data, ''), 1) NOT IN ('{', '[')
            SQL;
        QueryUtils::sqlStatementThrowException($sql, [$encoded, $documentId]);

        return self::stored($documentId) === $encoded;
    }

    /**
     * Read the settings. They are empty when none are saved, or when the document holds a validation
     * report instead, which an import saves before it marks the document as imported.
     */
    public static function fetch(int $documentId): string
    {
        $stored = self::stored($documentId);
        return str_starts_with($stored, '{') || str_starts_with($stored, '[') ? '' : LenientBase64::decode($stored);
    }

    private static function stored(int $documentId): string
    {
        $stored = QueryUtils::fetchSingleValue(
            'SELECT document_data FROM documents WHERE id = ?',
            'document_data',
            [$documentId],
        );
        return is_string($stored) ? $stored : '';
    }
}
