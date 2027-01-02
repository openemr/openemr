<?php

/**
 * Checks that POSRef announces the deprecation of its state overrides.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Enum {

    // Stub the unqualified xl() that PlaceOfServiceEnum uses for its titles, in the enum's
    // namespace so PHP resolves to this before the global fallback. Guarded so the isolated
    // suite can share a process without collision.
    if (!function_exists('OpenEMR\\Common\\Enum\\xl')) {
        function xl(string $s): string
        {
            return $s;
        }
    }
}

namespace OpenEMR\Tests\Isolated\library\classes {

    use ErrorException;
    use OpenEMR\BC\Deprecation;
    use OpenEMR\BC\DeprecationMode;
    use OpenEMR\Billing\POSRef;
    use PHPUnit\Framework\TestCase;

    /**
     * @deprecated since 8.7.0; delete this test along with POSRef::state_overides() and the
     *             constructor's $state parameter.
     */
    final class POSRefDeprecationTest extends TestCase
    {
        private DeprecationMode $originalMode;

        protected function setUp(): void
        {
            $this->originalMode = Deprecation::$mode;
            Deprecation::$mode = DeprecationMode::Error;
        }

        protected function tearDown(): void
        {
            Deprecation::$mode = $this->originalMode;
        }

        public function testConstructorWithoutStateDoesNotEmit(): void
        {
            $posRef = new POSRef();

            self::assertNotSame([], $posRef->get_pos_ref());
        }

        public function testConstructorWithStateEmitsDeprecation(): void
        {
            $this->expectException(ErrorException::class);
            $this->expectExceptionMessage('Deprecated: Passing a state to POSRef is deprecated');

            new POSRef('CA');
        }

        public function testStateOveridesEmitsDeprecation(): void
        {
            $posRef = new POSRef();

            $this->expectException(ErrorException::class);
            $this->expectExceptionMessage('Deprecated: POSRef::state_overides() is deprecated');

            $posRef->state_overides('CA');
        }
    }
}
