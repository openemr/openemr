<?php

/**
 * PatientIssuesServiceTest.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @copyright Copyright (c) 2026 Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\BC\Deprecation;
use OpenEMR\BC\DeprecationMode;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\PatientIssuesService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class PatientIssuesServiceTest extends TestCase
{
    // Pid picked to not collide with any fixture. Id picked to not collide with any
    // autoincrement `lists.id` a fresh dev database will ever reach.
    private const PID = 987654322;
    private const UNKNOWN_ID = 999999999999;

    private const TOUCH_TYPE = 'lists_test_type';

    private const SESSION_USER = 'lists_test_user';
    private const SESSION_GROUPNAME = 'lists_test_group';

    private static bool $hadPreviousSession = false;
    private static ?SessionInterface $previousSession = null;

    /**
     * Injects a deterministic session (authUser/authProvider) for the deprecated addList() to
     * read, and remembers whatever session was active before so it can be restored.
     *
     * @codeCoverageIgnore PHPUnit runs setUpBeforeClass before coverage instrumentation starts.
     */
    public static function setUpBeforeClass(): void
    {
        $factory = SessionWrapperFactory::getInstance();
        self::$hadPreviousSession = $factory->isSessionActive();
        self::$previousSession = self::$hadPreviousSession ? $factory->getActiveSession() : null;

        $session = new Session(new MockArraySessionStorage());
        $session->set('authUser', self::SESSION_USER);
        $session->set('authProvider', self::SESSION_GROUPNAME);
        $factory->setActiveSession($session);
    }

    /**
     * Restores the session SessionWrapperFactory held before this class ran. It has no public
     * API for clearing $activeSession back to null, so when none was active before, reset it
     * via reflection (same technique as FieldRenderingSnapshotTest).
     *
     * @codeCoverageIgnore PHPUnit stops coverage instrumentation before this runs.
     */
    public static function tearDownAfterClass(): void
    {
        $factory = SessionWrapperFactory::getInstance();
        if (self::$hadPreviousSession && self::$previousSession !== null) {
            $factory->setActiveSession(self::$previousSession);
        } else {
            (new ReflectionProperty(SessionWrapperFactory::class, 'activeSession'))->setValue($factory, null);
        }
    }

    protected function setUp(): void
    {
        $this->deleteFixtureRows();
    }

    protected function tearDown(): void
    {
        $this->deleteFixtureRows();
    }

    /**
     * Removes every `lists` and `lists_touch` row for the fixture pid.
     */
    private function deleteFixtureRows(): void
    {
        QueryUtils::sqlStatementThrowException("DELETE FROM `lists` WHERE `pid` = ?", [self::PID]);
        QueryUtils::sqlStatementThrowException("DELETE FROM `lists_touch` WHERE `pid` = ?", [self::PID]);
    }

    /**
     * Writes a `lists` row directly, bypassing the code under test.
     */
    private function insertListRow(string $type, string $title, string $comments, string $user, string $groupname, string $activity): int
    {
        return QueryUtils::sqlInsert(
            "INSERT INTO `lists` (`date`, `pid`, `type`, `title`, `activity`, `comments`, `user`, `groupname`) VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?)",
            [self::PID, $type, $title, $activity, $comments, $user, $groupname]
        );
    }

    /**
     * Reads a `lists` row directly, bypassing the code under test.
     *
     * @return array<mixed>|null
     */
    private function fetchListRow(int $id): ?array
    {
        $row = QueryUtils::querySingleRow("SELECT * FROM `lists` WHERE `id` = ?", [$id]);

        return is_array($row) ? $row : null;
    }

    /**
     * Counts `lists_touch` rows for the fixture pid/type directly, bypassing the code under test.
     */
    private function countTouchRows(): int
    {
        $rows = QueryUtils::fetchRecords(
            "SELECT `date` FROM `lists_touch` WHERE `pid` = ? AND `type` = ?",
            [self::PID, self::TOUCH_TYPE]
        );

        return count($rows);
    }

    /**
     * Casts a raw DB column value to string for assertion comparisons. id/pid/activity are
     * never non-scalar in practice; empty string is the fallback for anything that is.
     */
    private function asString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Calls a deprecated .inc.php function with its notice collected instead of thrown, checks that
     * it named $replacement, and returns its result.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private function callDeprecated(string $function, string $replacement, \Closure $call): mixed
    {
        $notices = [];
        $mode = Deprecation::$mode;
        Deprecation::$mode = DeprecationMode::Warning;
        set_error_handler(static function (int $errno, string $errstr) use (&$notices): bool {
            $notices[] = $errstr;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $result = $call();
        } finally {
            restore_error_handler();
            Deprecation::$mode = $mode;
        }
        $this->assertSame(
            ["Deprecated: $function() is deprecated; use " . PatientIssuesService::class . "::$replacement()."],
            $notices
        );

        return $result;
    }

    #[Test]
    public function testGetListTouchBeforeAnyTouch(): void
    {
        $this->assertNull(PatientIssuesService::getListTouch(self::PID, self::TOUCH_TYPE));
    }

    #[Test]
    public function testSetListTouchThenGetListTouchReturnsNonEmptyDatetimeString(): void
    {
        PatientIssuesService::setListTouch(self::PID, self::TOUCH_TYPE);

        $touch = PatientIssuesService::getListTouch(self::PID, self::TOUCH_TYPE);
        $this->assertIsString($touch);
        $this->assertNotSame('', $touch);
    }

    #[Test]
    public function testSetListTouchIsANoOpWhenAlreadyTouched(): void
    {
        PatientIssuesService::setListTouch(self::PID, self::TOUCH_TYPE);
        $this->assertSame(1, $this->countTouchRows());

        QueryUtils::sqlStatementThrowException(
            "UPDATE `lists_touch` SET `date` = ? WHERE `pid` = ? AND `type` = ?",
            ['2001-02-03 04:05:06', self::PID, self::TOUCH_TYPE]
        );

        PatientIssuesService::setListTouch(self::PID, self::TOUCH_TYPE);

        $this->assertSame(1, $this->countTouchRows());
        $this->assertSame('2001-02-03 04:05:06', PatientIssuesService::getListTouch(self::PID, self::TOUCH_TYPE));
    }

    /**
     * @deprecated since 8.7.0; delete this test with getListTouch() and setListTouch().
     */
    #[Test]
    public function testLegacyListTouchFunctionsDelegateToTheService(): void
    {
        $read = static fn(): mixed => getListTouch(self::PID, self::TOUCH_TYPE);
        $this->assertFalse($this->callDeprecated('getListTouch', 'getListTouch', $read));

        $this->callDeprecated('setListTouch', 'setListTouch', static function (): void {
            setListTouch(self::PID, self::TOUCH_TYPE);
        });

        $touch = PatientIssuesService::getListTouch(self::PID, self::TOUCH_TYPE);
        $this->assertIsString($touch);
        $this->assertSame($touch, $this->callDeprecated('getListTouch', 'getListTouch', $read));
    }

    /**
     * @deprecated since 8.7.0; delete this test with getListTouch() and setListTouch().
     */
    #[Test]
    public function testLegacyListTouchFunctionsIgnoreAnArrayPatientId(): void
    {
        $this->callDeprecated('setListTouch', 'setListTouch', static function (): void {
            setListTouch([self::PID], self::TOUCH_TYPE);
        });
        $this->assertSame(0, $this->countTouchRows());

        PatientIssuesService::setListTouch(self::PID, self::TOUCH_TYPE);
        $touch = $this->callDeprecated('getListTouch', 'getListTouch', static fn(): mixed => getListTouch([self::PID], self::TOUCH_TYPE));
        $this->assertFalse($touch);
    }

    /**
     * @deprecated since 8.7.0; delete this test with addList().
     */
    #[Test]
    public function testLegacyAddListStoresRowWithSessionUserAndDefaults(): void
    {
        $id = $this->callDeprecated(
            'addList',
            'createIssue',
            static fn(): mixed => addList(self::PID, 'lists_test_type', 'Title one', 'Some comments')
        );

        $this->assertIsInt($id);
        $row = $this->fetchListRow($id);
        $this->assertIsArray($row);
        $this->assertSame((string) self::PID, $this->asString($row['pid']));
        $this->assertSame('lists_test_type', $row['type']);
        $this->assertSame('Title one', $row['title']);
        $this->assertSame('Some comments', $row['comments']);
        $this->assertSame('1', $this->asString($row['activity']));
        $this->assertSame(self::SESSION_USER, $row['user']);
        $this->assertSame(self::SESSION_GROUPNAME, $row['groupname']);
        $this->assertNotNull($row['date']);
    }

    /**
     * @deprecated since 8.7.0; delete this test with getListById().
     */
    #[Test]
    public function testLegacyGetListByIdReturnsTheColumnsAskedFor(): void
    {
        $id = $this->insertListRow('lists_test_type', 'A row', 'c', 'u', 'g', '1');

        $row = $this->callDeprecated('getListById', 'getOneById', static fn(): mixed => getListById($id));
        $this->assertIsArray($row);
        $this->assertSame('A row', $row['title']);
        $this->assertSame((string) self::PID, $this->asString($row['pid']));

        $row = $this->callDeprecated('getListById', 'getOneById', static fn(): mixed => getListById($id, 'id, title'));
        $this->assertIsArray($row);
        $this->assertSame(['id', 'title'], array_keys($row));
    }

    /**
     * @deprecated since 8.7.0; delete this test with getListById().
     */
    #[Test]
    public function testLegacyGetListByIdReturnsFalseForAnUnknownId(): void
    {
        $this->assertFalse(
            $this->callDeprecated('getListById', 'getOneById', static fn(): mixed => getListById(self::UNKNOWN_ID))
        );
    }

    /**
     * @deprecated since 8.7.0; delete this test with disappearList() and reappearList().
     */
    #[Test]
    public function testLegacyDisappearAndReappearListSetActivity(): void
    {
        $id = $this->insertListRow('lists_test_type', 'Row', 'c', 'u', 'g', '1');

        $this->assertTrue($this->callDeprecated('disappearList', 'updateIssue', static fn(): bool => disappearList($id)));
        $row = $this->fetchListRow($id);
        $this->assertIsArray($row);
        $this->assertSame('0', $this->asString($row['activity']));

        $this->assertTrue($this->callDeprecated('reappearList', 'updateIssue', static fn(): bool => reappearList($id)));
        $row = $this->fetchListRow($id);
        $this->assertIsArray($row);
        $this->assertSame('1', $this->asString($row['activity']));
    }
}
