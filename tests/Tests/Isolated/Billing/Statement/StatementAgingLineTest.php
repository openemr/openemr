<?php

/**
 * Every aging bucket of an HTML patient statement prints its own balance.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    qelr <80765395+qelr@users.noreply.github.com>
 * @copyright Copyright (c) 2026 qelr <80765395+qelr@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\Statement;

use OpenEMR\Billing\Statement\StatementAgingLine;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class StatementAgingLineTest extends TestCase
{
    private bool $translationDisabled;

    protected function setUp(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $this->translationDisabled = $globals->getBoolean('disable_translation');
        $globals->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('disable_translation', $this->translationDisabled);
    }

    public function testEachBucketPrintsItsBalance(): void
    {
        $this->assertSame(
            'Current: 10.00 | 31-60: 100.00 | 61-90: 20.50 | Over 90: 3.00',
            StatementAgingLine::format([10.0, 100.0, 20.5, 3]),
        );
    }
}
