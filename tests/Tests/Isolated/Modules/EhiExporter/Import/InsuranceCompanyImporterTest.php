<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\EhiExporter\Import;

use OpenEMR\Modules\EhiExporter\Import\Importer\InsuranceCompanyImporter;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportException;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\RowAction;
use OpenEMR\Modules\EhiExporter\Import\Source\SourceRow;
use OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes\FakeInsuranceCompanyGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class InsuranceCompanyImporterTest extends TestCase
{
    private FakeInsuranceCompanyGateway $gateway;
    private InsuranceCompanyImporter $importer;

    public static function setUpBeforeClass(): void
    {
        ModuleAutoloader::register();
    }

    protected function setUp(): void
    {
        $this->gateway = new FakeInsuranceCompanyGateway();
        $this->importer = new InsuranceCompanyImporter($this->gateway);
    }

    /**
     * @param array<string, string> $values
     */
    private static function row(array $values): SourceRow
    {
        return new SourceRow('insurance_companies', 2, $values + ['id' => '5']);
    }

    public function testPlansANewCompanyAsAnInsertWithTypedValues(): void
    {
        $planned = $this->importer->plan(self::row([
            'name' => ' Acme Health ',
            'cms_id' => '12345',
            'ins_type_code' => '2',
            'cqm_sop' => '',
            'inactive' => '1',
            'city' => 'Tampa',
            'uuid' => 'ignored',
        ]), '5');

        self::assertSame(RowAction::Insert, $planned->action);
        self::assertSame('5', $planned->sourceId);
        self::assertSame([
            'name' => 'Acme Health',
            'attn' => null,
            'cms_id' => '12345',
            'x12_receiver_id' => null,
            'alt_cms_id' => null,
            'ins_type_code' => 2,
            'cqm_sop' => null,
            'inactive' => 1,
            'city' => 'Tampa',
        ], $planned->data);
    }

    public function testValidatesOnlyTheValuesTheRowHas(): void
    {
        $this->importer->plan(self::row(['name' => 'Acme', 'attn' => '']), '5');

        self::assertSame([['name' => 'Acme', 'inactive' => 0]], $this->gateway->validated);
    }

    public function testLinksToTheOneMatchingCompany(): void
    {
        $this->gateway->existing['acme|123'] = [42];

        $planned = $this->importer->plan(self::row(['name' => 'ACME', 'cms_id' => '123']), '5');

        self::assertSame(RowAction::Link, $planned->action);
        self::assertSame(42, $planned->targetId);
    }

    public function testMarksSeveralMatchesAmbiguous(): void
    {
        $this->gateway->existing['acme|'] = [42, 43];

        $planned = $this->importer->plan(self::row(['name' => 'Acme']), '5');

        self::assertSame(RowAction::Ambiguous, $planned->action);
        self::assertSame(['Matches 2 existing records: 42, 43'], $planned->messages);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidRowProvider(): array
    {
        return [
            'text insurance type' => [['name' => 'Acme', 'ins_type_code' => 'HMO'], 'ins_type_code must be a whole number'],
            'unknown insurance type' => [['name' => 'Acme', 'ins_type_code' => '99'], 'ins_type_code 99 is not an insurance type in insurance_type_codes'],
            'negative cqm_sop' => [['name' => 'Acme', 'cqm_sop' => '-1'], 'cqm_sop must be a whole number'],
            'inactive not a flag' => [['name' => 'Acme', 'inactive' => 'yes'], 'inactive must be 0 or 1'],
        ];
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('invalidRowProvider')]
    public function testRejectsBadValues(array $values, string $message): void
    {
        $planned = $this->importer->plan(self::row($values), '5');

        self::assertSame(RowAction::Invalid, $planned->action);
        self::assertContains($message, $planned->messages);
    }

    public function testReportsTheServiceValidatorsMessages(): void
    {
        $this->gateway->validationMessages = ['name must be provided'];

        $planned = $this->importer->plan(self::row([]), '5');

        self::assertSame(RowAction::Invalid, $planned->action);
        self::assertSame(['name must be provided'], $planned->messages);
    }

    public function testInsertsThroughTheGateway(): void
    {
        $planned = $this->importer->plan(self::row(['name' => 'Acme']), '5');

        self::assertSame(1001, $this->importer->insert($planned));
        self::assertSame([$planned->data], $this->gateway->inserted);
    }

    public function testDeletesAnUnreferencedCompany(): void
    {
        $this->importer->delete(7);

        self::assertSame([7], $this->gateway->deleted);
    }

    public function testRefusesToDeleteACompanyWithPolicies(): void
    {
        $this->gateway->referenced = [7];

        $this->expectException(ImportException::class);
        $this->importer->delete(7);
    }

    public function testDescribesEveryColumnTheExporterWrites(): void
    {
        $exported = ['id', 'uuid', 'name', 'attn', 'cms_id', 'ins_type_code', 'x12_receiver_id', 'x12_default_partner_id',
            'alt_cms_id', 'inactive', 'eligibility_id', 'x12_default_eligibility_id', 'cqm_sop', 'date_created', 'last_updated'];
        $known = [...$this->importer->writtenColumns(), ...array_keys($this->importer->ignoredColumns())];

        self::assertSame([], array_values(array_diff($exported, $known)));
    }
}
