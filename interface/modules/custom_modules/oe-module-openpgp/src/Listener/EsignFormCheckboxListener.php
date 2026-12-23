<?php

/**
 * Appends the optional OpenPGP e-sign checkbox when the user has a server-side secret key.
 *
 * Unticked by default. Server mode only. Public-only keys cannot sign.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Listener;

use OpenEMR\Events\ESign\ESignFormRenderEvent;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Key\UserSigningKeyProviderInterface;

final readonly class EsignFormCheckboxListener
{
    public function __construct(
        private UserSigningKeyProviderInterface $userKeys,
    ) {
    }

    public function __invoke(ESignFormRenderEvent $event): void
    {
        $userId = $event->getUserId();
        $uid = is_int($userId) ? $userId : (ctype_digit($userId) ? (int) $userId : 0);
        if ($uid <= 0) {
            return;
        }
        try {
            if ($this->userKeys->getUserKey($uid) === null) {
                return;
            }
        } catch (OpenPgpCryptoException) {
            return;
        }
        $field = EsignSignedListener::REQUEST_FIELD;
        $event->appendHtml(
            '<div class="esign-signature-form-element form-group">'
            . '<label for="' . attr($field) . '">'
            . xlt('Also sign with my OpenPGP key')
            . '</label> '
            . '<input type="checkbox" id="' . attr($field) . '" name="' . attr($field) . '" value="1" />'
            . '</div>'
        );
    }
}
