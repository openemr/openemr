<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Source;

/**
 * How to read the CSV files. The defaults match what the EHI exporter writes.
 */
final readonly class CsvOptions
{
    public function __construct(
        public string $delimiter = ',',
        public string $enclosure = '"',
        public string $encoding = 'UTF-8',
    ) {
        if (strlen($delimiter) !== 1) {
            throw new \InvalidArgumentException('The delimiter must be one character');
        }
        if (strlen($enclosure) !== 1) {
            throw new \InvalidArgumentException('The enclosure must be one character');
        }
        if ($delimiter === $enclosure) {
            throw new \InvalidArgumentException('The delimiter and the enclosure must differ');
        }
        try {
            mb_convert_encoding('', 'UTF-8', $encoding);
        } catch (\ValueError $e) {
            throw new \InvalidArgumentException('Unknown encoding: ' . $encoding, 0, $e);
        }
    }

    public static function fromCommandLine(string $delimiter, string $enclosure, string $encoding): self
    {
        return new self($delimiter === '\\t' ? "\t" : $delimiter, $enclosure, $encoding);
    }

    public function isUtf8(): bool
    {
        return in_array(strtolower($this->encoding), ['utf-8', 'utf8'], true);
    }
}
