<?php

/**
 * Takes one uploaded document that has no patient yet into the import review queue.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Cda;

use Doctrine\DBAL\Exception as DBALException;
use Document;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class UnassignedDocumentImport
{
    /**
     * @param string $categoryName the category a staged document moves to
     * @param string $auditEvent the audit log event for a staged document
     * @param \Closure(int): (\Closure(): void) $read parses the document and returns the step that stages it
     */
    public function __construct(
        private string $categoryName,
        private string $auditEvent,
        private \Closure $read,
        private SessionInterface $session,
        private EventAuditLogger $auditLogger,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Stage the document a request names.
     *
     * @param mixed $formToken the request's form token, unparsed
     * @param mixed $requestedId the request's document id, unparsed
     * @return ?string why the document was refused, or null when it was staged
     */
    public function import(mixed $formToken, mixed $requestedId): ?string
    {
        if (!is_string($formToken) || !CsrfUtils::verifyCsrfToken($formToken, $this->session)) {
            return 'form token invalid';
        }

        $documentId = self::parseId($requestedId);
        if ($documentId === null) {
            return 'document_id missing or invalid';
        }

        return $this->importDocument($documentId);
    }

    /**
     * Stage a document that the server chose. For an id from a request, use import().
     *
     * @return ?string why the document was refused, or null when it was staged
     */
    public function importDocument(int $documentId): ?string
    {
        $refusal = $this->refusal($documentId);
        if ($refusal !== null) {
            return $refusal;
        }

        $categoryIds = QueryUtils::fetchTableColumn(
            'SELECT category_id FROM categories_to_documents WHERE document_id = ? ORDER BY category_id',
            'category_id',
            [$documentId]
        );
        // Reading a stored document commits any open transaction, so do it before opening one.
        $stage = ($this->read)($documentId);
        // A document that can't be staged or moved keeps its category and stays out of the queue.
        $refusal = QueryUtils::inTransaction(function () use ($stage, $documentId, $categoryIds): ?string {
            // Someone may have deleted, moved or assigned the document since the first check. Lock it,
            // then check again. The locks come first so that the check reads the latest saved rows.
            QueryUtils::fetchRecords('SELECT id FROM documents WHERE id = ? FOR UPDATE', [$documentId]);
            $lockedCategoryIds = QueryUtils::fetchTableColumn(
                'SELECT category_id FROM categories_to_documents WHERE document_id = ? ORDER BY category_id FOR UPDATE',
                'category_id',
                [$documentId]
            );
            $categories = QueryUtils::fetchRecords(
                'SELECT id, aco_spec FROM categories WHERE name = ? LOCK IN SHARE MODE',
                [$this->categoryName]
            );
            $categoryId = self::parseId($categories[0]['id'] ?? null);
            $refusal = $this->refusal($documentId);
            if ($refusal !== null) {
                return $refusal;
            }
            if ($lockedCategoryIds !== $categoryIds) {
                return 'document moved to another category during the import';
            }
            if ($categoryId === null) {
                return "$this->categoryName category missing";
            }
            if (!AclMain::aclCheckAcoSpec($categories[0]['aco_spec'] ?? null)) {
                return "no access to the $this->categoryName category";
            }
            $stage();
            QueryUtils::sqlStatementThrowException(
                'UPDATE categories_to_documents SET category_id = ? WHERE document_id = ?',
                [$categoryId, $documentId]
            );
            return null;
        });
        if ($refusal !== null) {
            return $refusal;
        }

        $this->auditCommitted("doc_id=$documentId");

        return null;
    }

    /** @return ?string why the document can't be staged as it is now, or null when it can */
    private function refusal(int $documentId): ?string
    {
        $document = new Document($documentId);
        // The constructor keeps the id it was given even when there is no such row.
        if (in_array($document->get_url(), [null, ''], true) || $document->is_deleted()) {
            return 'document not found';
        }
        // The review queue finds documents by category, so it would never list this one.
        if ($document->get_categories() === []) {
            return 'document has no category';
        }
        if (!$document->can_access()) {
            return 'no access to the document category';
        }
        if (!in_array($document->get_foreign_id(), [null, '', 0, '0'], true)) {
            return 'document already assigned to a patient';
        }
        if (!in_array($document->get_imported(), [null, '', 0, '0'], true)) {
            return 'document already imported';
        }
        return null;
    }

    /**
     * Record a committed import.
     *
     * The audit log has its own connection, so a rollback wouldn't remove an earlier row. By now the
     * import is saved, so a failed audit write is logged in full instead of failing the request.
     */
    private function auditCommitted(string $comment): void
    {
        $user = $this->session->get('authUser');
        $user = is_string($user) ? $user : '';
        $provider = $this->session->get('authProvider');
        $provider = is_string($provider) ? $provider : '';
        try {
            $this->auditLogger->newEvent($this->auditEvent, $user, $provider, 1, $comment);
        } catch (DBALException | \RuntimeException $e) {
            $this->logger->error('Document import saved but not audited', [
                'event' => $this->auditEvent,
                'user' => $user,
                'provider' => $provider,
                'comment' => $comment,
                'exception' => $e,
            ]);
        }
    }

    /** @return ?int null unless the value is a positive integer */
    public static function parseId(mixed $value): ?int
    {
        $id = match (true) {
            is_int($value) => $value,
            is_string($value) && ctype_digit($value) => (int) $value,
            default => 0,
        };
        return $id > 0 ? $id : null;
    }
}
