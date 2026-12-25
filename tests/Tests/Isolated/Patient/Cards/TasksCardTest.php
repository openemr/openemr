<?php

/**
 * Isolated tests for what the Tasks dashboard card hands its template, and which of the
 * dashboard's sections it goes in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Cards;

use OpenEMR\Core\Kernel;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\Summary\Card\SectionEvent;
use OpenEMR\Patient\Cards\TasksCard;
use OpenEMR\Patient\Cards\TasksCardSubscriber;
use OpenEMR\Task\TaskAccess;
use OpenEMR\Task\TaskActor;
use OpenEMR\Task\TaskDueFilter;
use OpenEMR\Task\TaskFilter;
use OpenEMR\Task\TaskList;
use OpenEMR\Task\TaskPage;
use OpenEMR\Task\TaskPriority;
use OpenEMR\Task\TaskStatus;
use OpenEMR\Task\TaskSummary;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('isolated')]
final class TasksCardTest extends TestCase
{
    private const UUID = '9d1f3c52-6a0e-4b7a-8f51-0c2f6d4e7a10';

    private bool $translationWas;

    private ?Kernel $kernelWas;

    protected function setUp(): void
    {
        // xl() would otherwise query the translation tables.
        $this->translationWas = OEGlobalsBag::getInstance()->getBoolean('disable_translation');
        OEGlobalsBag::getInstance()->set('disable_translation', true);
        // A card takes its event dispatcher from the kernel.
        $this->kernelWas = OEGlobalsBag::getInstance()->hasKernel() ? OEGlobalsBag::getInstance()->getKernel() : null;
        OEGlobalsBag::getInstance()->set('kernel', new Kernel());
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('disable_translation', $this->translationWas);
        OEGlobalsBag::getInstance()->set('kernel', $this->kernelWas);
    }

    /** With nothing to do the title says so, and the card is one line however the user left it. */
    #[Test]
    public function withNoTasksTheCardIsOneLine(): void
    {
        $list = $this->createMock(TaskList::class);
        $list->expects(self::once())->method('tasks')->willReturn(new TaskPage([], 0));

        $vars = self::card($list, false)->getTemplateVariables();

        self::assertSame('No open tasks', $vars['title']);
        self::assertTrue($vars['initiallyCollapsed']);
        self::assertSame(0, $vars['overdue']);
    }

    /** When the card lists every task, it counts the overdue ones without asking again. */
    #[Test]
    public function theTitleCountsTheTasksAndTheUsersChoiceStands(): void
    {
        $list = $this->createMock(TaskList::class);
        $list->expects(self::once())->method('tasks')
            ->willReturn(new TaskPage([self::task('2026-12-01'), self::task('2026-12-20'), self::task(null)], 3));

        $vars = self::card($list, false)->getTemplateVariables();

        self::assertSame('Tasks (3)', $vars['title']);
        self::assertFalse($vars['initiallyCollapsed']);
        self::assertSame(1, $vars['overdue']);
        self::assertSame(TasksCard::EXPAND_SETTING, $vars['id']);
    }

    /** When there are more than the card lists, the overdue count covers the ones it leaves out. */
    #[Test]
    public function theOverdueCountCoversTasksTheCardLeavesOut(): void
    {
        $list = $this->createMock(TaskList::class);
        $list->expects(self::exactly(2))->method('tasks')->willReturnCallback(
            static function (TaskFilter $filter, TaskActor $actor, TaskAccess $access, \DateTimeImmutable $now, int $limit): TaskPage {
                self::assertSame(3, $filter->patientId);
                if ($filter->due === TaskDueFilter::Overdue) {
                    return new TaskPage([self::task('2026-12-01')], 7);
                }
                self::assertSame(TasksCard::LIMIT, $limit);
                return new TaskPage(array_fill(0, TasksCard::LIMIT, self::task('2026-12-01')), 12);
            }
        );

        $vars = self::card($list, true)->getTemplateVariables();

        self::assertSame('Tasks (12)', $vars['title']);
        self::assertTrue($vars['initiallyCollapsed'], 'the user left it collapsed');
        self::assertSame(7, $vars['overdue']);
    }

    /** The card goes in the wide column with Messages, not in the sidebar. */
    #[Test]
    public function theCardGoesInThePrimarySectionOnly(): void
    {
        $list = $this->createMock(TaskList::class);
        $list->method('actor')->willReturn(new TaskActor(7, self::UUID));
        $session = new Session(new MockArraySessionStorage());
        $session->set('pid', 3);
        $session->set('authUserID', 7);
        $subscriber = new TasksCardSubscriber(
            $list,
            self::clock(),
            static fn(): Session => $session,
            TaskAccess::everything(...),
            static fn(string $label): mixed => $label === TasksCard::EXPAND_SETTING ? '0' : null,
        );

        $sidebar = new SectionEvent('secondary');
        $subscriber->addCard($sidebar);
        self::assertSame([], $sidebar->getCards());

        $primary = new SectionEvent('primary');
        $subscriber->addCard($primary);
        self::assertCount(1, $primary->getCards());
        self::assertSame(TasksCard::CARD_ID, $primary->getCards()[0]->getIdentifier());
        self::assertTrue($primary->getCards()[0]->isInitiallyCollapsed());
    }

    /** The card for patient 3, as a user who may do everything sees it. */
    private static function card(TaskList $list, bool $collapsed): TasksCard
    {
        return new TasksCard(3, $list, new TaskActor(7, self::UUID), TaskAccess::everything(), self::clock(), $collapsed);
    }

    /** A clock stopped on December 6, 2026. */
    private static function clock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-06 09:30:00');
            }
        };
    }

    /** An open task for patient 3, due on a day or not at all. */
    private static function task(?string $due): TaskSummary
    {
        return new TaskSummary(
            uuid: self::UUID,
            description: 'Call with results',
            code: null,
            status: TaskStatus::Requested,
            priority: TaskPriority::Routine,
            due: $due === null ? null : new \DateTimeImmutable($due),
            patientId: 3,
            patientName: null,
            patientPubpid: null,
            ownerType: null,
            ownerUserId: null,
            ownerName: null,
            queue: null,
            queueTitle: null,
            focusType: null,
            focusUuid: null,
            createdBy: null,
            authoredOn: null,
            statusReason: null,
            version: 1,
        );
    }
}
