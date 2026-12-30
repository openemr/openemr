<?php

/**
 * Saves the Force Password Change checkbox and any password reset from an
 * Edit User post (interface/usergroup/usergroup_admin.php).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\User;

use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\ForcedPasswordChange;
use Symfony\Component\HttpFoundation\InputBag;

final class EditUserPasswordSave
{
    /**
     * @param InputBag<string> $post the Edit User form as posted
     * @return ?string the reset's error message, or null when nothing failed
     */
    public static function save(InputBag $post, ?int $editorUserId, AuthUtils $authUtils): ?string
    {
        $userId = $post->getInt('id');
        // A new password counts as a reset even without the administrator's password. updatePassword() then
        // refuses it, and the save writes no checkbox on its own.
        $withReset = $post->getString('clearPass') !== '';
        $choice = EditUserAccountFlags::canRequireNewPassword($userId, $editorUserId)
            ? ForcedPasswordChange::editUserChoice(
                $post->getString('force_new_password_shown'),
                $post->getString('force_new_password'),
                $withReset
            )
            : null;
        if (!$withReset) {
            if ($choice !== null && !ForcedPasswordChange::setRequiredFor($userId, $choice, $post->getString('force_new_password_for'))) {
                return xl('The password changed after this form was opened, so Force Password Change was not saved. Open the user again to set it.');
            }
            return null;
        }

        if ($choice !== null) {
            // The reset writes the requirement with the new password, so a refused reset changes neither.
            $authUtils->requireNewPasswordAfterReset($choice);
        }
        $adminPass = $post->getString('adminPass');
        $newPass = $post->getString('clearPass');
        if ($authUtils->updatePassword($editorUserId, $userId, $adminPass, $newPass)) {
            return null;
        }
        return $authUtils->getErrorMessage();
    }
}
