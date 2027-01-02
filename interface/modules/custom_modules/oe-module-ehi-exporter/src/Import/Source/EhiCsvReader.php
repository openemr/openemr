<?php

/**
 * Reads a directory of EHI CSV files: one <table>.csv per table, with a header
 * row of OpenEMR column names, as the EHI exporter writes them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Source;

use League\Csv\Reader;
use League\Flysystem\FilesystemOperator;

final class EhiCsvReader implements SourceReader
{
    private const UTF8_BOM = "\xEF\xBB\xBF";

    /** @var array<string, Reader<array<string, string|null>>> */
    private array $readers = [];

    public function __construct(
        private readonly FilesystemOperator $files,
        private readonly CsvOptions $options = new CsvOptions(),
    ) {
    }

    /**
     * Tables that have a file in the directory, sorted by name.
     *
     * @return list<string>
     */
    public function tables(): array
    {
        $tables = [];
        foreach ($this->files->listContents('', false) as $item) {
            if (!$item->isFile()) {
                continue;
            }
            if (preg_match('/^([a-z0-9_]+)\.csv$/', $item->path(), $matches) === 1) {
                $tables[] = $matches[1];
            }
        }
        sort($tables);
        return $tables;
    }

    public function has(string $table): bool
    {
        return in_array($table, $this->tables(), true);
    }

    /**
     * @return list<string> the table's column names, from its header row
     */
    public function columns(string $table): array
    {
        return array_values($this->reader($table)->getHeader());
    }

    /**
     * @return \Generator<int, SourceRow>
     */
    public function rows(string $table): \Generator
    {
        $columns = $this->columns($table);
        foreach ($this->reader($table)->getRecords() as $offset => $record) {
            $values = [];
            foreach ($columns as $column) {
                $values[$column] = $record[$column] ?? '';
            }
            // the header is line 1 and getRecords() keys records by their offset in the file
            yield new SourceRow($table, $offset + 1, $values);
        }
    }

    /**
     * SHA-256 over the names and contents of the given tables' files, so a batch
     * records exactly which data it imported.
     *
     * @param list<string> $tables
     */
    public function hash(array $tables): string
    {
        $context = hash_init('sha256');
        foreach ($tables as $table) {
            hash_update($context, $table . "\0");
            hash_update($context, $this->files->read($this->fileName($table)));
        }
        return hash_final($context);
    }

    /**
     * @return Reader<array<string, string|null>>
     */
    private function reader(string $table): Reader
    {
        if (isset($this->readers[$table])) {
            return $this->readers[$table];
        }
        $content = $this->files->read($this->fileName($table));
        if (!$this->options->isUtf8()) {
            $converted = mb_convert_encoding($content, 'UTF-8', $this->options->encoding);
            if ($converted === false) {
                throw new \UnexpectedValueException('Could not convert ' . $table . '.csv from ' . $this->options->encoding);
            }
            $content = $converted;
        }
        if (str_starts_with($content, self::UTF8_BOM)) {
            $content = substr($content, strlen(self::UTF8_BOM));
        }
        /** @var Reader<array<string, string|null>> $reader */
        $reader = Reader::fromString($content);
        $reader->setDelimiter($this->options->delimiter);
        $reader->setEnclosure($this->options->enclosure);
        $reader->setHeaderOffset(0);
        $this->readers[$table] = $reader;
        return $reader;
    }

    private function fileName(string $table): string
    {
        return $table . '.csv';
    }
}
