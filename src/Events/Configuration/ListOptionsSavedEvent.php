<?php

/**
 * Dispatched after an administrator saves a pick list in the list editor
 * (interface/super/edit_list.php): one event per list per save request, after the
 * rows are written. A listener sees the list's list_options rows as they were just
 * before the save and as they are after it, and who saved it. Each row holds these
 * list_options columns, every value a string or null: list_id, option_id, title,
 * seq, is_default, option_value, mapping, notes, codes, toggle_setting_1,
 * toggle_setting_2, activity, subtype and edit_options. The list editor does not
 * set edit_options, but it is compared too. The timestamp and last_updated columns
 * are left out, because every save rewrites them. The rows are lists ordered by option_id, not maps, because PHP turns a
 * numeric option_id key into an integer; look an option up with optionBefore()
 * and optionAfter().
 *
 *     $dispatcher->addListener(
 *         ListOptionsSavedEvent::EVENT_NAME,
 *         function (ListOptionsSavedEvent $event): void {
 *             foreach ($event->changedOptionIds() as $optionId) {
 *                 $old = $event->optionBefore($optionId)['title'] ?? null;
 *                 $new = $event->optionAfter($optionId)['title'] ?? null;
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
     * @param string                       $listId the list_options.list_id that was saved
     * @param list<array<string, ?string>> $before the list's rows before the save, ordered by option_id
     * @param list<array<string, ?string>> $after  the list's rows after the save, ordered by option_id
     * @param ?int                         $userId users.id of who saved, null when unknown
     */
    public function __construct(
        public readonly string $listId,
        public readonly array $before,
        public readonly array $after,
        public readonly ?int $userId,
    ) {
    }

    /**
     * The option's row before the save, or null when it did not exist.
     *
     * @return ?array<string, ?string>
     */
    public function optionBefore(string $optionId): ?array
    {
        return self::find($this->before, $optionId);
    }

    /**
     * The option's row after the save, or null when it no longer exists.
     *
     * @return ?array<string, ?string>
     */
    public function optionAfter(string $optionId): ?array
    {
        return self::find($this->after, $optionId);
    }

    /**
     * The option_ids that were added, removed, or had any column change, sorted.
     *
     * @return list<string>
     */
    public function changedOptionIds(): array
    {
        $before = self::byOptionId($this->before);
        $after = self::byOptionId($this->after);
        $changed = [];
        foreach ($before + $after as $row) {
            $optionId = $row['option_id'] ?? '';
            $key = self::key($optionId);
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if ($old === null || $new === null || !self::sameRow($old, $new)) {
                $changed[] = $optionId;
            }
        }
        sort($changed, SORT_STRING);
        return $changed;
    }

    /**
     * @param list<array<string, ?string>> $rows
     * @return ?array<string, ?string>
     */
    private static function find(array $rows, string $optionId): ?array
    {
        foreach ($rows as $row) {
            if (($row['option_id'] ?? '') === $optionId) {
                return $row;
            }
        }
        return null;
    }

    /**
     * The rows keyed by a prefixed option_id, so a numeric option_id stays a string key.
     *
     * @param list<array<string, ?string>> $rows
     * @return array<string, array<string, ?string>>
     */
    private static function byOptionId(array $rows): array
    {
        $keyed = [];
        foreach ($rows as $row) {
            $keyed[self::key($row['option_id'] ?? '')] = $row;
        }
        return $keyed;
    }

    private static function key(?string $optionId): string
    {
        return 'o:' . ($optionId ?? '');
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
