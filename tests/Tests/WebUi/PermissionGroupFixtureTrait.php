<?php

/**
 * HTTP-only fixture for permission tests: a user in a new ACL group that holds only the named
 * permissions. Use it with SensitiveEncounterFixtureTrait, which signs in and adds the user. The
 * groups are removed after each test; the users cannot be deleted over HTTP and stay.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use Symfony\Component\DomCrawler\Crawler;

trait PermissionGroupFixtureTrait
{
    private const ACL_ADMIN = '/library/ajax/adminacl_ajax.php';

    /**
     * ACL groups added this run, as [title, return value].
     *
     * @var list<array{string, string}>
     */
    private static array $permissionGroups = [];

    /**
     * Adds a user whose only permissions are these, at this return value, and returns the username.
     *
     * @param list<string> $permissions ACO titles, as the ACL administration page lists them
     */
    private function addUserHolding(Client $admin, string $token, string $returnValue, array $permissions): string
    {
        $title = 'Fixture ' . self::letters();
        $fields = ['csrf_token_form' => $token, 'name' => $title, 'title' => $title, 'return_value' => $returnValue];
        $acl = fn(array $more): string => (string)$admin->post($this->baseUrl . self::ACL_ADMIN, [
            'form_params' => $more + $fields,
        ])->getBody();

        $added = $acl([
            'control' => 'acl',
            'action' => 'add',
            'identifier' => str_replace(' ', '', strtolower($title)),
            'description' => 'Fixture group',
        ]);
        $this->assertStringContainsString('SUCCESS', $added, 'group added');
        self::$permissionGroups[] = [$title, $returnValue];

        $listing = new Crawler();
        $listing->addXmlContent($acl(['control' => 'aco', 'action' => 'list']));
        $ids = [];
        foreach ($permissions as $permission) {
            $id = $listing->filterXPath(sprintf('//*[title="%s"]/id', $permission));
            $this->assertCount(1, $id, $permission . ' listed');
            $ids[] = $id->text();
        }
        $acl(['control' => 'aco', 'action' => 'add', 'selection' => $ids]);

        return $this->addUser($admin, $token, $title);
    }

    private function removePermissionGroups(): void
    {
        if (self::$permissionGroups === []) {
            // @codeCoverageIgnoreStart
            // Defensive — only a test that stops before it adds a group gets here.
            return;
            // @codeCoverageIgnoreEnd
        }
        [$admin, $token] = $this->signIn('admin', 'pass');
        foreach (self::$permissionGroups as [$title, $returnValue]) {
            $admin->post($this->baseUrl . self::ACL_ADMIN, ['form_params' => [
                'csrf_token_form' => $token,
                'control' => 'acl',
                'action' => 'remove',
                'title' => $title,
                'return_value' => $returnValue,
            ]]);
        }
        self::$permissionGroups = [];
    }
}
