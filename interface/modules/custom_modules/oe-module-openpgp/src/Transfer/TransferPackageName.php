<?php

/**
 * Neutral transfer package file names (no patient name, DOB, or ID).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

final class TransferPackageName
{
    public static function generate(): string
    {
        return 'oe-transfer-' . bin2hex(random_bytes(8)) . '.pgp';
    }

    /**
     * Neutral email subject/body — never includes patient identifiers.
     *
     * @return array{subject: string, body: string}
     */
    public static function emailCopy(): array
    {
        return [
            'subject' => 'Encrypted OpenEMR transfer package',
            'body' => "An encrypted OpenEMR transfer package is attached.\n"
                . "Open it with GnuPG or a compatible OpenPGP client.\n",
        ];
    }
}
