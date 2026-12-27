<?php

/**
 * The EHI export walks the relations in its schema files. The statement log names a patient, so its rows have to
 * be reachable from the patient, and none of its relations may lead from a shared record (the user who ran the
 * statements) or a record that can change patient (the statement document) to other patients' rows.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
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

    use OpenEMR\Modules\EhiExporter\Services\EhiExporter;
    use PHPUnit\Framework\Attributes\Test;
    use PHPUnit\Framework\TestCase;
    use SimpleXMLElement;

    final class EhiExporterPatientStatementsTest extends TestCase
    {
        private const EHI_DOCS = '/Documentation/EHI_Export/';
        private const SCHEMA = 'docs/openemr.openemr.xml';
        private const META = 'schemaspy/schemas/openemr.meta.xml';
        private const TABLE = 'patient_statements';

        #[Test]
        public function statementsAreReachedFromThePatient(): void
        {
            $this->assertNotSame([], $this->nodes(
                self::SCHEMA,
                "//table[@name='patient_data']/column[@name='pid']/child[@table='patient_statements'][@column='pid']"
            ));
            $this->assertContains('patient_data', EhiExporter::PARENT_FK_TABLES_TRAVERSAL, 'child keys are only followed for listed tables');
        }

        /**
         * One user runs statements for many patients and a visit's children are not followed; only the patient and
         * the statement document (which is the patient's) lead to the rows.
         */
        #[Test]
        public function theUserWhoRanTheStatementsDoesNotLeadToOtherPatientsRows(): void
        {
            $this->assertNotContains('users', EhiExporter::PARENT_FK_TABLES_TRAVERSAL);
            $this->assertNotContains('form_encounter', EhiExporter::PARENT_FK_TABLES_TRAVERSAL);
        }

        /**
         * documents is followed both ways, and a statement document can be moved to another patient while its
         * rows keep the patient it was sent to. A relation through the document would put those rows, and that
         * patient, in the new owner's export.
         */
        #[Test]
        public function theStatementDocumentIsNotARelation(): void
        {
            $this->assertContains('documents', EhiExporter::PARENT_FK_TABLES_TRAVERSAL);
            $this->assertSame([], $this->nodes(
                self::SCHEMA,
                "//table[@name='documents']/column/child[@table='patient_statements'] | //table[@name='patient_statements']/column/parent[@table='documents']"
            ));
            $this->assertSame([], $this->nodes(self::META, "//table[@name='patient_statements']/column/foreignKey[@table='documents']"));
        }

        #[Test]
        public function theMetaFileDefinesTheSameRelations(): void
        {
            $relations = [
                ['pid', 'patient_data', 'pid'],
                ['encounter', 'form_encounter', 'encounter'],
                ['created_by', 'users', 'id'],
            ];
            foreach ($relations as [$column, $parentTable, $parentColumn]) {
                $table = self::TABLE;
                $this->assertNotSame([], $this->nodes(
                    self::META,
                    "//table[@name='{$table}']/column[@name='{$column}']/foreignKey[@table='{$parentTable}'][@column='{$parentColumn}']"
                ), "{$table}.{$column} in the meta file");
                $this->assertNotSame([], $this->nodes(
                    self::SCHEMA,
                    "//table[@name='{$table}']/column[@name='{$column}']/parent[@table='{$parentTable}'][@column='{$parentColumn}']"
                ), "{$table}.{$column} in the schema file");
                $this->assertNotSame([], $this->nodes(
                    self::SCHEMA,
                    "//table[@name='{$parentTable}']/column[@name='{$parentColumn}']/child[@table='{$table}'][@column='{$column}']"
                ), "{$parentTable}.{$parentColumn} lists {$table}.{$column} as a child");
            }
        }

        /**
         * The entries are written by hand, so they are held to the columns database.sql creates.
         */
        #[Test]
        public function theSchemaFilesListTheColumnsOfTheTable(): void
        {
            $table = self::TABLE;
            $created = $this->columnsInDatabaseSql($table);
            $this->assertNotSame([], $created);

            $this->assertSame($created, $this->columnNames(self::SCHEMA, $table), 'schema file, in table order');
            $this->assertSame($created, $this->columnNames(self::META, $table), 'meta file, in table order');
            foreach ($this->nodes(self::META, "//table[@name='{$table}']/column") as $column) {
                $this->assertNotSame('', trim((string) $column['comments']), "{$table}.{$column['name']} has a comment");
            }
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
            $found = preg_match('/^CREATE TABLE `' . preg_quote($table, '/') . '` \((.*?)^\) ENGINE/ms', $sql, $create);
            $this->assertSame(1, $found, "CREATE TABLE {$table} in database.sql");
            preg_match_all('/^\s+`(\w+)` /m', $create[1], $columns);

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
