<?php

/**
 * Web workers must not keep a database connection after the request.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\BC;

use OpenEMR\BC\DatabaseConnectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DatabaseConnectionPersistenceTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sapiProvider(): array
    {
        return [
            'cli keeps the setting' => ['cli', true],
            'fpm does not pin a connection' => ['fpm-fcgi', false],
            'apache does not pin a connection' => ['apache2handler', false],
            'cgi does not pin a connection' => ['cgi-fcgi', false],
        ];
    }

    #[DataProvider('sapiProvider')]
    public function testWebWorkersDoNotKeepAPooledConnection(string $sapi, bool $allowed): void
    {
        // @phpstan-ignore staticMethod.deprecatedClass (testing the deprecated factory itself)
        $this->assertSame($allowed, DatabaseConnectionFactory::persistenceAllowedForSapi($sapi));
    }
}
