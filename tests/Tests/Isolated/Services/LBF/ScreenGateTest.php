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
    use OpenEMR\Services\LBF\LayoutCatalog;
    use OpenEMR\Services\LBF\LbfReader;
    use OpenEMR\Services\LBF\LbfWriter;
    use OpenEMR\Services\LBF\StatementRepository;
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

        /**
         * Own-note write does not save another author's encounter.
         */
        public function testGenerateRefusesAnotherAuthorsEncounter(): void
        {
            $writer = new class extends LbfWriter {
                public int $writes = 0;

                public function apply(int $instanceId, array $newValues, array $oldValues, array $actions): void
                {
                    $this->writes++;
                }
            };
            $catalog = new class extends LayoutCatalog {
                public function listLbfForms(): array
                {
                    return [['form_id' => 'LBFecho', 'title' => 'Echo']];
                }

                public function isActiveLbfForm(string $formId): bool
                {
                    return $formId === 'LBFecho';
                }

                public function fieldMeta(string $formId): array
                {
                    return ['summary' => [
                        'data_type' => 3,
                        'title' => 'Summary',
                        'list_id' => '',
                        'seq' => 1,
                        'group_id' => '1',
                        'source' => 'F',
                        'edit_options' => '',
                        'max_length' => 0,
                    ]];
                }

                public function paragraphField(string $formId): string
                {
                    return 'summary';
                }

                public function acoSpec(string $formId): string
                {
                    return '';
                }
            };
            $rules = new class extends StatementRepository {
                public function formIdsWithRules(): array
                {
                    return ['LBFecho'];
                }

                public function rulesForForm(string $formId, bool $enabledOnly = true): array
                {
                    return [];
                }
            };
            $reader = new class extends LbfReader {
                public function encountersForPatient(int $pid, array $formIds): array
                {
                    return [[
                        'formdir' => 'LBFecho',
                        'encounter' => 4,
                        'sensitivity' => '',
                        'encounter_user' => 'other',
                        'pc_catid' => 0,
                    ]];
                }

                public function instancesForPatient(string $formId, int $pid): array
                {
                    return [[
                        'instance_id' => 8,
                        'encounter' => 4,
                        'date' => '',
                        'reason' => '',
                        'form_name' => 'Echo',
                        'sensitivity' => '',
                        'encounter_user' => 'other',
                        'pc_catid' => 0,
                    ]];
                }

                public function instanceRow(int $instanceId, string $formDir): ?array
                {
                    return [
                        'id' => 3,
                        'pid' => 9,
                        'encounter' => 4,
                        'formdir' => 'LBFecho',
                        'form_id' => 8,
                        'date' => '',
                    ];
                }

                public function encounterOwnedBy(int $pid, int $encounter): bool
                {
                    return true;
                }

                public function encounterPolicy(int $pid, int $encounter): ?array
                {
                    return [
                        'sensitivity' => '',
                        'encounter_user' => 'other',
                        'pc_catid' => 0,
                    ];
                }

                public function readValues(int $instanceId): array
                {
                    return ['summary' => ''];
                }

                public function patientSex(int $pid): string
                {
                    return '';
                }

                public function signatureIsLock(int $tid, string $table): bool
                {
                    return false;
                }
            };
            $twig = $this->createMock(\Twig\Environment::class);
            $seen = [];
            $twig->method('render')->willReturnCallback(
                static function (string $name, array $context) use (&$seen): string {
                    $seen = $context;
                    return 'rendered';
                }
            );
            $bootstrap = $this->createMock(Bootstrap::class);
            $bootstrap->method('getTwig')->willReturn($twig);
            $access = new ScreenAccess(
                allows: static function (string $section, string $value, string $user, string $permission): bool {
                    if ($section === 'encounters' && $value === 'notes' && $permission === '') {
                        return true;
                    }
                    if ($section === 'encounters' && $value === 'notes_a' && $permission === '') {
                        return true;
                    }
                    if ($section === 'encounters' && $value === 'notes' && $permission === 'write') {
                        return true;
                    }
                    return false;
                },
                csrf: static fn (int $type): bool => true,
            );
            $request = Request::create('/interface/forms/LBF/new.php', 'POST', [
                'generate' => '1',
                'form_id' => 'LBFecho',
                'pid' => '9',
                'instance_id' => '8',
                'paragraph_field' => 'summary',
                'paragraph_text' => 'Kept.',
                'after' => '',
            ]);
            $this->capture(function () use ($bootstrap, $access, $catalog, $rules, $reader, $writer, $request): void {
                $controller = new GenerateController($bootstrap, $access, $catalog, $rules, $reader, $writer);
                $controller->handle($request);
            });
            $this->assertSame(0, $writer->writes);
            $this->assertSame('Access Denied', $seen['error'] ?? '');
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
