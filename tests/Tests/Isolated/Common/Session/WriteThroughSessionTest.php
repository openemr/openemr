<?php

/**
 * Isolated tests for WriteThroughSession on a read_and_close session.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Session;

use OpenEMR\Common\Session\SessionConfiguration;
use OpenEMR\Common\Session\Storage\ReadAndCloseNativeSessionStorage;
use OpenEMR\Common\Session\WriteThroughSession;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\Session;

final class WriteThroughSessionTest extends TestCase
{
    private const NAME = 'TestWriteThrough';

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];
        session_name('PHPSESSID');
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    public function testMigrateGivesAClosedSessionANewIdAndKeepsItsData(): void
    {
        $oldId = $this->savedSessionId(['kept' => 'value']);
        session_id($oldId);
        $session = new WriteThroughSession($this->storage(readAndClose: true), new AttributeBag(self::NAME));
        $session->start();

        $this->assertTrue($session->migrate(true));
        $session->set('added', 'after');

        $newId = $session->getId();
        $this->assertNotSame($oldId, $newId);
        $this->assertSame(['kept' => 'value', 'added' => 'after'], $this->readSession($newId));
        $this->assertSame([], $this->readSession($oldId), 'the old session is destroyed');
    }

    /**
     * @param array<string, string> $values
     */
    private function savedSessionId(array $values): string
    {
        $session = new Session($this->storage(readAndClose: false), new AttributeBag(self::NAME));
        $session->start();
        foreach ($values as $key => $value) {
            $session->set($key, $value);
        }
        $id = $session->getId();
        $session->save();
        return $id;
    }

    /**
     * @return array<mixed>
     */
    private function readSession(string $id): array
    {
        $_SESSION = [];
        session_id($id);
        $session = new Session($this->storage(readAndClose: true), new AttributeBag(self::NAME));
        $session->start();
        return $session->all();
    }

    private function storage(bool $readAndClose): ReadAndCloseNativeSessionStorage
    {
        return new ReadAndCloseNativeSessionStorage(new SessionConfiguration(
            name: self::NAME,
            cookiePath: '/',
            useCookies: false,
            useOnlyCookies: false,
            readAndClose: $readAndClose,
        ));
    }
}
