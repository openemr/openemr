<?php

/**
 * Narrows patient access using Web of Trust. RBAC remains the authority:
 * a denied role check is never overridden except recorded break-glass, and
 * break-glass still requires the caller to have invoked it explicitly.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Wot;

use DateTimeImmutable;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
use OpenEMR\Modules\OpenPgp\Smartcard\UserFingerprintLookupInterface;
use OpenEMR\Modules\OpenPgp\Smartcard\UserSecurityStoreInterface;

final class WotAccessService
{
    public function __construct(
        private readonly OpenPgpModuleSettings $settings,
        private readonly WotStoreInterface $store,
        private readonly WotPolicyEngine $engine,
        private readonly UserFingerprintLookupInterface $fingerprints,
        private readonly UserSecurityStoreInterface $users,
    ) {
    }

    public function decide(
        int $userId,
        int $pid,
        bool $rbacAllowed,
        DateTimeImmutable $now,
        string $reason = 'patient view',
    ): AccessDecision {
        if (!$this->settings->isWotEnabled()) {
            $decision = new AccessDecision(
                $rbacAllowed,
                $rbacAllowed ? TrustLevel::AnchorSigned : TrustLevel::RbacDenied,
                '',
                null,
                $rbacAllowed ? 'wot disabled' : 'rbac denied',
            );
            return $decision;
        }

        if (!$rbacAllowed) {
            $decision = new AccessDecision(false, TrustLevel::RbacDenied, '', null, 'rbac denied');
            $this->store->logAccess($userId, $pid, $decision);
            return $decision;
        }

        $prefs = $this->users->get($userId);
        if ($prefs->wotRevoked) {
            $decision = new AccessDecision(false, TrustLevel::Revoked, '', null, 'wot access revoked');
            $this->store->logAccess($userId, $pid, $decision);
            return $decision;
        }

        if ($this->store->hasBreakGlass($userId, $pid)) {
            $decision = new AccessDecision(
                true,
                TrustLevel::BreakGlass,
                '',
                null,
                'break-glass: ' . $reason,
                true,
            );
            $this->store->logAccess($userId, $pid, $decision);
            return $decision;
        }

        $path = $this->engine->pathFor(
            $this->store->anchors(),
            $this->store->certifications(),
            $this->fingerprints->fingerprintsForUser($userId),
            $this->store->policy(),
            $now,
            $this->settings->getWotMaxHops(),
        );

        [$allowed, $finalReason] = match ($path->level) {
            TrustLevel::AnchorSigned => [true, 'anchor-signed role scope'],
            TrustLevel::OneHop => $this->store->hasPatientGrant($userId, $pid, $now)
                ? [true, 'one-hop named patient consultation']
                : [false, 'one-hop requires named patient grant'],
            TrustLevel::TwoHops => (
                ($prefs->twoHopVerified || !$this->store->policy()->requireTwoHopVerification)
                && $this->store->hasPatientGrant($userId, $pid, $now)
            )
                ? [true, 'two-hop verified consultation']
                : [false, 'two-hop requires recorded verification and named patient'],
            TrustLevel::Unknown, TrustLevel::BreakGlass, TrustLevel::Revoked, TrustLevel::RbacDenied
                => [false, 'unknown trust path'],
        };

        $decision = new AccessDecision(
            $allowed,
            $path->level,
            $path->pathString(),
            $path->supervisor,
            $finalReason,
        );
        $this->store->logAccess($userId, $pid, $decision);
        return $decision;
    }

    /**
     * Patient IDs visible in finder lists. Null means no extra narrowing.
     *
     * @return list<int>|null
     */
    public function visiblePatientIds(int $userId, bool $rbacAllowed, DateTimeImmutable $now): ?array
    {
        if (!$this->settings->isWotEnabled() || !$rbacAllowed) {
            return $rbacAllowed ? null : [];
        }
        $prefs = $this->users->get($userId);
        if ($prefs->wotRevoked) {
            return [];
        }
        $path = $this->engine->pathFor(
            $this->store->anchors(),
            $this->store->certifications(),
            $this->fingerprints->fingerprintsForUser($userId),
            $this->store->policy(),
            $now,
            $this->settings->getWotMaxHops(),
        );
        $glass = $this->store->breakGlassPatientIds($userId);
        if ($path->level === TrustLevel::AnchorSigned) {
            return null;
        }
        if ($path->level === TrustLevel::OneHop) {
            return array_values(array_unique([...$this->store->grantedPatientIds($userId, $now), ...$glass]));
        }
        if ($path->level === TrustLevel::TwoHops) {
            if ($prefs->twoHopVerified || !$this->store->policy()->requireTwoHopVerification) {
                return array_values(array_unique([...$this->store->grantedPatientIds($userId, $now), ...$glass]));
            }
            return $glass;
        }
        return $glass;
    }

    public function breakGlass(int $userId, int $pid, string $reason): AccessDecision
    {
        $this->store->recordBreakGlass($userId, $pid, $reason);
        $decision = new AccessDecision(
            true,
            TrustLevel::BreakGlass,
            '',
            null,
            'break-glass: ' . $reason,
            true,
        );
        $this->store->logAccess($userId, $pid, $decision);
        return $decision;
    }
}
