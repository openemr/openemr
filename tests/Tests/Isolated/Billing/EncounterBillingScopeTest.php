<?php

/**
 * Isolated tests for EncounterBillingScope: reading the scope from the session
 * and parsing ids. The creator rule reads the database and is covered by the
 * services test BillingEncounterScopeTest.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\EncounterBillingScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('isolated')]
final class EncounterBillingScopeTest extends TestCase
{
    public function testScopeComesFromTheSession(): void
    {
        $scope = EncounterBillingScope::fromSession($this->session(['pid' => '42', 'encounter' => 7, 'authUser' => 'coder']));

        self::assertInstanceOf(EncounterBillingScope::class, $scope);
        self::assertSame(42, $scope->pid);
        self::assertSame(7, $scope->encounter);
        self::assertSame('coder', $scope->user);
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('incompleteSessions')]
    public function testIncompleteSessionHasNoScope(array $values): void
    {
        self::assertNull(EncounterBillingScope::fromSession($this->session($values)));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function incompleteSessions(): array
    {
        return [
            'no patient' => [['encounter' => 7, 'authUser' => 'coder']],
            'no encounter' => [['pid' => 42, 'authUser' => 'coder']],
            'encounter zero' => [['pid' => 42, 'encounter' => 0, 'authUser' => 'coder']],
            'no user' => [['pid' => 42, 'encounter' => 7]],
            'empty user' => [['pid' => 42, 'encounter' => 7, 'authUser' => '']],
        ];
    }

    #[DataProvider('ids')]
    public function testParseIdAcceptsOnlyPositiveWholeNumbers(mixed $value, ?int $expected): void
    {
        self::assertSame($expected, EncounterBillingScope::parseId($value));
    }

    /**
     * @return array<string, array{mixed, ?int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function ids(): array
    {
        return [
            'int' => [5, 5],
            'digit string' => ['17', 17],
            'zero' => ['0', null],
            'negative int' => [-3, null],
            'negative string' => ['-3', null],
            'decimal' => ['1.5', null],
            'exponent' => ['1e3', null],
            'empty' => ['', null],
            'null' => [null, null],
            'array' => [['5'], null],
        ];
    }

    public function testCodingAnyEncounterMayEditWithoutCheckingTheCreator(): void
    {
        $scope = EncounterBillingScope::fromSession($this->session(['pid' => 42, 'encounter' => 7, 'authUser' => 'coder']));

        self::assertInstanceOf(EncounterBillingScope::class, $scope);
        self::assertTrue($scope->mayEdit(true));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function session(array $values): Session
    {
        $session = new Session(new MockArraySessionStorage());
        foreach ($values as $key => $value) {
            $session->set($key, $value);
        }
        return $session;
    }
}
