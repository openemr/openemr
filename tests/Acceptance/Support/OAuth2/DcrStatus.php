<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Acceptance\Support\OAuth2;

use OpenEMR\Tests\Acceptance\Support\AcceptanceContext;

/**
 * The HTTP status a successful dynamic client registration (DCR)
 * should return on the artifact under test.
 *
 * openemr/openemr#15449 switched DCR from 200 to 201 Created, per
 * RFC 7591 §3.2.1, starting with 8.6.0. Acceptance cells boot both
 * already-released artifacts (which return 200) and current branch
 * code (which returns 201), and `tests/Acceptance/**` is synced to
 * the rel branches, so the expectation follows the artifact's version.
 * Runs with no expected version (docker floating tags) accept either.
 *
 * From 8.6.0 on this still accepts 200 too, for now. Docker acceptance
 * on PRs boots the published `next` image, and that image was built
 * before #15449, because the old strict-200 assertion failed master's
 * nightly docker gate from 2026-11-25 on. Once a nightly build has
 * published a `next` that returns 201, narrow that branch to [201].
 */
final class DcrStatus
{
    /**
     * First release whose DCR endpoint returns 201 Created.
     */
    public const FIRST_201_VERSION = '8.6.0';

    /**
     * @return list<int> the statuses a successful DCR may return
     */
    public static function expected(): array
    {
        if (!AcceptanceContext::hasExpectedVersion()) {
            return [200, 201];
        }
        if (version_compare(AcceptanceContext::expectedVersion(), self::FIRST_201_VERSION, '>=')) {
            return [200, 201];
        }
        return [200];
    }

    /**
     * Failure-message fragment naming what was expected and why.
     */
    public static function describe(): string
    {
        if (!AcceptanceContext::hasExpectedVersion()) {
            return 'DCR should return 200 or 201 (no expected version set, so either is accepted)';
        }
        $version = AcceptanceContext::expectedVersion();
        if (self::expected() === [200]) {
            return sprintf(
                'DCR should return 200 on %s (pre-RFC 7591 behavior, before %s; see openemr/openemr#15449)',
                $version,
                self::FIRST_201_VERSION,
            );
        }
        return sprintf(
            'DCR should return 201 on %s (RFC 7591 §3.2.1, from %s; see openemr/openemr#15449), or 200 until the published next image is rebuilt',
            $version,
            self::FIRST_201_VERSION,
        );
    }
}
