<?php

/**
 * The EHI export walks the relations in its schema files. The records of indexed 277 claim statuses name a
 * patient, so an acknowledgment has to be reachable from the patient, with its status and reference rows
 * behind it, and nothing in that chain may lead to other patients' acknowledgments.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Steve Wiig <https://github.com/Steve-Wiig>
 * @copyright Copyright (c) 2026 Steve Wiig
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace {
    $ehiExporterModuleSrc = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-ehi-exporter/src/';
    if (!is_dir($ehiExporterModuleSrc)) {
        throw new RuntimeException(
            'EHI exporter module source not found at ' . $ehiExporterModuleSrc
            . ' - this test moved and the relative path needs updating.'
        );
    }
    spl_autoload_register(static function (string $class) use ($ehiExporterModuleSrc): void {
        $prefix = 'OpenEMR\\Modules\\EhiExporter\\';
        if (str_starts_with($class, $prefix)) {
            $file = $ehiExporterModuleSrc . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    });
}

namespace OpenEMR\Tests\Isolated\Modules\EhiExporter {

    use Composer\Pcre\Preg;
    use OpenEMR\Modules\EhiExporter\Services\EhiExporter;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\Test;
    use PHPUnit\Framework\TestCase;
    use SimpleXMLElement;

    final class EhiExporter277TablesTest extends TestCase
    {
        private const EHI_DOCS = '/Documentation/EHI_Export/';
        private const SCHEMA = 'docs/openemr.openemr.xml';
        private const META = 'schemaspy/schemas/openemr.meta.xml';

        #[Test]
        public function acknowledgmentsAreReachedFromThePatient(): void
        {
            $this->assertNotSame([], $this->nodes(
                self::SCHEMA,
                "//table[@name='patient_data']/column[@name='pid']/child[@table='x12_claim_ack_277'][@column='pid']"
            ));
            $this->assertNotSame([], $this->nodes(
                self::SCHEMA,
                "//table[@name='x12_claim_ack_277']/column[@name='pid']/parent[@table='patient_data'][@column='pid']"
            ));
            $this->assertContains('patient_data', EhiExporter::PARENT_FK_TABLES_TRAVERSAL, 'child keys are only followed for listed tables');
        }

        #[Test]
        public function statusAndRefRowsAreReachedFromTheAcknowledgment(): void
        {
            $this->assertNotSame([], $this->nodes(
                self::SCHEMA,
                "//table[@name='x12_claim_ack_277']/column[@name='id']/child[@table='x12_claim_status_277'][@column='ack_id']"
            ));
            $this->assertNotSame([], $this->nodes(
                self::SCHEMA,
                "//table[@name='x12_claim_status_277']/column[@name='ack_id']/parent[@table='x12_claim_ack_277'][@column='id']"
            ));
            $this->assertNotSame([], $this->nodes(
                self::SCHEMA,
                "//table[@name='x12_claim_ack_277']/column[@name='id']/child[@table='x12_claim_ref_277'][@column='ack_id']"
            ));
            $this->assertNotSame([], $this->nodes(
                self::SCHEMA,
                "//table[@name='x12_claim_ref_277']/column[@name='ack_id']/parent[@table='x12_claim_ack_277'][@column='id']"
            ));
        }

        #[Test]
        public function noRelationLeadsToThePartnersConnectionSettings(): void
        {
            $this->assertSame([], $this->nodes(self::SCHEMA, "//parent[@table='x12_partners'] | //child[@table='x12_partners']"));
            $this->assertSame([], $this->nodes(self::SCHEMA, "//table[@name='x12_partners']/column/child"));
            $this->assertSame([], $this->nodes(self::META, "//foreignKey[@table='x12_partners']"));
        }

        #[Test]
        public function ackIsInTraversalConstantStatusAndRefAreNot(): void
        {
            $this->assertContains(
                'x12_claim_ack_277',
                EhiExporter::PARENT_FK_TABLES_TRAVERSAL,
                'ack must be listed so its child status/ref rows are walked'
            );
            $this->assertNotContains(
                'x12_claim_status_277',
                EhiExporter::PARENT_FK_TABLES_TRAVERSAL,
                'status is a leaf, not a traversal table'
            );
            $this->assertNotContains(
                'x12_claim_ref_277',
                EhiExporter::PARENT_FK_TABLES_TRAVERSAL,
                'ref is a leaf, not a traversal table'
            );
        }

        #[Test]
        public function theMetaFileDefinesTheSameRelations(): void
        {
            $relations = [
                ['x12_claim_ack_277', 'pid', 'patient_data', 'pid'],
                ['x12_claim_status_277', 'ack_id', 'x12_claim_ack_277', 'id'],
                ['x12_claim_ref_277', 'ack_id', 'x12_claim_ack_277', 'id'],
            ];
            foreach ($relations as [$table, $column, $parentTable, $parentColumn]) {
                $this->assertNotSame([], $this->nodes(
                    self::META,
                    "//table[@name='{$table}']/column[@name='{$column}']/foreignKey[@table='{$parentTable}'][@column='{$parentColumn}']"
                ), "{$table}.{$column} in the meta file");
                $this->assertNotSame([], $this->nodes(
                    self::SCHEMA,
                    "//table[@name='{$table}']/column[@name='{$column}']/parent[@table='{$parentTable}'][@column='{$parentColumn}']"
                ), "{$table}.{$column} in the schema file");
            }
        }

        /**
         * The entries are written by hand, so they are held to the columns database.sql creates.
         */
        #[Test]
        #[DataProvider('tables')]
        public function theSchemaFilesListTheColumnsOfTheTable(string $table): void
        {
            $created = $this->columnsInDatabaseSql($table);
            $this->assertNotSame([], $created);

            $this->assertSame($created, $this->columnNames(self::SCHEMA, $table), 'schema file, in table order');
            $this->assertSame($created, $this->columnNames(self::META, $table), 'meta file, in table order');
            foreach ($this->nodes(self::META, "//table[@name='{$table}']/column") as $column) {
                $this->assertNotSame('', trim((string) $column['comments']), "{$table}.{$column['name']} has a comment");
            }
        }

        /**
         * @return array<string, array{string}>
         *
         * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
         */
        public static function tables(): array
        {
            return [
                'acknowledgments' => ['x12_claim_ack_277'],
                'statuses' => ['x12_claim_status_277'],
                'references' => ['x12_claim_ref_277'],
            ];
        }

        /**
         * @return list<string>
         */
        private function columnNames(string $file, string $table): array
        {
            $names = [];
            foreach ($this->nodes($file, "//table[@name='{$table}']/column") as $column) {
                $names[] = (string) $column['name'];
            }

            return $names;
        }

        /**
         * @return list<string>
         */
        private function columnsInDatabaseSql(string $table): array
        {
            $sql = file_get_contents(dirname(__DIR__, 5) . '/sql/database.sql');
            $this->assertIsString($sql);
            $found = Preg::match('/^CREATE TABLE `' . preg_quote($table, '/') . '` \((.*?)^\) ENGINE/ms', $sql, $create);
            $this->assertSame(1, $found, "CREATE TABLE {$table} in database.sql");
            Preg::matchAll('/^\s+`(\w+)` /m', $create[1], $columns);

            return $columns[1];
        }

        /**
         * @return array<SimpleXMLElement>
         */
        private function nodes(string $file, string $xpath): array
        {
            $xml = simplexml_load_file(dirname(__DIR__, 5) . self::EHI_DOCS . $file);
            $this->assertInstanceOf(SimpleXMLElement::class, $xml);
            $nodes = $xml->xpath($xpath);
            $this->assertIsArray($nodes);

            return $nodes;
        }
    }
}
