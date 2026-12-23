<?php

/**
 * The EHI export walks the relations in its schema files. The records of unattended ERA posting name a patient,
 * so a claim payment has to be reachable from the patient, with its check and the received file behind it, and
 * nothing in that chain may lead to other patients' claim payments or to a partner's connection settings.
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
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\Test;
    use PHPUnit\Framework\TestCase;
    use SimpleXMLElement;

    final class EhiExporterEraPostingTablesTest extends TestCase
    {
        private const EHI_DOCS = '/Documentation/EHI_Export/';
        private const SCHEMA = 'docs/openemr.openemr.xml';
        private const META = 'schemaspy/schemas/openemr.meta.xml';

        #[Test]
        public function claimPaymentsAreReachedFromThePatient(): void
        {
            $this->assertNotSame([], $this->nodes(
                self::SCHEMA,
                "//table[@name='patient_data']/column[@name='pid']/child[@table='era_auto_post_claim'][@column='pid']"
            ));
            $this->assertNotSame([], $this->nodes(
                self::SCHEMA,
                "//table[@name='era_auto_post_claim']/column[@name='pid']/parent[@table='patient_data'][@column='pid']"
            ));
            $this->assertContains('patient_data', EhiExporter::PARENT_FK_TABLES_TRAVERSAL, 'child keys are only followed for listed tables');
        }

        #[Test]
        public function theCheckAndTheReceivedFileAreReachedFromTheClaimPayment(): void
        {
            $this->assertNotSame([], $this->nodes(
                self::SCHEMA,
                "//table[@name='era_auto_post_claim']/column[@name='check_id']/parent[@table='era_auto_post_check'][@column='id']"
            ));
            $this->assertNotSame([], $this->nodes(
                self::SCHEMA,
                "//table[@name='era_auto_post_check']/column[@name='received_id']/parent[@table='x12_remote_received'][@column='id']"
            ));
        }

        /**
         * A check pays claims of many patients and a file holds many checks. Their child keys must not be
         * followed, or one patient's export would carry every other patient's claim payments.
         */
        #[Test]
        public function aCheckDoesNotLeadToOtherPatientsClaimPayments(): void
        {
            $this->assertNotContains('era_auto_post_check', EhiExporter::PARENT_FK_TABLES_TRAVERSAL);
            $this->assertNotContains('x12_remote_received', EhiExporter::PARENT_FK_TABLES_TRAVERSAL);
        }

        /**
         * Parent keys are always followed, and x12_partners holds a partner's logins and secrets.
         */
        #[Test]
        public function noRelationLeadsToThePartnersConnectionSettings(): void
        {
            $this->assertSame([], $this->nodes(self::SCHEMA, "//parent[@table='x12_partners'] | //child[@table='x12_partners']"));
            $this->assertSame([], $this->nodes(self::SCHEMA, "//table[@name='x12_partners']/column/child"));
            $this->assertSame([], $this->nodes(self::META, "//foreignKey[@table='x12_partners']"));
        }

        #[Test]
        public function theMetaFileDefinesTheSameRelations(): void
        {
            $relations = [
                ['era_auto_post_claim', 'pid', 'patient_data', 'pid'],
                ['era_auto_post_claim', 'encounter', 'form_encounter', 'encounter'],
                ['era_auto_post_claim', 'check_id', 'era_auto_post_check', 'id'],
                ['era_auto_post_claim', 'worked_by', 'users', 'id'],
                ['era_auto_post_check', 'received_id', 'x12_remote_received', 'id'],
                ['era_auto_post_check', 'payer_id', 'insurance_companies', 'id'],
                ['era_auto_post_check', 'session_id', 'ar_session', 'session_id'],
                ['x12_remote_received', 'worked_by', 'users', 'id'],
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
                'claim payments' => ['era_auto_post_claim'],
                'checks' => ['era_auto_post_check'],
                'received files' => ['x12_remote_received'],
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
