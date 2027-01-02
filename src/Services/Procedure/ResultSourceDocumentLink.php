<?php

/**
 * Link to the source document of an order result, shown beside the result's
 * value on the Order Results page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    doctorman <72957035+doctorman@users.noreply.github.com>
 * @copyright Copyright (c) 2026 doctorman <72957035+doctorman@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Procedure;

use Document;
use OpenEMR\Core\OEGlobalsBag;

final class ResultSourceDocumentLink
{
    /**
     * HTML link to the document that is attached to a procedure result, or an
     * empty string when there is nothing to show (no id, a deleted document, or
     * a document whose file is missing). The link has Bootstrap's d-print-none
     * class, so a browser print shows the value without it.
     */
    public static function html(mixed $documentId): string
    {
        $id = is_numeric($documentId) ? (int) $documentId : 0;
        if ($id <= 0) {
            return '';
        }

        $document = new Document($id);
        if (!$document->get_id() || $document->is_deleted() || $document->get_url_file() === '') {
            return '';
        }

        $name = $document->get_name();
        $label = is_string($name) && $name !== '' ? $name : xl('Source document');
        $patientId = $document->get_foreign_id();

        return " <a class='d-print-none' href='" . attr(OEGlobalsBag::getInstance()->getWebRoot()) .
            "/controller.php?document&retrieve&patient_id=" . attr_url(is_numeric($patientId) ? (string) $patientId : '') .
            "&document_id=" . attr_url((string) $id) . "' onclick='top.restoreSession()'>" .
            text($label) . "</a>";
    }
}
