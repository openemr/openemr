<?php

/**
 * ControllerPopulateObjectTest
 *
 * Verifies the underscore-prefix guard in Controller::populate_object():
 * POST keys starting with "_" must not reach set__* methods on the model.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\library;

use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[BackupGlobals(true)]
final class ControllerPopulateObjectTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(\Controller::class)) {
            require_once __DIR__ . '/../../../../library/classes/Controller.class.php';
        }
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_POST = [];
    }

    /**
     * Controller extends Smarty; skip the template-engine constructor so this
     * stays an isolated unit test. populate_object() uses no instance state on
     * the hydration path.
     */
    private function controller(): \Controller
    {
        return new class extends \Controller {
            public function __construct()
            {
            }
        };
    }

    public function testUnderscorePrefixedKeyIsSkipped(): void
    {
        $model = new class {
            public bool $maliciousCalled = false;

            public function set__malicious($value): void
            {
                $this->maliciousCalled = true;
            }
        };

        $_POST = ['_malicious' => 'bad'];
        $this->controller()->populate_object($model);

        self::assertFalse($model->maliciousCalled, 'Underscore-prefixed POST keys must not reach set__* methods');
    }

    public function testNormalKeyIsStillApplied(): void
    {
        $model = new class {
            public string $pid = '';

            public function set_pid($value): void
            {
                $this->pid = (string) $value;
            }
        };

        $_POST = ['pid' => '42'];
        $this->controller()->populate_object($model);

        self::assertSame('42', $model->pid);
    }
}
