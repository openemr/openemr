<?php

/**
 * Names of installed modules reach the menu as plain text, because the menu escapes labels when it shows them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\Application;

use Application\Listener\ModuleMenuSubscriber;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Menu\MenuEvent;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ModuleMenuSubscriberTest extends TestCase
{
    private const USER_ID = 1;
    private const SECTION_ID = 990700;
    private const SECTION = 'menulabeltest';

    private mixed $savedUserId = null;

    protected function setUp(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->savedUserId = $session->get('authUserID');
        $session->set('authUserID', self::USER_ID);

        QueryUtils::sqlStatementThrowException(
            'INSERT INTO module_acl_sections (section_id, section_name, parent_section, section_identifier, module_id) VALUES (?, ?, 0, ?, 0)',
            [self::SECTION_ID, self::SECTION, self::SECTION]
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO module_acl_user_settings (module_id, user_id, section_id, allowed) VALUES (0, ?, ?, 1)',
            [self::USER_ID, self::SECTION_ID]
        );
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM modules_hooks_settings WHERE enabled_hooks = ?', [self::SECTION]);
        QueryUtils::sqlStatementThrowException('DELETE FROM modules_settings WHERE obj_name = ?', [self::SECTION]);
        QueryUtils::sqlStatementThrowException('DELETE FROM modules WHERE mod_directory = ?', [self::SECTION]);
        QueryUtils::sqlStatementThrowException('DELETE FROM module_acl_user_settings WHERE section_id = ?', [self::SECTION_ID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM module_acl_sections WHERE section_id = ?', [self::SECTION_ID]);
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        if ($this->savedUserId === null) {
            $session->remove('authUserID');
        } else {
            $session->set('authUserID', $this->savedUserId);
        }
    }

    #[Test]
    public function aModuleWithoutHooksKeepsItsPlainName(): void
    {
        self::addModule('Labs & <Imaging>');

        self::assertContains('Labs & <Imaging>', self::labels('modimg'));
    }

    #[Test]
    public function aModuleWithAModulesHookKeepsItsPlainNames(): void
    {
        self::addHook(self::addModule('Labs & <Imaging>'), 'modules', 'Orders & <Results>');

        $labels = self::labels('modimg');

        self::assertContains('Labs & <Imaging>', $labels);
        self::assertContains('Orders & <Results>', $labels);
    }

    #[Test]
    public function aModuleWithAReportsHookKeepsItsPlainNames(): void
    {
        self::addHook(self::addModule('Labs & <Imaging>'), 'reports', 'Orders & <Results>');

        $labels = self::labels('repimg');

        self::assertContains('Labs & <Imaging>', $labels);
        self::assertContains('Orders & <Results>', $labels);
    }

    private static function addModule(string $name): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO modules (mod_name, mod_directory, mod_active, mod_ui_name, mod_nick_name, directory, date, sql_run, type, sql_version, acl_version)'
            . " VALUES (?, ?, 1, ?, ?, '', NOW(), 1, 0, '0', '')",
            [$name, self::SECTION, $name, $name]
        );
    }

    private static function addHook(int $moduleId, string $attachedTo, string $menuName): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO modules_settings (mod_id, fld_type, obj_name, menu_name, path) VALUES (?, 3, ?, ?, ?)',
            [$moduleId, self::SECTION, $menuName, 'index.php']
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO modules_hooks_settings (mod_id, enabled_hooks, attached_to) VALUES (?, ?, ?)',
            [$moduleId, self::SECTION, $attachedTo]
        );
    }

    /**
     * @return list<string> the labels the subscriber adds under a top-level menu, at every level
     */
    private static function labels(string $menuId): array
    {
        $menu = (object) ['menu_id' => $menuId, 'children' => []];
        (new ModuleMenuSubscriber())->onMenuUpdate(new MenuEvent([$menu]));

        return self::collect($menu->children);
    }

    /**
     * @param array<mixed> $items
     * @return list<string>
     */
    private static function collect(array $items): array
    {
        $labels = [];
        foreach ($items as $item) {
            self::assertInstanceOf(\stdClass::class, $item);
            self::assertIsString($item->label);
            $labels[] = $item->label;
            if (isset($item->children) && is_array($item->children)) {
                array_push($labels, ...self::collect($item->children));
            }
        }

        return $labels;
    }
}
