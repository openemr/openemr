<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc. <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\UserService;
use PHPUnit\Framework\TestCase;

final class UserServiceTest extends TestCase
{
    private mixed $originalUuid;

    protected function setUp(): void
    {
        $this->originalUuid = $this->fetchSystemUserUuid();
    }

    protected function tearDown(): void
    {
        $currentUuid = $this->fetchSystemUserUuid();
        if ($currentUuid !== $this->originalUuid) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `uuid_registry` WHERE `uuid` = ?', [$currentUuid], noLog: true);
        }
        $this->storeSystemUserUuid($this->originalUuid);
    }

    public function testGetSystemUserReturnsTheUuidItCreates(): void
    {
        $this->storeSystemUserUuid(null);

        $user = (new UserService())->getSystemUser();

        $this->assertIsArray($user);
        $storedUuid = $this->fetchSystemUserUuid();
        $this->assertIsString($storedUuid);
        $this->assertSame(UuidRegistry::uuidToString($storedUuid), $user['uuid']);
    }

    private function fetchSystemUserUuid(): mixed
    {
        return QueryUtils::fetchSingleValue(
            'SELECT `uuid` FROM `users` WHERE `username` = ?',
            'uuid',
            [UserService::SYSTEM_USER_USERNAME]
        );
    }

    private function storeSystemUserUuid(mixed $uuid): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `users` SET `uuid` = ? WHERE `username` = ?',
            [$uuid, UserService::SYSTEM_USER_USERNAME],
            noLog: true
        );
    }
}
