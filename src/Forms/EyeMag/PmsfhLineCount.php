<?php

/**
 * How many lines the eye exam's PMSFH sections print, for balancing columns.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

/**
 * The PMSFH panel and report split their sections into columns. To balance
 * them, they estimate the lines each section prints: its shown items, a title
 * line, and a spacer. SocHx, FH and ROS list every field, even a negative
 * one, so only the fields with something to display count.
 */
final readonly class PmsfhLineCount
{
    /**
     * @param int $total lines for every counted section, titles and spacers included
     * @param array<string, int> $sections each section's shown items plus its title line
     */
    private function __construct(public int $total, public array $sections)
    {
    }

    /**
     * @param array<string, array<array-key, mixed>> $pmsfh the sections from build_PMSFH()
     * @param list<string> $skip sections the caller doesn't print
     */
    public static function count(array $pmsfh, array $skip = []): self
    {
        $total = 0;
        $sections = [];
        foreach ($pmsfh as $section => $items) {
            if (in_array($section, $skip, true)) {
                continue;
            }
            $shown = count(array_filter(
                $items,
                static fn(mixed $item): bool => self::isShown($section, $item),
            ));
            $sections[$section] = $shown + 1;
            $total += $shown + 2;
        }
        return new self($total, $sections);
    }

    private static function isShown(string $section, mixed $item): bool
    {
        $display = is_array($item) ? ($item['display'] ?? '') : '';
        return match ($section) {
            'ROS', 'FH' => $display !== '',
            'SOCH' => $display !== '' && $display !== 'not_applicable',
            default => true,
        };
    }
}
