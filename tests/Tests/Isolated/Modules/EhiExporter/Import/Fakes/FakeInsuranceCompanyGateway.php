<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes;

use OpenEMR\Modules\EhiExporter\Import\Importer\InsuranceCompanyGateway;

final class FakeInsuranceCompanyGateway implements InsuranceCompanyGateway
{
    /** @var list<int> */
    public array $insuranceTypes = [1, 2, 3];

    /** @var array<string, list<int>> existing ids by "name|payer id" */
    public array $existing = [];

    /** @var list<array<string, string|int|null>> what validate() was given */
    public array $validated = [];

    /** @var list<string> */
    public array $validationMessages = [];

    /** @var list<array<string, string|int|null>> */
    public array $inserted = [];

    /** @var list<int> */
    public array $referenced = [];

    /** @var list<int> */
    public array $deleted = [];

    public function validate(array $data): array
    {
        $this->validated[] = $data;
        return $this->validationMessages;
    }

    public function insuranceTypeExists(int $code): bool
    {
        return in_array($code, $this->insuranceTypes, true);
    }

    public function findIds(string $name, ?string $payerId): array
    {
        return $this->existing[strtolower(trim($name)) . '|' . ($payerId ?? '')] ?? [];
    }

    public function insert(array $data): int
    {
        $this->inserted[] = $data;
        return 1000 + count($this->inserted);
    }

    public function isReferenced(int $id): bool
    {
        return in_array($id, $this->referenced, true);
    }

    public function delete(int $id): void
    {
        $this->deleted[] = $id;
    }
}
