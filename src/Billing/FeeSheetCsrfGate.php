<?php

/**
 * Decides which fee sheet POSTs must carry a valid CSRF token.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use Symfony\Component\HttpFoundation\InputBag;

final class FeeSheetCsrfGate
{
    /**
     * Any one of these fields makes interface/forms/fee_sheet/new.php write to
     * the database. pricelevel updates the patient's default price level.
     */
    private const STATE_CHANGING_FIELDS = [
        'bn_save',
        'bn_save_close',
        'bn_save_stay',
        'bn_reopen',
        'form_reopen',
        'pricelevel',
    ];

    /**
     * A refresh that carries none of the state-changing fields changes nothing
     * and needs no token.
     *
     * @param InputBag<string|int|float|bool|null> $post
     */
    public static function requiresToken(InputBag $post): bool
    {
        foreach (self::STATE_CHANGING_FIELDS as $field) {
            if ($post->has($field)) {
                return true;
            }
        }
        return $post->has('running_as_ajax') && $post->has('dx_update');
    }
}
