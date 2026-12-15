<?php

/**
 * The statements menu path must not include the web root.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\LBF;

use OpenEMR\Services\LBF\Bootstrap;
use PHPUnit\Framework\TestCase;

class BootstrapMenuPathTest extends TestCase
{
    public function testMenuPathOmitsTheWebRoot(): void
    {
        $this->assertSame(
            '/interface/forms/LBF/new.php?statement=generate',
            Bootstrap::menuPath('generate'),
        );
    }
}
