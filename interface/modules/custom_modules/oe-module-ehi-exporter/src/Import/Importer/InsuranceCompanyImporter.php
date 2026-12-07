<?php

/**
 * Imports insurance_companies rows through InsuranceCompanyService. A row whose
 * name and payer id match an existing company is linked to it, not duplicated.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Importer;

use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportException;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\PlannedRow;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\TableImporter;
use OpenEMR\Modules\EhiExporter\Import\Source\SourceRow;

final readonly class InsuranceCompanyImporter implements TableImporter
{
    private const TABLE = 'insurance_companies';

    /** Text columns InsuranceCompanyService::insert() expects to find, even when empty */
    private const TEXT_COLUMNS = ['name', 'attn', 'cms_id', 'x12_receiver_id', 'alt_cms_id'];

    private const INT_COLUMNS = ['ins_type_code', 'cqm_sop'];

    /** Not in the EHI export; the simple template will use them for the company's address and phone */
    private const CONTACT_COLUMNS = ['line1', 'line2', 'city', 'state', 'zip', 'country', 'phone'];

    public function __construct(private InsuranceCompanyGateway $gateway)
    {
    }

    public function table(): string
    {
        return self::TABLE;
    }

    public function targetTable(): string
    {
        return self::TABLE;
    }

    public function sourceIdColumn(): string
    {
        return 'id';
    }

    public function writtenColumns(): array
    {
        return [...self::TEXT_COLUMNS, ...self::INT_COLUMNS, 'inactive', ...self::CONTACT_COLUMNS];
    }

    public function ignoredColumns(): array
    {
        return [
            'id' => 'source id; OpenEMR assigns a new id and the batch maps one to the other',
            'uuid' => 'OpenEMR assigns a new UUID',
            'date_created' => 'set by the database',
            'last_updated' => 'set by the database',
            'x12_default_partner_id' => 'refers to an X12 partner, which is not imported',
            'x12_default_eligibility_id' => 'refers to an X12 partner, which is not imported',
            'eligibility_id' => 'InsuranceCompanyService does not save it',
        ];
    }

    public function plan(SourceRow $row, string $sourceId): PlannedRow
    {
        $data = [];
        $errors = [];
        foreach (self::TEXT_COLUMNS as $column) {
            $data[$column] = $row->value($column);
        }
        foreach (self::INT_COLUMNS as $column) {
            $value = $row->value($column);
            if ($value !== null && preg_match('/^\d+$/', $value) !== 1) {
                $errors[] = $column . ' must be a whole number';
                continue;
            }
            $data[$column] = $value === null ? null : (int) $value;
        }
        $inactive = $row->value('inactive') ?? '0';
        if ($inactive !== '0' && $inactive !== '1') {
            $errors[] = 'inactive must be 0 or 1';
        }
        $data['inactive'] = $inactive === '1' ? 1 : 0;
        foreach (self::CONTACT_COLUMNS as $column) {
            $value = $row->value($column);
            if ($value !== null) {
                $data[$column] = $value;
            }
        }

        $typeCode = $data['ins_type_code'] ?? null;
        if (is_int($typeCode) && !$this->gateway->insuranceTypeExists($typeCode)) {
            $errors[] = 'ins_type_code ' . $typeCode . ' is not an insurance type in insurance_type_codes';
        }
        // the validator treats a present key as a value to check, so give it only the values we have
        $errors = [...$errors, ...$this->gateway->validate(array_filter($data, static fn($value): bool => $value !== null))];
        if ($errors !== []) {
            return PlannedRow::invalid($row, $sourceId, $errors);
        }

        $name = $data['name'];
        if (!is_string($name)) {
            throw new \LogicException('Validation let a company without a name through');
        }
        $payerId = $data['cms_id'];
        $matches = $this->gateway->findIds($name, is_string($payerId) ? $payerId : null);
        return match (count($matches)) {
            0 => PlannedRow::insert($row, $sourceId, $data),
            1 => PlannedRow::link($row, $sourceId, $matches[0]),
            default => PlannedRow::ambiguous($row, $sourceId, $matches),
        };
    }

    public function insert(PlannedRow $row): int
    {
        return $this->gateway->insert($row->data);
    }

    public function delete(int $targetId): void
    {
        if ($this->gateway->isReferenced($targetId)) {
            throw new ImportException(
                'Insurance company ' . $targetId . ' has policies, payments or claims; remove them before rolling back'
            );
        }
        $this->gateway->delete($targetId);
    }
}
