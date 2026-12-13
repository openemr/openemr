<?php

/**
 * Address lines returned when an Eye Exam provider changes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

final class ProviderAddress
{
    /**
     * @param array<mixed>|false $provider
     */
    public static function format(array|false $provider): string
    {
        if ($provider === false) {
            return '';
        }

        $field = static fn(string $key): string => is_string($provider[$key] ?? null) ? $provider[$key] : '';
        $organization = $field('organization');

        return ($organization === '' ? '' : $organization . '<br />')
            . $field('street') . '<br />'
            . $field('city') . ', ' . $field('state') . '  ' . $field('zip') . '<br />';
    }
}
