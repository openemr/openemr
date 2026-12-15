<?php

/**
 * The out-of-office coverage and the ready-made tasks refuse what can't be: someone covering for
 * themselves, days out of order or a year apart, a blank template, or one due too far ahead.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Task;

use OpenEMR\Task\TaskCoverage;
use OpenEMR\Task\TaskTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class TaskSettingsTypesTest extends TestCase
{
    /** A coverage is on from its first day through its last, whatever the hour. */
    #[Test]
    public function aCoverageIsOnFromItsFirstDayThroughItsLast(): void
    {
        $coverage = new TaskCoverage(7, 8, new \DateTimeImmutable('2026-12-10'), new \DateTimeImmutable('2026-12-12'));
        self::assertFalse($coverage->isOnDuring(new \DateTimeImmutable('2026-12-09 23:59')));
        self::assertTrue($coverage->isOnDuring(new \DateTimeImmutable('2026-12-10 00:00')));
        self::assertTrue($coverage->isOnDuring(new \DateTimeImmutable('2026-12-12 18:00')));
        self::assertFalse($coverage->isOnDuring(new \DateTimeImmutable('2026-12-13 00:00')));
    }

    /**
     * @return array<string, array{\Closure(): object}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refused(): array
    {
        return [
            'covering for yourself' => [static fn(): object => new TaskCoverage(7, 7, new \DateTimeImmutable('2026-12-10'), new \DateTimeImmutable('2026-12-11'))],
            'back before you leave' => [static fn(): object => new TaskCoverage(7, 8, new \DateTimeImmutable('2026-12-10'), new \DateTimeImmutable('2026-12-09'))],
            'longer than a year' => [static fn(): object => new TaskCoverage(7, 8, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2027-01-03'))],
            'a template with no title' => [static fn(): object => new TaskTemplate(null, ' ', 'Call')],
            'a template with a long title' => [static fn(): object => new TaskTemplate(null, str_repeat('x', 64), 'Call')],
            'a template that asks for nothing' => [static fn(): object => new TaskTemplate(null, 'Call', '')],
            'a template due in the past' => [static fn(): object => new TaskTemplate(null, 'Call', 'Call them', dueDays: -1)],
            'a template due in eleven years' => [static fn(): object => new TaskTemplate(null, 'Call', 'Call them', dueDays: 4000)],
        ];
    }

    /**
     * @param \Closure(): object $build
     */
    #[Test]
    #[DataProvider('refused')]
    public function whatCannotBeIsRefused(\Closure $build): void
    {
        $this->expectException(\DomainException::class);
        $build();
    }
}
