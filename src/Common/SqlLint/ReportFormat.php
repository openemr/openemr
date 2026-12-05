<?php

/**
 * How the SQL lint commands print a finding
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\SqlLint;

enum ReportFormat: string
{
    case Text = 'text';
    case Github = 'github';

    /**
     * @param string $level error or warning
     */
    public function describe(string $path, int $line, int $column, Violation $violation, string $level = 'error'): string
    {
        $rule = $violation->code ?? 'parse';
        $message = $violation->isParseError() ? 'sqruff cannot parse this SQL: ' . $violation->message : $violation->message;
        return match ($this) {
            self::Text => sprintf('%s:%d:%d: %s - %s [%s]', $path, $line, $column, $level, $message, $rule),
            self::Github => sprintf(
                '::%s file=%s,line=%d,col=%d,title=%s::%s',
                $level,
                self::escapeProperty($path),
                $line,
                $column,
                self::escapeProperty('sqruff ' . $rule),
                self::escapeData($message),
            ),
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn(self $format): string => $format->value, self::cases());
    }

    /**
     * Encode the message of a workflow command, as the Actions toolkit does.
     */
    private static function escapeData(string $value): string
    {
        return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $value);
    }

    /**
     * Encode a property of a workflow command, where `:` and `,` are separators.
     */
    private static function escapeProperty(string $value): string
    {
        return str_replace([':', ','], ['%3A', '%2C'], self::escapeData($value));
    }
}
