<?php

/**
 * Isolated tests for a refused database connection
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\BC;

use OpenEMR\BC\DatabaseConnectionFactory;
use OpenEMR\BC\DatabaseConnectionOptions;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @deprecated delete this test along with DatabaseConnectionFactory.
 */
final class DatabaseConnectionFactoryTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testCreateAdodbReportsARefusedConnection(bool $persistent): void
    {
        // Nothing listens on port 1, so the connection is refused at once.
        $options = new DatabaseConnectionOptions(
            dbname: 'openemr',
            user: 'openemr',
            password: 'not-in-the-message',
            host: '127.0.0.1',
            port: 1,
        );

        try {
            DatabaseConnectionFactory::createAdodb($options, $persistent);
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Could not connect to the database (', $e->getMessage());
            $this->assertStringNotContainsString('not-in-the-message', $e->getMessage());
            $this->assertSame(2002, $e->getCode());
            return;
        }

        $this->fail('Expected a RuntimeException');
    }
}
