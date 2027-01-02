<?php

/**
 * Parses and validates submitted manual EOB form lines.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final class SLEOBFormLineValidator
{
    /**
     * @param mixed $formLines
     * @return array<array-key, array{pay: string, adj: string, ins: string, code_type: string, reason: string}>
     */
    public static function parse(mixed $formLines): array
    {
        if (!is_array($formLines)) {
            throw new \UnexpectedValueException('EOB lines must be an array');
        }
        $parsedLines = [];
        foreach ($formLines as $key => $line) {
            if (!is_array($line)) {
                throw new \UnexpectedValueException('An EOB line must be an array');
            }
            if (!isset($line['pay']) || !is_string($line['pay'])) {
                throw new \UnexpectedValueException('An EOB line has an invalid field');
            }
            if (!isset($line['adj']) || !is_string($line['adj'])) {
                throw new \UnexpectedValueException('An EOB line has an invalid field');
            }
            if (!isset($line['ins']) || !is_string($line['ins'])) {
                throw new \UnexpectedValueException('An EOB line has an invalid field');
            }
            if (!isset($line['code_type']) || !is_string($line['code_type'])) {
                throw new \UnexpectedValueException('An EOB line has an invalid field');
            }
            if (!isset($line['reason']) || !is_string($line['reason'])) {
                throw new \UnexpectedValueException('An EOB line has an invalid field');
            }
            if (!is_numeric(trim($line['pay'])) || !is_numeric(trim($line['adj']))) {
                throw new \UnexpectedValueException('EOB payment and adjustment amounts must be numeric');
            }
            $parsedLines[$key] = [
                'pay' => $line['pay'],
                'adj' => $line['adj'],
                'ins' => $line['ins'],
                'code_type' => $line['code_type'],
                'reason' => $line['reason'],
            ];
        }

        return $parsedLines;
    }
}
