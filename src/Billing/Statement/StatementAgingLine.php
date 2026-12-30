<?php

/**
 * The aging line of an HTML patient statement.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    qelr <80765395+qelr@users.noreply.github.com>
 * @copyright Copyright (c) 2026 qelr <80765395+qelr@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\Statement;

final class StatementAgingLine
{
    /**
     * The amounts carry no currency symbol, like the rest of the statement.
     *
     * @param array<int, float|int> $aging the balances aged up to 30, 60 and 90 days, then older
     */
    public static function format(array $aging): string
    {
        return sprintf(
            '%s: %.2f | 31-60: %.2f | 61-90: %.2f | %s 90: %.2f',
            xl('Current'),
            $aging[0],
            $aging[1],
            $aging[2],
            xl('Over'),
            $aging[3],
        );
    }
}
