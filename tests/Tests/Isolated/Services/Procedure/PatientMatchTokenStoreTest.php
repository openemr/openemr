<?php

/**
 * Isolated tests for PatientMatchTokenStore.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Procedure;

use OpenEMR\Common\Session\SessionConfiguration;
use OpenEMR\Common\Session\Storage\ReadAndCloseNativeSessionStorage;
use OpenEMR\Common\Session\WriteThroughSession;
use OpenEMR\Services\Procedure\PatientMatchTokenStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class PatientMatchTokenStoreTest extends TestCase
{
    private function createSession(): Session
    {
        return new Session(new MockArraySessionStorage());
    }

    public function testRegisterAndResolveKeepsPhiOutOfToken(): void
    {
        $session = $this->createSession();
        $matchKey = '{"lname":"Doe","fname":"Jane","DOB":"1985-04-12","ss":"123-45-6789"}';

        $token = PatientMatchTokenStore::register($session, $matchKey);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);
        self::assertStringNotContainsString('Doe', $token);
        self::assertStringNotContainsString('Jane', $token);
        // The token is random hex, so only the round trip can show the key stays server-side.

        // Resolving does not consume the token so canceling and reopening works.
        self::assertSame($matchKey, PatientMatchTokenStore::resolve($session, $token));
        self::assertSame($matchKey, PatientMatchTokenStore::resolve($session, $token));
    }

    public function testRegisterDeduplicatesExistingKeyAndSeparatesDistinctKeys(): void
    {
        $session = $this->createSession();
        $keyA = '{"lname":"Smith","fname":"Ann"}';
        $keyB = '{"lname":"Jones","fname":"Bob"}';

        $tokenA1 = PatientMatchTokenStore::register($session, $keyA);
        $tokenA2 = PatientMatchTokenStore::register($session, $keyA);
        $tokenB = PatientMatchTokenStore::register($session, $keyB);

        self::assertSame($tokenA1, $tokenA2);
        self::assertNotSame($tokenA1, $tokenB);
        self::assertSame($keyA, PatientMatchTokenStore::resolve($session, $tokenA1));
        self::assertSame($keyB, PatientMatchTokenStore::resolve($session, $tokenB));
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidTokens(): array
    {
        return [
            'empty'           => [''],
            'raw JSON'        => ['{"lname":"Smith"}'],
            'too short'       => ['abcdef'],
            'non-hex 32 char' => ['zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz'],
            'unknown 32 hex'  => [str_repeat('a', 32)],
        ];
    }

    #[DataProvider('invalidTokens')]
    public function testResolveRejectsInvalidOrUnknownTokens(string $token): void
    {
        $session = $this->createSession();
        PatientMatchTokenStore::register($session, '{"lname":"Smith"}');

        self::assertNull(PatientMatchTokenStore::resolve($session, $token));
    }

    public function testCorruptedSessionDataIsHandledSafely(): void
    {
        $session = $this->createSession();
        $session->set('procedure_patient_match_tokens', 'not-an-array');

        self::assertNull(PatientMatchTokenStore::resolve($session, str_repeat('0', 32)));

        $token = PatientMatchTokenStore::register($session, '{"lname":"Smith"}');
        self::assertSame('{"lname":"Smith"}', PatientMatchTokenStore::resolve($session, $token));
    }

    public function testTokenStoreEvictsOldestEntriesBeyondLimit(): void
    {
        $session = $this->createSession();
        $firstToken = PatientMatchTokenStore::register($session, '{"id":0}');

        $lastToken = '';
        for ($i = 1; $i <= 205; $i++) {
            $lastToken = PatientMatchTokenStore::register($session, '{"id":' . $i . '}');
        }

        self::assertNull(PatientMatchTokenStore::resolve($session, $firstToken));
        self::assertSame('{"id":205}', PatientMatchTokenStore::resolve($session, $lastToken));
    }
    public function testRegisterRefreshesLruOrderBeforeEviction(): void
    {
        $session = $this->createSession();
        $refreshedToken = PatientMatchTokenStore::register($session, '{"id":0}');
        $evictedToken = PatientMatchTokenStore::register($session, '{"id":1}');

        for ($i = 2; $i <= 199; $i++) {
            PatientMatchTokenStore::register($session, '{"id":' . $i . '}');
        }

        // Re-registering id:0 moves it to the most-recent slot so id:1 is evicted instead.
        self::assertSame($refreshedToken, PatientMatchTokenStore::register($session, '{"id":0}'));
        PatientMatchTokenStore::register($session, '{"id":200}');

        self::assertSame('{"id":0}', PatientMatchTokenStore::resolve($session, $refreshedToken));
        self::assertNull(PatientMatchTokenStore::resolve($session, $evictedToken));
    }

    public function testRegisterManyPreservesAllKeysInLargeBatch(): void
    {
        $session = $this->createSession();
        $keys = [];
        for ($i = 0; $i < 220; $i++) {
            $keys[] = '{"batch":' . $i . '}';
        }

        $tokens = PatientMatchTokenStore::registerMany($session, $keys);

        self::assertCount(220, $tokens);
        self::assertSame('{"batch":0}', PatientMatchTokenStore::resolve($session, $tokens['{"batch":0}']));
        self::assertSame('{"batch":219}', PatientMatchTokenStore::resolve($session, $tokens['{"batch":219}']));
        self::assertSame([], PatientMatchTokenStore::registerMany($session, []));
    }

    public function testRegisterKeepsTokensAnotherRequestStoredMeanwhile(): void
    {
        $session = $this->createSession();
        $mine = PatientMatchTokenStore::register($session, '{"tab":"first"}');

        // Another tab's request wrote its own token after this request read the session.
        $stored = $session->get('procedure_patient_match_tokens');
        self::assertIsArray($stored);
        $otherToken = str_repeat('ab', 16);
        $stored[$otherToken] = '{"tab":"second"}';
        $session->set('procedure_patient_match_tokens', $stored);

        $next = PatientMatchTokenStore::register($session, '{"tab":"third"}');

        self::assertSame('{"tab":"first"}', PatientMatchTokenStore::resolve($session, $mine));
        self::assertSame('{"tab":"second"}', PatientMatchTokenStore::resolve($session, $otherToken));
        self::assertSame('{"tab":"third"}', PatientMatchTokenStore::resolve($session, $next));
    }

    public function testListReportsRegistersTokensBeforeAnyOutput(): void
    {
        $source = file_get_contents(dirname(__DIR__, 5) . '/interface/orders/list_reports.php');
        self::assertIsString($source);
        $register = strpos($source, 'PatientMatchTokenStore::registerMany(');
        $firstOutput = strpos($source, '<!DOCTYPE html>');
        self::assertNotFalse($register);
        self::assertNotFalse($firstOutput);
        self::assertLessThan($firstOutput, $register, 'Tokens must be registered before the page starts its output.');
        self::assertSame(1, substr_count($source, 'PatientMatchTokenStore::registerMany('));
    }
    public function testUpdateReopensReadAndCloseStorageBeforeMergingAndRestoresReadOnlyState(): void
    {
        $events = [];
        $disk = [
            'procedure_patient_match_tokens' => [
                'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' => 'other_match_key',
            ],
        ];
        $storage = new class ($events, $disk) extends ReadAndCloseNativeSessionStorage {
            private bool $reopened = false;
            private bool $finished = false;
            /** @var array<mixed> */
            private array $mem = [];

            /**
             * @param list<string> $events
             * @param array<mixed> $disk
             */
            public function __construct(private array &$events, private array &$disk)
            {
                parent::__construct(new SessionConfiguration(name: 'OpenEMR', cookiePath: '/', readAndClose: true));
            }

            public function isClosedByReadAndClose(): bool
            {
                return !$this->reopened || $this->finished;
            }

            public function reopenForWriting(): void
            {
                $this->events[] = 'reopen';
                $this->reopened = true;
                $this->finished = false;
                $this->started = true;
                $this->mem = $this->disk;
                $this->getBag('attributes')->initialize($this->mem);
            }

            public function finishWriting(): void
            {
                $this->events[] = 'finish';
                $this->disk = $this->mem;
                $this->finished = true;
                $this->started = true;
            }

            public function start(): bool
            {
                $this->events[] = 'start';
                $this->started = true;
                return true;
            }
        };

        $session = new WriteThroughSession($storage);
        $session->start();
        $token = PatientMatchTokenStore::register($session, 'current_match_key');

        self::assertSame(['start', 'reopen', 'finish'], $events);
        self::assertTrue($storage->isStarted());
        self::assertSame('other_match_key', PatientMatchTokenStore::resolve($session, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'));
        self::assertSame('current_match_key', PatientMatchTokenStore::resolve($session, $token));
    }

    public function testRegisterStartsUnstartedWriteThroughSessionBeforeReopening(): void
    {
        $events = [];
        $disk = [];
        $storage = new class ($events, $disk) extends ReadAndCloseNativeSessionStorage {
            private bool $closedByReadAndClose = false;
            /** @var array<mixed> */
            private array $mem = [];

            /**
             * @param list<string> $events
             * @param array<mixed> $disk
             */
            public function __construct(private array &$events, private array &$disk)
            {
                parent::__construct(new SessionConfiguration(name: 'OpenEMR', cookiePath: '/', readAndClose: true));
            }

            public function start(): bool
            {
                $this->events[] = 'start';
                $this->load();
                $this->closedByReadAndClose = true;
                return true;
            }

            public function isClosedByReadAndClose(): bool
            {
                return $this->closedByReadAndClose;
            }

            public function reopenForWriting(): void
            {
                $this->events[] = 'reopen';
                $this->load();
                $this->closedByReadAndClose = false;
            }

            public function finishWriting(): void
            {
                $this->events[] = 'finish';
                $this->disk = $this->mem;
                $this->closedByReadAndClose = true;
            }

            private function load(): void
            {
                $this->started = true;
                $this->mem = $this->disk;
                $this->getBag('attributes')->initialize($this->mem);
            }
        };

        $session = new WriteThroughSession($storage);
        self::assertFalse($session->isStarted());

        $token = PatientMatchTokenStore::register($session, 'Doe^Jane^1980-01-01');

        self::assertTrue($session->isStarted());
        self::assertSame(['start', 'reopen', 'finish'], $events);
        self::assertSame(['procedure_patient_match_tokens' => [$token => 'Doe^Jane^1980-01-01']], $disk);
    }
}
