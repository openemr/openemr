<?php

/**
 * Saves a lab requisition to the patient's documents and links it to its order.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Documents\UploadedDocumentStore;

final readonly class RequisitionFiling
{
    public function __construct(private UploadedDocumentStore $store = new UploadedDocumentStore())
    {
    }

    /**
     * @throws RequisitionException when the requisition was not saved, or was saved without its link to the order
     */
    public function file(int|string $patientId, int|string $orderId, string $fileName, string $pdf): void
    {
        try {
            $documentId = $this->store->store((string) $patientId, self::categoryId(), $fileName, 'application/pdf', $pdf);
            if ($documentId !== null) {
                QueryUtils::sqlStatementThrowException(
                    'UPDATE documents SET documentationOf = ?, list_id = ? WHERE id = ?',
                    [date('y-m-d-H:i:s'), $orderId, $documentId]
                );
            }
        } catch (\Throwable $e) {
            throw new RequisitionException('Could not save the requisition with its order', previous: $e);
        }
        // A listener may have sent the document to remote storage, which leaves nothing here to link.
        if ($this->store->hasFailure()) {
            throw new RequisitionException('Could not save the requisition document');
        }
    }

    /**
     * Zero when the site has neither category: the document then has no category, and the order still links to it.
     */
    private static function categoryId(): int
    {
        foreach (['LabCorp', 'Lab Report'] as $name) {
            $id = QueryUtils::fetchSingleValue('SELECT id FROM categories WHERE name LIKE ?', 'id', [$name]);
            if (is_numeric($id)) {
                return (int) $id;
            }
        }
        return 0;
    }
}
