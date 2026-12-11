<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc;

use OpenEMR\Common\Auth\Oidc\OidcOnlyLoginReconciler;
use OpenEMR\Common\Auth\Oidc\OidcReadiness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OidcOnlyLoginReconcilerIsolatedTest extends TestCase
{
    #[Test]
    #[DataProvider('readinessStates')]
    public function forcesOffOnlyWhenOidcOnlyLoginDefinitelyCannotTakeEffect(
        OidcReadiness $readiness,
        bool $oidcEnabled,
        bool $forcesOff,
    ): void {
        self::assertSame($forcesOff, OidcOnlyLoginReconciler::forcesOff($readiness, $oidcEnabled));
    }

    /**
     * @return array<string, array{OidcReadiness, bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function readinessStates(): array
    {
        return [
            'ready, OIDC on' => [OidcReadiness::Ready, true, false],
            'ready, OIDC off' => [OidcReadiness::Ready, false, true],
            'not ready, OIDC on' => [OidcReadiness::NotReady, true, true],
            'not ready, OIDC off' => [OidcReadiness::NotReady, false, true],
            'no provider, OIDC on' => [OidcReadiness::NoProvider, true, false],
            'no provider, OIDC off' => [OidcReadiness::NoProvider, false, false],
            'probe failed, OIDC on' => [OidcReadiness::ProbeFailed, true, false],
            'probe failed, OIDC off' => [OidcReadiness::ProbeFailed, false, false],
        ];
    }
}
