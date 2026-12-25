<?php

/**
 * SignedInUser: reading the session's user id as an int.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use OpenEMR\Common\Auth\SignedInUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class SignedInUserTest extends TestCase
{
    #[DataProvider('idCases')]
    public function testId(mixed $stored, ?int $expected): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('authUserID', $stored);
        $this->assertSame($expected, SignedInUser::id($session));
    }

    public function testASessionWithNoUserHasNoId(): void
    {
        $this->assertNull(SignedInUser::id(new Session(new MockArraySessionStorage())));
    }

    /**
     * @return array<string, array{mixed, ?int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function idCases(): array
    {
        return [
            'integer' => [7, 7],
            'digit string' => ['42', 42],
            'zero' => [0, null],
            'string zero' => ['0', null],
            'negative' => [-3, null],
            'leading zero' => ['07', null],
            'decimal string' => ['1.5', null],
            'exponent string' => ['1e3', null],
            'empty string' => ['', null],
            'null' => [null, null],
            'float' => [3.0, null],
        ];
    }
}
