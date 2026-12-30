<?php

/**
 * Isolated tests for LocalProviderListType
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Forms\Types;

use OpenEMR\Common\Forms\Types\LocalProviderListType;
use PHPUnit\Framework\TestCase;

final class LocalProviderListTypeTest extends TestCase
{
    public function testGetProviderListQueryReturnsTheQuerySet(): void
    {
        $type = new LocalProviderListType();
        $type->setProviderList([['id' => 1, 'fname' => 'Ada', 'lname' => 'Lovelace']]);
        $type->setProviderListQuery('SELECT id FROM users');

        self::assertSame('SELECT id FROM users', $type->getProviderListQuery());
    }

    public function testBuildPlaintextViewFindsTheProviderInASetList(): void
    {
        $type = new LocalProviderListType();
        $type->setProviderList([
            ['id' => '1', 'fname' => 'ada', 'lname' => 'lovelace'],
            ['id' => '2', 'fname' => 'grace', 'lname' => 'hopper'],
        ]);

        self::assertSame('Grace Hopper', $type->buildPlaintextView([], '2'));
    }

    public function testBuildPlaintextViewShowsTheIdWhenNoProviderMatches(): void
    {
        $type = new LocalProviderListType();
        $type->setProviderList([['id' => '1', 'fname' => 'ada', 'lname' => 'lovelace']]);

        self::assertSame('(9)', $type->buildPlaintextView([], '9'));
    }

    public function testBuildPlaintextViewIsEmptyForANonNumericUnknownValue(): void
    {
        $type = new LocalProviderListType();
        $type->setProviderList([['id' => '1', 'fname' => 'ada', 'lname' => 'lovelace']]);

        self::assertSame('', $type->buildPlaintextView([], '{\\par x}'));
    }

    public function testBuildPlaintextViewIsEmptyWithoutAValue(): void
    {
        $type = new LocalProviderListType();
        $type->setProviderList([['id' => '1', 'fname' => 'ada', 'lname' => 'lovelace']]);

        self::assertSame('', $type->buildPlaintextView([], ''));
    }

    public function testBuildPrintViewShowsTheIdWhenNoProviderMatches(): void
    {
        $type = new LocalProviderListType();
        $type->setProviderList([['id' => '1', 'fname' => 'ada', 'lname' => 'lovelace']]);

        $this->expectOutputString('(9)');
        $type->buildPrintView([], '9');
    }

    public function testBuildPrintViewShowsTheNameWhenAProviderMatches(): void
    {
        $type = new LocalProviderListType();
        $type->setProviderList([['id' => '1', 'fname' => 'ada', 'lname' => 'lovelace']]);

        $this->expectOutputString('Ada Lovelace');
        $type->buildPrintView([], '1');
    }

    public function testGetProviderListQueryDefaultsToTheActiveProviderQuery(): void
    {
        self::assertSame(
            "SELECT id, fname, lname, specialty FROM users " .
            "WHERE active = 1 AND ( info IS NULL OR info NOT LIKE '%Inactive%' ) " .
            "AND ( authorized = 1 OR ((username = '' OR username IS NULL) AND npi != '' )) " .
            "ORDER BY lname, fname",
            (new LocalProviderListType())->getProviderListQuery(),
        );
    }
}
