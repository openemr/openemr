<?php

/**
 * Marks e-sign verify failed when an OpenPGP signature is invalid.
 * Never upgrades a failed built-in verify to success.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Listener;

use OpenEMR\Events\ESign\ESignVerifyEvent;
use OpenEMR\Modules\OpenPgp\Signature\SignatureVerifierService;
use OpenEMR\Modules\OpenPgp\Signature\VerificationStatus;

final class EsignVerifyListener
{
    /** @var callable(int|string, string): list<array{signatureId: int, payload: string}> */
    private $openPgpTargets;

    /**
     * @param callable(int|string $tableId, string $tableName): list<array{signatureId: int, payload: string}> $openPgpTargets
     *        Returns OpenPGP e-sign targets for the table (empty = not signed).
     */
    public function __construct(
        private readonly SignatureVerifierService $verifier,
        callable $openPgpTargets,
    ) {
        $this->openPgpTargets = $openPgpTargets;
    }

    public function __invoke(ESignVerifyEvent $event): void
    {
        $targets = ($this->openPgpTargets)($event->getTableId(), $event->getTableName());
        if ($targets === []) {
            // No OpenPGP signature: leave built-in result alone (neutral "not signed").
            return;
        }
        foreach ($targets as $target) {
            $status = $this->verifier->statusForEsign($target['signatureId'], $target['payload']);
            if ($status === VerificationStatus::Failed) {
                $event->markInvalid();
                return;
            }
        }
    }
}
