<?php

/**
 * Turns a module on for a web page test, and off again afterward. A test that uses it also uses
 * SensitiveEncounterFixtureTrait, which signs in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026-2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use Symfony\Component\DomCrawler\Crawler;

trait ModuleFixtureTrait
{
    private const MODULES = '/interface/modules/zend_modules/public';

    /**
     * IDs of the modules this test enabled.
     *
     * @var list<string>
     */
    private array $enabledModules = [];

    private function disableEnabledModules(): void
    {
        if ($this->enabledModules === []) {
            return;
        }
        [$admin] = $this->signIn('admin', 'pass');
        foreach ($this->enabledModules as $module) {
            $this->manageModule($admin, $module, 'disable');
        }
    }

    private function manageModule(Client $admin, string $module, string $action): void
    {
        $response = $admin->post($this->baseUrl . self::MODULES . '/Installer/manage', ['form_params' => [
            'modId' => $module, 'modAction' => $action, 'mod_enc_menu' => '', 'mod_nick_name' => '',
        ]]);
        $this->assertStringContainsStringIgnoringCase('success', (string)$response->getBody(), $action . ' module');
    }

    /**
     * Turns a module on, unless this page of it already answers.
     */
    private function enableModule(Client $admin, string $name, string $page): void
    {
        if ($admin->get($this->baseUrl . $page)->getStatusCode() === 200) {
            // @codeCoverageIgnoreStart
            // Defensive — only a site that already has the module on gets here.
            return;
            // @codeCoverageIgnoreEnd
        }
        $manager = new Crawler((string)$admin->get($this->baseUrl . self::MODULES . '/Installer/index')->getBody());
        $row = $manager->filterXPath(sprintf('//tr[@id and .//*[contains(normalize-space(text()), "%s")]]', $name));
        $this->assertGreaterThan(0, $row->count(), 'module listed');
        $module = (string)$row->first()->attr('id');
        $this->manageModule($admin, $module, 'install');
        $this->manageModule($admin, $module, 'enable');
        $this->enabledModules[] = $module;
    }
}
