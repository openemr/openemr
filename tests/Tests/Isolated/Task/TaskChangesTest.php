<?php

/**
 * Which changes an update makes that a task's history keeps (TaskChanges::between()).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Task;

use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Task\TaskChanges;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class TaskChangesTest extends TestCase
{
    private const USER = '95e8d830-3068-48cf-930a-2fefb18c2bcf';
    private const OTHER = '9f1c2a5e-3b7d-4c8e-a1f0-2d6b8e4c7a19';

    /**
     * The stored row as the update reads it: uuids as bytes.
     *
     * @return array<string, ?string>
     */
    private static function stored(): array
    {
        return [
            'status' => 'requested',
            'owner_type' => 'Practitioner',
            'owner_uuid' => UuidRegistry::uuidToBytes(self::USER),
            'queue' => 'nursing',
            'priority' => 'routine',
            'due_date' => '2026-12-10 23:59:59',
        ];
    }

    /** A change to how often a task repeats is history too; an unchanged one isn't. */
    #[Test]
    public function aRecurrenceChangeIsKept(): void
    {
        self::assertSame(['recurrence' => [null, 'daily']], TaskChanges::between(self::stored(), ['recurrence' => 'daily']));
        self::assertSame([], TaskChanges::between(self::stored() + ['recurrence' => 'daily'], ['recurrence' => 'daily']));
    }

    #[Test]
    public function onlyTheColumnsTheUpdateWritesAreCompared(): void
    {
        self::assertSame([], TaskChanges::between(self::stored(), ['code' => 'fulfill']));
        self::assertSame([], TaskChanges::between(self::stored(), ['status' => 'requested', 'queue' => 'nursing']), 'no change, no history');
    }

    #[Test]
    public function eachChangeIsKeptWithItsBeforeAndAfter(): void
    {
        $changes = TaskChanges::between(self::stored(), [
            'status' => 'on-hold',
            'owner_type' => 'Practitioner',
            'owner_uuid' => self::OTHER,
            'queue' => null,
            'priority' => 'stat',
            'due_date' => null,
            'snoozed_until' => '2026-12-12 00:00:00',
            'description' => 'Call back about the MRI',
        ]);
        self::assertSame([
            'status' => ['requested', 'on-hold'],
            'queue' => ['nursing', null],
            'priority' => ['routine', 'stat'],
            'due' => ['2026-12-10 23:59:59', null],
            'snooze' => [null, '2026-12-12 00:00:00'],
            'description' => [null, 'Call back about the MRI'],
            'owner' => ['Practitioner/' . self::USER, 'Practitioner/' . self::OTHER],
        ], $changes);
    }

    #[Test]
    public function theOwnerIsComparedAsOneReferenceWhateverTheCaseOfItsUuid(): void
    {
        self::assertSame([], TaskChanges::between(self::stored(), ['owner_type' => 'Practitioner', 'owner_uuid' => strtoupper(self::USER)]));
        self::assertSame(
            ['owner' => ['Practitioner/' . self::USER, null]],
            TaskChanges::between(self::stored(), ['owner_type' => null, 'owner_uuid' => null]),
            'back in the queue'
        );
        $unowned = ['owner_type' => null, 'owner_uuid' => null] + self::stored();
        self::assertSame(
            ['owner' => [null, 'Practitioner/' . self::OTHER]],
            TaskChanges::between($unowned, ['owner_type' => 'Practitioner', 'owner_uuid' => self::OTHER]),
            'taken from the queue'
        );
    }

    /** An update that sends one owner field keeps the other as stored, as the UPDATE does. */
    #[Test]
    public function anOwnerFieldLeftOutKeepsItsStoredValue(): void
    {
        self::assertSame(
            ['owner' => ['Practitioner/' . self::USER, 'Practitioner/' . self::OTHER]],
            TaskChanges::between(self::stored(), ['owner_uuid' => self::OTHER])
        );
        self::assertSame([], TaskChanges::between(self::stored(), ['owner_type' => 'Practitioner']), 'the same owner');
    }
}
