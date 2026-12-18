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
        $before = [['option_id' => 'a', 'title' => 'Alpha', 'notes' => null]];
        $after = [['option_id' => 'a', 'title' => 'Alpha 2', 'notes' => null]];

        $event = new ListOptionsSavedEvent('yesno', $before, $after, 7);

        $this->assertSame('yesno', $event->listId);
        $this->assertSame($before, $event->before);
        $this->assertSame($after, $event->after);
        $this->assertSame(7, $event->userId);
    }

    /**
     * optionBefore() and optionAfter() find an option by its option_id, a numeric
     * one included, and return null when the option is not there.
     */
    public function testOptionLookup(): void
    {
        $one = ['option_id' => '45', 'title' => 'Forty-five'];
        $oneRenamed = ['option_id' => '45', 'title' => 'Forty five'];
        $added = ['option_id' => 'new', 'title' => 'New'];

        $event = new ListOptionsSavedEvent('immunizations', [$one], [$added, $oneRenamed], 1);

        $this->assertSame($one, $event->optionBefore('45'));
        $this->assertSame($oneRenamed, $event->optionAfter('45'));
        $this->assertNull($event->optionBefore('new'));
        $this->assertSame($added, $event->optionAfter('new'));
        $this->assertSame(['45', 'new'], $event->changedOptionIds());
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
     * @param list<array<string, ?string>> $before
     * @param list<array<string, ?string>> $after
     * @param list<string>                 $expected
     */
    #[DataProvider('changedOptionIdsProvider')]
    public function testChangedOptionIds(array $before, array $after, array $expected): void
    {
        $event = new ListOptionsSavedEvent('some_list', $before, $after, 1);

        $this->assertSame($expected, $event->changedOptionIds());
    }

    /**
     * @return array<string, array{list<array<string, ?string>>, list<array<string, ?string>>, list<string>}>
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
                [$alpha, $beta],
                [$beta, $alpha],
                [],
            ],
            'option added' => [
                [$alpha],
                [$alpha, $beta],
                ['beta'],
            ],
            'option removed' => [
                [$alpha, $beta],
                [$alpha],
                ['beta'],
            ],
            'column changed' => [
                [$alpha, $beta],
                [$alpha, ['seq' => '25'] + $beta],
                ['beta'],
            ],
            'null and empty string differ' => [
                [$beta],
                [['notes' => null] + $beta],
                ['beta'],
            ],
            'column order does not matter' => [
                [$alpha],
                [array_reverse($alpha, true)],
                [],
            ],
            'sorted, numeric option ids included' => [
                [$beta],
                [$alpha, $numeric],
                ['1', 'alpha', 'beta'],
            ],
            'whole list removed' => [
                [$alpha, $beta],
                [],
                ['alpha', 'beta'],
            ],
        ];
    }
}
