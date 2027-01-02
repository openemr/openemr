<?php

/**
 * Validates and writes insurance companies through InsuranceCompanyService,
 * the same service the standard API uses.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Importer;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\InsuranceCompanyService;

final readonly class DatabaseInsuranceCompanyGateway implements InsuranceCompanyGateway
{
    public function __construct(private InsuranceCompanyService $service = new InsuranceCompanyService())
    {
    }

    public function validate(array $data): array
    {
        $result = $this->service->validate($data);
        if ($result->isValid()) {
            return [];
        }
        $validationMessages = $result->getValidationMessages();
        if (!is_array($validationMessages)) {
            return ['The insurance company is not valid'];
        }
        $messages = [];
        array_walk_recursive(
            $validationMessages,
            static function (mixed $message) use (&$messages): void {
                if (is_string($message)) {
                    $messages[] = $message;
                }
            }
        );
        return $messages === [] ? ['The insurance company is not valid'] : $messages;
    }

    public function insuranceTypeExists(int $code): bool
    {
        return QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM insurance_type_codes WHERE id = ?', 'n', [$code]) > 0;
    }

    public function findIds(string $name, ?string $payerId): array
    {
        $ids = QueryUtils::fetchTableColumn(
            'SELECT id FROM insurance_companies WHERE LOWER(TRIM(name)) = LOWER(?) AND cms_id <=> ? ORDER BY id',
            'id',
            [trim($name), $payerId]
        );
        return array_map(static fn(mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids);
    }

    public function insert(array $data): int
    {
        $id = $this->service->insert($data);
        if (is_string($id) && !is_numeric($id)) {
            throw new \UnexpectedValueException('InsuranceCompanyService returned a non-numeric id');
        }
        return (int) $id;
    }

    public function isReferenced(int $id): bool
    {
        $references = QueryUtils::fetchSingleValue(
            'SELECT (SELECT COUNT(*) FROM insurance_data WHERE provider = ?)'
            . ' + (SELECT COUNT(*) FROM ar_session WHERE payer_id = ?)'
            . ' + (SELECT COUNT(*) FROM claims WHERE payer_id = ?) AS n',
            'n',
            [$id, $id, $id]
        );
        return $references > 0;
    }

    public function delete(int $id): void
    {
        // addresses and phone_numbers share the id sequence with insurance_companies, so foreign_id is unambiguous
        QueryUtils::sqlStatementThrowException('DELETE FROM phone_numbers WHERE foreign_id = ?', [$id]);
        QueryUtils::sqlStatementThrowException('DELETE FROM addresses WHERE foreign_id = ?', [$id]);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_companies WHERE id = ?', [$id]);
    }
}
