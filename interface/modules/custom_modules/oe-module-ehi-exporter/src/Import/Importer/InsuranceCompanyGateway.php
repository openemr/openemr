<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Importer;

/**
 * What InsuranceCompanyImporter needs from OpenEMR, so it can be tested without a database.
 */
interface InsuranceCompanyGateway
{
    /**
     * @param array<string, string|int|null> $data
     * @return list<string> validation messages; empty when the data is valid
     */
    public function validate(array $data): array;

    public function insuranceTypeExists(int $code): bool;

    /**
     * Companies with this name (ignoring case and surrounding spaces) and payer id.
     *
     * @return list<int>
     */
    public function findIds(string $name, ?string $payerId): array;

    /**
     * @param array<string, string|int|null> $data
     * @return int the new company's id
     */
    public function insert(array $data): int;

    /**
     * Whether policies, payments or claims refer to the company.
     */
    public function isReferenced(int $id): bool;

    /**
     * Deletes the company with its address and phone number.
     */
    public function delete(int $id): void;
}
