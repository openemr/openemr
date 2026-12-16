<?php

/**
 * The EHI export walks the relations in its schema files, so a table in b10-tables.yml that's missing from them is
 * silently left out of the export. A patient's flags and their history have to be reachable from the patient, and the
 * flag definitions and answers they point at have to come with them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\EhiExporter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;
use Symfony\Component\Yaml\Yaml;

#[Group('isolated')]
final class EhiExporterPatientFlagTablesTest extends TestCase
{
    private const EHI_DOCS = '/Documentation/EHI_Export/';
    private const TABLES = ['patient_flag', 'patient_flag_definition', 'patient_flag_history', 'patient_flag_option'];

    #[Test]
    public function theFlagTablesAreInTheEhiTableSet(): void
    {
        $tableSet = Yaml::parseFile($this->docsPath('b10-tables.yml'));
        $this->assertIsArray($tableSet);
        $groups = $tableSet['groups'] ?? null;
        $this->assertIsArray($groups);
        $this->assertSame(self::TABLES, self::sorted($groups['patient_flags'] ?? null));
    }

    /**
     * @param array{string, string, string, string} $relation child table, child column, parent table, parent column
     */
    #[Test]
    #[DataProvider('relations')]
    public function eachRelationIsInBothSchemaFiles(array $relation): void
    {
        [$table, $column, $parentTable, $parentColumn] = $relation;

        $this->assertNotSame([], $this->schemaNodes(
            "//table[@name='{$table}']/column[@name='{$column}']/parent[@table='{$parentTable}'][@column='{$parentColumn}']"
        ), 'the child names its parent');
        $this->assertNotSame([], $this->schemaNodes(
            "//table[@name='{$parentTable}']/column[@name='{$parentColumn}']/child[@table='{$table}'][@column='{$column}']"
        ), 'the parent names the child');
        $this->assertNotSame([], $this->metaNodes(
            "//table[@name='{$table}']/column[@name='{$column}']/foreignKey[@table='{$parentTable}'][@column='{$parentColumn}']"
        ), 'the meta file documents the relation');
    }

    /**
     * @return array<string, array{array{string, string, string, string}}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function relations(): array
    {
        return [
            'flag to patient' => [['patient_flag', 'pid', 'patient_data', 'pid']],
            'flag to definition' => [['patient_flag', 'flag_definition_id', 'patient_flag_definition', 'id']],
            'flag to answer' => [['patient_flag', 'flag_option_id', 'patient_flag_option', 'id']],
            'flag to user' => [['patient_flag', 'updated_by', 'users', 'id']],
            'history to patient' => [['patient_flag_history', 'pid', 'patient_data', 'pid']],
            'history to definition' => [['patient_flag_history', 'flag_definition_id', 'patient_flag_definition', 'id']],
            'history to old answer' => [['patient_flag_history', 'old_option_id', 'patient_flag_option', 'id']],
            'history to new answer' => [['patient_flag_history', 'new_option_id', 'patient_flag_option', 'id']],
            'history to user' => [['patient_flag_history', 'changed_by', 'users', 'id']],
            'answer to definition' => [['patient_flag_option', 'flag_definition_id', 'patient_flag_definition', 'id']],
        ];
    }

    /**
     * Both schema files list every column database.sql creates, in order, each with a comment.
     */
    #[Test]
    #[DataProvider('tables')]
    public function theSchemaFilesMatchDatabaseSql(string $table): void
    {
        $columns = $this->databaseSqlColumns($table);
        $this->assertNotSame([], $columns);

        $schemaColumns = [];
        foreach ($this->schemaNodes("//table[@name='{$table}']/column") as $column) {
            $schemaColumns[(string) $column['name']] = (string) $column['remarks'];
        }
        $metaColumns = [];
        foreach ($this->metaNodes("//table[@name='{$table}']/column") as $column) {
            $metaColumns[(string) $column['name']] = (string) $column['comments'];
        }

        $this->assertSame($columns, $schemaColumns);
        $this->assertSame($columns, $metaColumns);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function tables(): array
    {
        return array_combine(self::TABLES, array_map(static fn(string $table): array => [$table], self::TABLES));
    }

    /**
     * @return array<string, string> column => comment, in CREATE TABLE order
     */
    private function databaseSqlColumns(string $table): array
    {
        $sql = file_get_contents(dirname(__DIR__, 5) . '/sql/database.sql');
        $this->assertIsString($sql);
        $found = preg_match('/CREATE TABLE `' . $table . '` \((.*?)\n\) ENGINE=/s', $sql, $create);
        $this->assertSame(1, $found);

        $columns = [];
        preg_match_all("/^\\s*`(\\w+)` .*COMMENT '((?:[^']|'')*)',?$/m", $create[1], $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $columns[$match[1]] = str_replace("''", "'", $match[2]);
        }

        return $columns;
    }

    /**
     * @param mixed $tables
     * @return list<string>
     */
    private static function sorted(mixed $tables): array
    {
        self::assertIsArray($tables);
        $names = [];
        foreach ($tables as $table) {
            self::assertIsString($table);
            $names[] = $table;
        }
        sort($names);

        return $names;
    }

    /**
     * @return array<SimpleXMLElement>
     */
    private function schemaNodes(string $xpath): array
    {
        return $this->nodes('docs/openemr.openemr.xml', $xpath);
    }

    /**
     * @return array<SimpleXMLElement>
     */
    private function metaNodes(string $xpath): array
    {
        return $this->nodes('schemaspy/schemas/openemr.meta.xml', $xpath);
    }

    /**
     * @return array<SimpleXMLElement>
     */
    private function nodes(string $file, string $xpath): array
    {
        $xml = simplexml_load_file($this->docsPath($file));
        $this->assertInstanceOf(SimpleXMLElement::class, $xml);
        $nodes = $xml->xpath($xpath);
        $this->assertIsArray($nodes);

        return $nodes;
    }

    private function docsPath(string $file): string
    {
        return dirname(__DIR__, 5) . self::EHI_DOCS . $file;
    }
}
