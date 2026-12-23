<?php

/**
 * Test double for VerifiedRecipientResolverInterface.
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

final class InMemoryVerifiedRecipientResolver implements VerifiedRecipientResolverInterface
{
    /** @var array<string, TransferRecipient> */
    private array $byEmail = [];

    public function add(string $email, TransferRecipient $recipient): void
    {
        $this->byEmail[strtolower(trim($email))] = $recipient;
    }

    public function findVerifiedByEmail(string $email): ?TransferRecipient
    {
        return $this->byEmail[strtolower(trim($email))] ?? null;
    }
}
