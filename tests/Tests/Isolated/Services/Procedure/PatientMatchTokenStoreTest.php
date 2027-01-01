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
        self::assertStringNotContainsString('1985', $token);
        self::assertStringNotContainsString('6789', $token);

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
}
