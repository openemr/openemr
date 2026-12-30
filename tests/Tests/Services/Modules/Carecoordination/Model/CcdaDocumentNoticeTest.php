<?php

/**
 * A saved C-CDA's document is told to listeners after its ccda row commits, not inside the save.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\Carecoordination\Model;

use Carecoordination\Model\EncounterccdadispatchTable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\PatientDocuments\PatientDocumentCreatedEvent;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CcdaDocumentNoticeTest extends TestCase
{
    private const PATIENT = 990073;

    /** @var \ArrayObject<int, array{inTransaction: bool, ccdaId: mixed}> */
    private \ArrayObject $heard;

    private \Closure $listener;

    private ?int $ccdaId = null;

    /** Listens for patient.document.created on the kernel's dispatcher, keeping what each listener saw. */
    protected function setUp(): void
    {
        $this->heard = new \ArrayObject();
        $heard = $this->heard;
        $this->listener = static function (PatientDocumentCreatedEvent $event) use ($heard): void {
            $heard->append([
                'inTransaction' => QueryUtils::isInTransaction(),
                'ccdaId' => QueryUtils::fetchSingleValue(
                    "SELECT foreign_reference_id FROM documents WHERE id = ? AND foreign_reference_table = 'ccda'",
                    'foreign_reference_id',
                    [$event->getDocumentId()]
                ),
            ]);
        };
        OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()
            ->addListener(PatientDocumentCreatedEvent::EVENT_NAME, $this->listener);
    }

    /** Removes the listener, and the C-CDA with its document, category link and file. */
    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()
            ->removeListener(PatientDocumentCreatedEvent::EVENT_NAME, $this->listener);
        if ($this->ccdaId === null) {
            return;
        }
        $url = QueryUtils::fetchSingleValue("SELECT url FROM documents WHERE foreign_reference_table = 'ccda' AND foreign_reference_id = ?", 'url', [$this->ccdaId]);
        if (is_string($url) && is_file(substr($url, strlen('file://')))) {
            unlink(substr($url, strlen('file://')));
        }
        QueryUtils::sqlStatementThrowException(
            "DELETE c FROM categories_to_documents c JOIN documents d ON d.id = c.document_id WHERE d.foreign_reference_table = 'ccda' AND d.foreign_reference_id = ?",
            [$this->ccdaId]
        );
        QueryUtils::sqlStatementThrowException("DELETE FROM documents WHERE foreign_reference_table = 'ccda' AND foreign_reference_id = ?", [$this->ccdaId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM ccda WHERE id = ?', [$this->ccdaId]);
    }

    /**
     * The listener hears of the document once, outside any transaction, and already linked to its
     * ccda row, which is only written later in the same save.
     */
    #[Test]
    public function theDocumentIsToldAfterItsCcdaRowCommits(): void
    {
        $saved = (new EncounterccdadispatchTable())->logCCDA(self::PATIENT, null, base64_encode('<ClinicalDocument/>'), date('Y-m-d H:i:s'), 0, 1, 'ccd');
        $ccdaId = $saved->getId();
        self::assertIsInt($ccdaId);
        $this->ccdaId = $ccdaId;

        self::assertCount(1, $this->heard);
        $heard = $this->heard[0] ?? null;
        self::assertNotNull($heard);
        self::assertFalse($heard['inTransaction'], 'told after the commit');
        self::assertEquals($ccdaId, $heard['ccdaId'], 'the document is already linked to its ccda row');
    }
}
