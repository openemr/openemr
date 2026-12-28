<?php

/**
 * Isolated tests for the condition EncounterSensitivityFilter adds to a search.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use OpenEMR\Services\EncounterSensitivityFilter;
use OpenEMR\Services\Search\SearchFieldStatementResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EncounterSensitivityFilterTest extends TestCase
{
    /**
     * @return array<string, array{EncounterSensitivityFilter, string, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function filterProvider(): array
    {
        return [
            'no sensitivity held' => [
                EncounterSensitivityFilter::allowing(),
                "((fe.sensitivity IS NULL OR fe.sensitivity = ''))",
                [],
            ],
            'some sensitivities held' => [
                EncounterSensitivityFilter::allowing('normal', 'high'),
                "((fe.sensitivity IS NULL OR fe.sensitivity = '') OR (BINARY fe.sensitivity = ? OR BINARY fe.sensitivity = ?))",
                ['normal', 'high'],
            ],
            'every sensitivity allowed' => [
                EncounterSensitivityFilter::allowingAll(),
                "((fe.sensitivity IS NULL OR fe.sensitivity = '') OR (fe.sensitivity IS NOT NULL AND fe.sensitivity != ''))",
                [],
            ],
        ];
    }

    /**
     * @param list<string> $bound
     */
    #[Test]
    #[DataProvider('filterProvider')]
    public function itLimitsTheColumnToWhatTheUserMayOpen(EncounterSensitivityFilter $filter, string $sql, array $bound): void
    {
        $fragment = SearchFieldStatementResolver::getStatementForSearchField($filter->searchField('fe.sensitivity'));

        $this->assertSame($sql, $fragment->getFragment());
        $this->assertSame($bound, $fragment->getBoundValues());
    }
}
