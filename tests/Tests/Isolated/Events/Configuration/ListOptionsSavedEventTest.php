<?php

/**
 * Isolated tests for ListOptionsSavedEvent.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\Configuration;

use OpenEMR\Events\Configuration\ListOptionsSavedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListOptionsSavedEventTest extends TestCase
{
    /**
     * The constructor keeps every value it is given.
     */
    public function testConstructorKeepsValues(): void
    {
        $before = ['a' => ['option_id' => 'a', 'title' => 'Alpha', 'notes' => null]];
        $after = ['a' => ['option_id' => 'a', 'title' => 'Alpha 2', 'notes' => null]];

        $event = new ListOptionsSavedEvent('yesno', $before, $after, 7);

        $this->assertSame('yesno', $event->listId);
        $this->assertSame($before, $event->before);
        $this->assertSame($after, $event->after);
        $this->assertSame(7, $event->userId);
    }

    /**
     * The user may be unknown, and an empty list has no changes.
     */
    public function testUserIdMayBeNull(): void
    {
        $event = new ListOptionsSavedEvent('yesno', [], [], null);

        $this->assertNull($event->userId);
        $this->assertSame([], $event->changedOptionIds());
    }

    /**
     * changedOptionIds() lists added, removed and changed options, sorted, and leaves
     * out unchanged ones.
     *
     * @param array<string, array<string, ?string>> $before
     * @param array<string, array<string, ?string>> $after
     * @param list<string>                          $expected
     */
    #[DataProvider('changedOptionIdsProvider')]
    public function testChangedOptionIds(array $before, array $after, array $expected): void
    {
        $event = new ListOptionsSavedEvent('some_list', $before, $after, 1);

        $this->assertSame($expected, $event->changedOptionIds());
    }

    /**
     * @return array<string, array{array<string, array<string, ?string>>, array<string, array<string, ?string>>, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function changedOptionIdsProvider(): array
    {
        $alpha = ['option_id' => 'alpha', 'title' => 'Alpha', 'seq' => '10', 'notes' => null];
        $beta = ['option_id' => 'beta', 'title' => 'Beta', 'seq' => '20', 'notes' => ''];
        $numeric = ['option_id' => '1', 'title' => 'One', 'seq' => '30', 'notes' => null];

        return [
            'nothing changed' => [
                self::keyed([$alpha, $beta]),
                self::keyed([$beta, $alpha]),
                [],
            ],
            'option added' => [
                self::keyed([$alpha]),
                self::keyed([$alpha, $beta]),
                ['beta'],
            ],
            'option removed' => [
                self::keyed([$alpha, $beta]),
                self::keyed([$alpha]),
                ['beta'],
            ],
            'column changed' => [
                self::keyed([$alpha, $beta]),
                self::keyed([$alpha, ['seq' => '25'] + $beta]),
                ['beta'],
            ],
            'null and empty string differ' => [
                self::keyed([$beta]),
                self::keyed([['notes' => null] + $beta]),
                ['beta'],
            ],
            'column order does not matter' => [
                self::keyed([$alpha]),
                self::keyed([array_reverse($alpha, true)]),
                [],
            ],
            'sorted, numeric option ids included' => [
                self::keyed([$beta]),
                self::keyed([$alpha, $numeric]),
                ['1', 'alpha', 'beta'],
            ],
            'whole list removed' => [
                self::keyed([$alpha, $beta]),
                [],
                ['alpha', 'beta'],
            ],
        ];
    }

    /**
     * Rows keyed by option_id, the way the list editor's snapshot keys them (a numeric
     * option_id becomes an integer key at runtime).
     *
     * @param list<array<string, ?string>> $rows
     * @return array<string, array<string, ?string>>
     *
     * @codeCoverageIgnore Called only from the data provider, before coverage instrumentation starts.
     */
    private static function keyed(array $rows): array
    {
        $keyed = [];
        foreach ($rows as $row) {
            $keyed[$row['option_id'] ?? ''] = $row;
        }
        return $keyed;
    }
}
