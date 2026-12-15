<?php

/**
 * Denied statement screens stop before they read a layout or a chart.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF\Controller {
    if (!function_exists(__NAMESPACE__ . '\\xl')) {
        function xl(string $constant): string
        {
            return $constant;
        }
    }
}

namespace OpenEMR\Services\LBF {
    if (!function_exists(__NAMESPACE__ . '\\xl')) {
        function xl(string $constant): string
        {
            return $constant;
        }
    }
}

namespace OpenEMR\Tests\Isolated\Services\LBF {

    use OpenEMR\Events\Encounter\EncounterFormsListRenderEvent;
    use OpenEMR\Services\LBF\Bootstrap;
    use OpenEMR\Services\LBF\Controller\AdminController;
    use OpenEMR\Services\LBF\Controller\GenerateController;
    use OpenEMR\Services\LBF\EncounterToolbar;
    use OpenEMR\Services\LBF\OpenForm;
    use OpenEMR\Services\LBF\ScreenAccess;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\HttpFoundation\Request;

    final class ScreenGateTest extends TestCase
    {
        /**
         * A user without encounter notes never reaches the generate page.
         */
        public function testGenerateRefusesWithoutNotes(): void
        {
            $body = $this->capture(function (): void {
                $controller = new GenerateController(
                    $this->createMock(Bootstrap::class),
                    $this->deny()
                );
                $controller->handle(Request::create('/interface/forms/LBF/new.php', 'GET'));
            });
            $this->assertSame('Access Denied', $body);
        }

        /**
         * A generate save with a bad token never reaches the layout.
         */
        public function testGenerateRefusesABadToken(): void
        {
            $bootstrap = $this->createMock(Bootstrap::class);
            $bootstrap->expects($this->never())->method('getTwig');
            $body = $this->capture(function () use ($bootstrap): void {
                $controller = new GenerateController($bootstrap, $this->allowViewFailToken());
                $controller->run(Request::create('/interface/forms/LBF/new.php', 'POST'));
            });
            $this->assertSame('Invalid CSRF token', $body);
        }

        /**
         * A user who is not an administrator never reaches the rules editor.
         */
        public function testAdminRefusesWithoutSuper(): void
        {
            $body = $this->capture(function (): void {
                $controller = new AdminController(
                    $this->createMock(Bootstrap::class),
                    $this->deny()
                );
                $controller->handle(Request::create('/interface/forms/LBF/new.php', 'GET'));
            });
            $this->assertSame('Access Denied', $body);
        }

        /**
         * A rules save with a bad token never reaches the layout.
         */
        public function testAdminRefusesABadToken(): void
        {
            $bootstrap = $this->createMock(Bootstrap::class);
            $bootstrap->expects($this->never())->method('getTwig');
            $body = $this->capture(function () use ($bootstrap): void {
                $controller = new AdminController($bootstrap, $this->allowViewFailToken());
                $controller->run(Request::create('/interface/forms/LBF/new.php', 'POST'));
            });
            $this->assertSame('Invalid CSRF token', $body);
        }

        /**
         * Opening a form with a bad token never reads the instance.
         */
        public function testOpenRefusesABadToken(): void
        {
            $body = $this->capture(function (): void {
                $form = new OpenForm(new ScreenAccess(
                    allows: static fn (string $section, string $value, string $user, string $permission): bool => true,
                    csrf: static fn (int $type): bool => false,
                ));
                $form->run(Request::create('/interface/forms/LBF/new.php', 'GET'));
            });
            $this->assertSame('Authentication Error', $body);
        }

        /**
         * The encounter list adds no button when notes are not allowed.
         */
        public function testToolbarAddsNothingWithoutNotes(): void
        {
            $event = new EncounterFormsListRenderEvent(encounter: 4, pid: 9);
            $toolbar = new EncounterToolbar($this->deny());
            $toolbar->onFormsListRender($event);
            $this->assertSame('', $event->getMarkup());
        }

        private function deny(): ScreenAccess
        {
            return new ScreenAccess(
                allows: static fn (string $section, string $value, string $user, string $permission): bool => false,
                csrf: static fn (int $type): bool => true,
            );
        }

        private function allowViewFailToken(): ScreenAccess
        {
            return new ScreenAccess(
                allows: static fn (string $section, string $value, string $user, string $permission): bool => $permission === '',
                csrf: static fn (int $type): bool => false,
            );
        }

        /**
         * @param callable(): void $run
         */
        private function capture(callable $run): string
        {
            ob_start();
            try {
                $run();
            } finally {
                $body = ob_get_clean();
            }

            return is_string($body) ? $body : '';
        }
    }
}
