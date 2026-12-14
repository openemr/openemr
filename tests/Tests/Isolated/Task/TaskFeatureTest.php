<?php

/**
 * Tasks are on unless Administration > Config > Features > Disable Tasks is set, and turned off
 * they leave no dashboard card.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Task;

use OpenEMR\Events\Patient\Summary\Card\SectionEvent;
use OpenEMR\Patient\Cards\TasksCardSubscriber;
use OpenEMR\Task\TaskAccess;
use OpenEMR\Task\TaskFeature;
use OpenEMR\Task\TaskList;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('isolated')]
final class TaskFeatureTest extends TestCase
{
    #[Test]
    public function tasksAreOnUnlessTurnedOff(): void
    {
        self::assertTrue(TaskFeature::isOn(new ParameterBag()), 'a site that never set it');
        self::assertTrue(TaskFeature::isOn(new ParameterBag([TaskFeature::DISABLE_GLOBAL => '0'])));
        self::assertFalse(TaskFeature::isOn(new ParameterBag([TaskFeature::DISABLE_GLOBAL => '1'])));
    }

    /** Turned off, the dashboard has no Tasks card, and nothing is looked up for one. */
    #[Test]
    public function turnedOffTheDashboardHasNoTasksCard(): void
    {
        $list = $this->createMock(TaskList::class);
        $list->expects(self::never())->method('actor');
        $session = new Session(new MockArraySessionStorage());
        $session->set('pid', 3);
        $session->set('authUserID', 7);
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-06 09:30:00');
            }
        };
        $subscriber = new TasksCardSubscriber(
            $list,
            $clock,
            static fn(): Session => $session,
            TaskAccess::everything(...),
            static fn(string $label): mixed => null,
            static fn(): bool => false,
        );

        $event = new SectionEvent('secondary');
        $subscriber->addCard($event);
        self::assertSame([], $event->getCards());
    }
}
