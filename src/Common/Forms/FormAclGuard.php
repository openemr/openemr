<?php

/**
 * Permission guard for encounter form entry points.
 *
 * load_form.php and view_form.php check a form's registry permission
 * (`registry.aco_spec`) before including its new.php or view.php, but every
 * form script is also reachable directly. Each entry point calls this guard
 * itself, so the check holds however the script is reached.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;

final class FormAclGuard
{
    /**
     * The levels that let a user add a form: the same levels the encounter's
     * form menu requires before it offers a form.
     */
    private const ADD_LEVELS = ['write', 'addonly'];

    /**
     * The level that lets a user change an existing form. addonly may add
     * entries but not modify them.
     */
    private const MODIFY_LEVEL = 'write';

    /**
     * Ends the request unless the user holds the form's permission at any
     * level, as load_form.php and view_form.php require.
     */
    public static function assertCanView(string $formDir): void
    {
        if (AclMain::aclCheckForm($formDir)) {
            return;
        }
        self::deny($formDir, 'view');
    }

    /**
     * Whether the user may add a form of this kind, for a page that offers to.
     */
    public static function mayAdd(string $formDir): bool
    {
        return AclMain::aclCheckForm($formDir, '', self::ADD_LEVELS);
    }

    /**
     * Ends the request unless the user may save this form: add a new one
     * (form id 0), or change an existing one.
     *
     * @param int $formId the form's row id in its own table; 0 for a new form
     */
    public static function assertCanSave(string $formDir, int $formId): void
    {
        if ($formId <= 0) {
            if (self::mayAdd($formDir)) {
                return;
            }
            self::deny($formDir, 'add');
        }
        if (AclMain::aclCheckForm($formDir, '', self::MODIFY_LEVEL)) {
            return;
        }
        self::deny($formDir, 'modify');
    }

    private static function deny(string $formDir, string $access): never
    {
        $entry = getRegistryEntryByDirectory($formDir, 'name');
        $name = is_array($entry) && is_string($entry['name'] ?? null) ? $entry['name'] : '';
        $title = $name === '' ? $formDir : xl_form_title($name);
        AccessDeniedHelper::denyWithTemplate(
            sprintf('ACL check failed for form %s (%s)', $formDir, $access),
            $title !== '' ? $title : $formDir,
        );
    }
}
