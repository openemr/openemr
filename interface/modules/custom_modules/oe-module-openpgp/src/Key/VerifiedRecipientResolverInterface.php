<?php

/**
 * Resolves a verified OpenPGP recipient key for a destination email address.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Key;

use OpenEMR\Modules\OpenPgp\Transfer\TransferRecipient;

interface VerifiedRecipientResolverInterface
{
    public function findVerifiedByEmail(string $email): ?TransferRecipient;
}
