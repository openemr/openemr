<?php

/**
 * What the eye exam says about a visit's fax, and the PDF it attaches.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Documents\Document;
use PHPMailer\PHPMailer\PHPMailer;

final class VisitFax
{
    /** form_taskman.METHOD when the PDF was made but the fax server email failed. */
    private const NOT_SENT = 'not sent';

    /**
     * @param mixed $task a form_taskman row
     */
    public static function markNotSent(mixed $task): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE form_taskman SET METHOD = ? WHERE ID = ?',
            [self::NOT_SENT, is_array($task) ? $task['ID'] ?? null : null],
        );
    }

    /**
     * @param array<mixed> $task a form_taskman row
     */
    public static function wasNotSent(array $task): bool
    {
        return ($task['METHOD'] ?? null) === self::NOT_SENT;
    }

    /**
     * Plain text for the title of the link to the fax's PDF.
     *
     * @param array<mixed> $task a form_taskman row
     */
    public static function linkTitle(array $task): string
    {
        if (self::wasNotSent($task)) {
            return xl('This report was not faxed. Click to view the PDF.');
        }
        $date = $task['COMPLETED_DATE'] ?? null;

        return xl('View the Summary Report sent via Fax Server on') . ' ' . (is_string($date) ? $date : '');
    }

    /**
     * Attach the PDF this task made. It is read through its document record: the
     * file is stored under another name and may be encrypted.
     *
     * @param mixed $task a form_taskman row, with DOC_ID set
     */
    public static function attachDocument(PHPMailer $mail, mixed $task): bool
    {
        $id = self::documentId($task);
        try {
            $attached = $id !== null && self::attachPdf($mail, (new Document($id))->get_data(), 'Fax_' . $id . '.pdf');
        } catch (\RuntimeException $e) {
            // The stored file is missing, unreadable or can't be decrypted.
            ServiceContainer::getLogger()->error('Eye form fax: stored PDF cannot be read', ['document_id' => $id, 'exception' => $e]);
            return false;
        }
        if (!$attached) {
            ServiceContainer::getLogger()->error('Eye form fax: no PDF to attach', ['document_id' => $id]);
        }

        return $attached;
    }

    /**
     * What the form tells the user after a fax that didn't go out.
     *
     * @param mixed $task a form_taskman row
     */
    public static function notSentMessage(mixed $task): string
    {
        return self::documentId($task) === null
            ? xl('The PDF could not be saved, and it was not faxed.')
            : xl('The PDF was saved in the patient documents, but it was not faxed.');
    }

    /**
     * The task's document, or null if storing it failed.
     *
     * @param mixed $task a form_taskman row
     */
    public static function documentId(mixed $task): ?int
    {
        $id = filter_var(is_array($task) ? $task['DOC_ID'] ?? null : null, FILTER_VALIDATE_INT);

        return is_int($id) && $id > 0 ? $id : null;
    }

    /**
     * Attach the stored PDF. False if there is nothing to attach, as a fax
     * without its report must not go out.
     */
    public static function attachPdf(PHPMailer $mail, mixed $pdf, string $fileName): bool
    {
        return is_string($pdf)
            && $pdf !== ''
            && $mail->addStringAttachment($pdf, $fileName, PHPMailer::ENCODING_BASE64, 'application/pdf');
    }
}
