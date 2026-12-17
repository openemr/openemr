<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Billing;

use OpenEMR\Billing\Claim;
use Symfony\Contracts\EventDispatcher\Event;

/** Dispatched once per professional claim, before its 837P segments are written. */
final class ProfessionalClaimRenderEvent extends Event
{
    public const EVENT_NAME = 'billing.837p.before_render';

    private bool $cliaNumberRequested = false;

    public function __construct(private readonly Claim $claim)
    {
    }

    public function getClaim(): Claim
    {
        return $this->claim;
    }

    /** Include the billing facility's CLIA number when a payer requires it for this claim. */
    public function requestCliaNumber(): void
    {
        $this->cliaNumberRequested = true;
    }

    public function isCliaNumberRequested(): bool
    {
        return $this->cliaNumberRequested;
    }
}
