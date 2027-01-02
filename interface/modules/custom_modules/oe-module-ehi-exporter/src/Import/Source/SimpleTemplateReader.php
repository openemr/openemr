<?php

/**
 * Converts a one-row-per-patient CSV template into patient_data source rows.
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

/**
 * Reads a simple patient spreadsheet export and presents it as the EHI
 * patient_data table. It deliberately does not write patient records: the
 * normal patient_data TableImporter remains responsible for validation,
 * duplicate handling and writing through PatientService.
 */
final class SimpleTemplateReader implements SourceReader
{
    private const UTF8_BOM = "\xEF\xBB\xBF";

    /**
     * Input template column => EHI patient_data column.
     *
     * source_id is a stable identifier from the source spreadsheet. It is
     * presented as patient_data.pid so the import planner can use it for
     * source mapping; PatientService creates the destination pid and pubpid.
     *
     * @var array<string, string>
     */
    private const COLUMN_MAP = [
        'source_id' => 'pid',
        'first_name' => 'fname',
        'middle_name' => 'mname',
        'last_name' => 'lname',
        'date_of_birth' => 'DOB',
        'sex' => 'sex',
        'street' => 'street',
        'city' => 'city',
        'state' => 'state',
        'postal_code' => 'postal_code',
        'country_code' => 'country_code',
        'phone' => 'phone_cell',
        'email' => 'email',
        'language' => 'language',
        'race' => 'race',
        'ethnicity' => 'ethnicity',
        'preferred_name' => 'preferred_name',
    ];

    /** @var list<string> */
    private const REQUIRED_COLUMNS = [
        'source_id',
        'first_name',
        'last_name',
        'date_of_birth',
        'sex',
    ];

    private ?Reader $csvReader = null;

    /** @var list<string> */
    private array $rawHeaders = [];

    /** @var list<string> */
    private array $headers = [];

    public function __construct(
        private readonly string $content,
        private readonly CsvOptions $options = new CsvOptions(),
    ) {
    }

    public function tables(): array
    {
        return ['patient_data'];
    }

    public function has(string $table): bool
    {
        return $table === 'patient_data';
    }

    public function columns(string $table): array
    {
        self::assertPatientTable($table);
        $columns = [];
        foreach ($this->headers() as $header) {
            $columns[] = self::COLUMN_MAP[$header];
        }
        return $columns;
    }

    /**
     * @return \Generator<int, SourceRow>
     */
    public function rows(string $table): \Generator
    {
        self::assertPatientTable($table);
        $reader = $this->reader();

        foreach ($reader->getRecords() as $offset => $record) {
            $input = [];
            foreach ($this->rawHeaders as $index => $rawHeader) {
                $value = $record[$rawHeader] ?? '';
                $input[$this->headers[$index]] = is_string($value) ? $value : '';
            }

            // Ignore fully blank spreadsheet lines, but keep partially filled
            // rows so the patient importer can report their validation errors.
            if (array_filter($input, static fn(string $value): bool => trim($value) !== '') === []) {
                continue;
            }

            $values = [];
            foreach ($input as $column => $value) {
                $values[self::COLUMN_MAP[$column]] = $value;
            }

            // League CSV record offsets include the header row at offset zero.
            yield new SourceRow('patient_data', $offset + 1, $values);
        }
    }

    /**
     * @param list<string> $tables
     */
    public function hash(array $tables): string
    {
        $context = hash_init('sha256');
        foreach ($tables as $table) {
            hash_update($context, $table . "\0");
            if ($table === 'patient_data') {
                hash_update($context, $this->content);
            }
        }
        return hash_final($context);
    }

    /**
     * @return list<string>
     */
    private function headers(): array
    {
        $this->reader();
        return $this->headers;
    }

    private function reader(): Reader
    {
        if ($this->csvReader !== null) {
            return $this->csvReader;
        }

        $content = $this->content;
        if (!$this->options->isUtf8()) {
            $converted = mb_convert_encoding($content, 'UTF-8', $this->options->encoding);
            if ($converted === false) {
                throw new \UnexpectedValueException(
                    'Could not convert the patient template from ' . $this->options->encoding
                );
            }
            $content = $converted;
        }
        if (str_starts_with($content, self::UTF8_BOM)) {
            $content = substr($content, strlen(self::UTF8_BOM));
        }
        if (trim($content) === '') {
            throw new \InvalidArgumentException('The patient template is empty');
        }

        $reader = Reader::fromString($content);
        $reader->setDelimiter($this->options->delimiter);
        $reader->setEnclosure($this->options->enclosure);
        $reader->setHeaderOffset(0);

        $rawHeaders = array_values($reader->getHeader());
        if ($rawHeaders === []) {
            throw new \InvalidArgumentException('The patient template must have a header row');
        }

        $headers = [];
        foreach ($rawHeaders as $rawHeader) {
            $header = strtolower(trim($rawHeader));
            if ($header === '') {
                throw new \InvalidArgumentException('The patient template contains an empty column name');
            }
            $headers[] = $header;
        }

        if (count($headers) !== count(array_unique($headers))) {
            throw new \InvalidArgumentException('The patient template contains duplicate column names');
        }

        $unknown = array_values(array_diff($headers, array_keys(self::COLUMN_MAP)));
        if ($unknown !== []) {
            throw new \InvalidArgumentException(
                'Unknown patient template column(s): ' . implode(', ', $unknown)
            );
        }

        $missing = array_values(array_diff(self::REQUIRED_COLUMNS, $headers));
        if ($missing !== []) {
            throw new \InvalidArgumentException(
                'The patient template is missing required column(s): ' . implode(', ', $missing)
            );
        }

        $this->rawHeaders = $rawHeaders;
        $this->headers = $headers;
        $this->csvReader = $reader;

        return $this->csvReader;
    }

    private static function assertPatientTable(string $table): void
    {
        if ($table !== 'patient_data') {
            throw new \InvalidArgumentException('The simple patient template only provides patient_data');
        }
    }
}
