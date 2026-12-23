<?php

/**
 * OpenPGP module metadata.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

return [
    'name' => 'OpenPGP',
    'description' => 'Optional OpenPGP document signing, e-sign signatures, verification, and encrypted transfer.',
    'version' => '0.2.0',
    'author' => 'Supermagnum',
    'email' => 'krbjhvee@online.no',
    'license' => 'GPL-3.0',
    'require' => [
        'openemr' => '>=7.0.0',
    ],
    'tables' => [
        'openpgp_keys',
        'openpgp_signatures',
        'openpgp_transfers',
    ],
    'install' => [
        'sql' => 'sql/install.sql',
    ],
    'uninstall' => [
        'sql' => 'sql/uninstall.sql',
    ],
    // Audit tables are kept on uninstall. To destroy them deliberately:
    // sql/purge-audit-tables.sql (manual admin confirmation required).
];
