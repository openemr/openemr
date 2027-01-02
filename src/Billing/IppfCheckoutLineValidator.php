<?php

/**
 * Parses and validates submitted IPPF checkout lines.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final class IppfCheckoutLineValidator
{
    /**
     * @param mixed $lines
     * @return list<array{
     *     code_type: string,
     *     code: string,
     *     id: string,
     *     amount: string,
     *     billtime?: string,
     *     tax?: list<string>,
     *     chargecat?: string,
     *     adjust?: string,
     *     memo?: string
     * }>
     */
    public static function parse(mixed $lines, int $taxCount, bool $lineAdjustmentsEnabled): array
    {
        if (!is_array($lines) || !array_is_list($lines)) {
            throw new \UnexpectedValueException('Checkout lines must be a list');
        }

        $parsedLines = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                throw new \UnexpectedValueException('A checkout line must be an array');
            }
            if (!isset($line['code_type']) || !is_string($line['code_type'])) {
                throw new \UnexpectedValueException('A checkout line has an invalid field');
            }
            if (!isset($line['code']) || !is_string($line['code'])) {
                throw new \UnexpectedValueException('A checkout line has an invalid field');
            }
            if (!isset($line['id']) || !is_string($line['id'])) {
                throw new \UnexpectedValueException('A checkout line has an invalid field');
            }
            if (!isset($line['amount']) || !is_string($line['amount'])) {
                throw new \UnexpectedValueException('A checkout line has an invalid field');
            }
            if (isset($line['billtime']) && !is_string($line['billtime'])) {
                throw new \UnexpectedValueException('A checkout line has an invalid billing time');
            }
            if (!is_numeric(trim($line['amount']))) {
                throw new \UnexpectedValueException('A checkout line has an invalid amount');
            }
            if ($line['code_type'] === '') {
                throw new \UnexpectedValueException('A checkout line needs a code type');
            }
            $isUnbilled = !isset($line['billtime']) || $line['billtime'] === '' || $line['billtime'] === '0';
            if ($isUnbilled && $taxCount > 0 && !isset($line['tax'])) {
                throw new \UnexpectedValueException('A checkout line is missing taxes');
            }
            $parsedLine = [
                'code_type' => $line['code_type'],
                'code' => $line['code'],
                'id' => $line['id'],
                'amount' => $line['amount'],
            ];
            if (isset($line['billtime'])) {
                $parsedLine['billtime'] = $line['billtime'];
            }
            if (isset($line['tax'])) {
                if (!is_array($line['tax']) || !array_is_list($line['tax']) || count($line['tax']) < $taxCount) {
                    throw new \UnexpectedValueException('A checkout line has invalid taxes');
                }
                $taxes = [];
                foreach ($line['tax'] as $tax) {
                    if (!is_string($tax) || !is_numeric(trim($tax))) {
                        throw new \UnexpectedValueException('A checkout tax must be numeric');
                    }
                    $taxes[] = $tax;
                }
                $parsedLine['tax'] = $taxes;
            }
            if (isset($line['chargecat'])) {
                if (!is_string($line['chargecat'])) {
                    throw new \UnexpectedValueException('A checkout line has an invalid charge category');
                }
                $parsedLine['chargecat'] = $line['chargecat'];
            }
            if ($isUnbilled && $lineAdjustmentsEnabled) {
                if (!isset($line['adjust'], $line['memo']) || !is_string($line['adjust']) || !is_numeric(trim($line['adjust'])) || !is_string($line['memo'])) {
                    throw new \UnexpectedValueException('A checkout line has an invalid adjustment');
                }
                $parsedLine['adjust'] = $line['adjust'];
                $parsedLine['memo'] = $line['memo'];
            }
            $parsedLines[] = $parsedLine;
        }

        return $parsedLines;
    }
}
