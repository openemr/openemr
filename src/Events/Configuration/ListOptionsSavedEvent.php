<?php

/**
 * Dispatched after an administrator saves a pick list in the list editor
 * (interface/super/edit_list.php): one event per list per save request, after the
 * rows are written. A listener sees the list's list_options rows as they were just
 * before the save and as they are after it, keyed by option_id, and who saved it.
 *
 *     $dispatcher->addListener(
 *         ListOptionsSavedEvent::EVENT_NAME,
 *         function (ListOptionsSavedEvent $event): void {
 *             foreach ($event->changedOptionIds() as $optionId) {
 *                 $old = $event->before[$optionId]['title'] ?? null;
 *                 $new = $event->after[$optionId]['title'] ?? null;
 *             }
 *         }
 *     );
 *
 * The lists edited on the same page that are not stored in list_options
 * (feesheet, code_types, issue_types) still dispatch an event for the save, with
 * empty before and after rows.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Configuration;

use Symfony\Contracts\EventDispatcher\Event;

final class ListOptionsSavedEvent extends Event
{
    public const EVENT_NAME = 'configuration.list_options_saved';

    /**
     * @param string                               $listId the list_options.list_id that was saved
     * @param array<string, array<string, ?string>> $before the list's rows before the save, keyed by option_id
     * @param array<string, array<string, ?string>> $after  the list's rows after the save, keyed by option_id
     * @param ?int                                 $userId users.id of who saved, null when unknown
     */
    public function __construct(
        public readonly string $listId,
        public readonly array $before,
        public readonly array $after,
        public readonly ?int $userId,
    ) {
    }

    /**
     * The option_ids that were added, removed, or had any column change, sorted.
     *
     * @return list<string>
     */
    public function changedOptionIds(): array
    {
        $changed = [];
        foreach (array_unique([...array_keys($this->before), ...array_keys($this->after)]) as $optionId) {
            $optionId = (string) $optionId;
            $old = $this->before[$optionId] ?? null;
            $new = $this->after[$optionId] ?? null;
            if ($old === null || $new === null || !self::sameRow($old, $new)) {
                $changed[] = $optionId;
            }
        }
        sort($changed, SORT_STRING);
        return $changed;
    }

    /**
     * Whether two rows hold the same value in every column, regardless of column order.
     *
     * @param array<string, ?string> $old
     * @param array<string, ?string> $new
     */
    private static function sameRow(array $old, array $new): bool
    {
        ksort($old);
        ksort($new);
        return $old === $new;
    }
}
