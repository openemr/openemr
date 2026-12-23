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

    public function testGetProviderListQueryDefaultsToTheActiveProviderQuery(): void
    {
        self::assertStringStartsWith(
            'SELECT id, fname, lname, specialty FROM users',
            (new LocalProviderListType())->getProviderListQuery(),
        );
    }
}
