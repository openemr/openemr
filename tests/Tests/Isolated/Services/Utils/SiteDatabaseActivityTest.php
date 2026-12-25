<?php

/**
 * Checks that the upgrade page's statement summaries drop quoted names and
 * values.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Utils;

use OpenEMR\Services\Utils\SiteDatabaseActivity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SiteDatabaseActivityTest extends TestCase
{
    #[DataProvider('statements')]
    public function testSummarizeKeepsOnlyUppercaseWords(string $statement, string $summary): void
    {
        $this->assertSame($summary, SiteDatabaseActivity::summarize($statement));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function statements(): array
    {
        return [
            'keywords only' => ['ALTER TABLE', 'ALTER * TABLE'],
            'backquoted name' => ['ALTER TABLE `Patient_Data` ENGINE', 'ALTER * TABLE * ENGINE'],
            'single-quoted value' => ["UPDATE x SET fname = 'Ann' WHERE id = 1", 'UPDATE * SET * WHERE * '],
            'double-quoted value' => ['SELECT "Smith" AS lname', 'SELECT * AS * '],
            'lowercase and digits' => ['select 42', ' * '],
            'invalid UTF-8' => ['SELECT ' . chr(0xFF) . ' FROM', 'SELECT * FROM'],
        ];
    }
}
