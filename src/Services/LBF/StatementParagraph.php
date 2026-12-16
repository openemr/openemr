<?php

/**
 * Join sentences into one paragraph.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF;

use Composer\Pcre\Preg;

final class StatementParagraph
{
    /**
     * @param list<array<string, mixed>> $actions
     */
    public static function fromActions(array $actions): string
    {
        $sentences = [];
        foreach ($actions as $action) {
            $s = trim(Values::asString($action['sentence'] ?? ''));
            if ($s === '') {
                continue;
            }
            $s = self::withTerminalMark($s);
            $sentences[] = $s;
        }
        return implode(' ', $sentences);
    }

    /**
     * A closing bracket after the mark still counts, so a parenthetical
     * sentence does not grow a second period.
     */
    public static function endsWithTerminalMark(string $sentence): bool
    {
        return Preg::match(
            '/[.!?](?:["\'\x{201C}\x{201D}\x{2018}\x{2019}\p{Pe}])*\s*$/u',
            $sentence,
        ) === 1;
    }

    public static function withTerminalMark(string $sentence): string
    {
        if (self::endsWithTerminalMark($sentence)) {
            return $sentence;
        }

        return $sentence . '.';
    }
}
