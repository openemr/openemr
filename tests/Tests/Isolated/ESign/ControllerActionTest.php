<?php

/**
 * The e-sign controller runs only its own actions, whatever method the request names.
 *
 * The ESign namespace is not PSR-4 autoloaded, so the controller is required directly, as in
 * RouterTest.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ESign;

use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ControllerActionTest extends TestCase
{
    protected function setUp(): void
    {
        $srcDir = dirname(__DIR__, 4) . '/library';
        $GLOBALS['srcdir'] = $srcDir;
        OEGlobalsBag::getInstance()->set('srcdir', $srcDir);
        require_once $srcDir . '/ESign/Abstract/Controller.php';
        require_once __DIR__ . '/RecordingController.php';
    }

    #[DataProvider('actions')]
    public function testRunsTheNamedAction(string $action): void
    {
        $controller = RecordingController::forMethod($action);

        $controller->run();

        $this->assertSame([$action], $controller->calls);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function actions(): array
    {
        return [
            'signature form' => ['esign_form_view'],
            'signature log' => ['esign_log_view'],
            'signing' => ['esign_form_submit'],
        ];
    }

    /** @param string|list<string> $method */
    #[DataProvider('otherMethods')]
    public function testRefusesAnythingElse(string|array $method): void
    {
        $controller = RecordingController::forMethod($method);

        try {
            $controller->run();
            // @codeCoverageIgnoreStart
            // Runs only if the endpoint fails to refuse the request.
            $this->fail('the request was not refused');
            // @codeCoverageIgnoreEnd
        } catch (\InvalidArgumentException) {
            $this->assertSame([], $controller->calls);
        }
    }

    /**
     * @return array<string, array{string|list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function otherMethods(): array
    {
        return [
            'a protected method' => ['protectedHelper'],
            'a public method that is not an action' => ['publicHelper'],
            'an action this controller lacks' => ['esign_is_encounter_locked'],
            'an unknown name' => ['no_such_action'],
            'no name' => [''],
            'a list' => [['esign_form_submit']],
        ];
    }
}
