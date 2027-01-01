<?php

/**
 * LayoutsUtils class.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2023 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Layouts;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\JsonUtils;

class LayoutsUtils
{
    /**
     * Layout data types rendered as HTML `<select multiple>` elements whose
     * browser submission omits `form_<field_id>` when every option is cleared.
     *
     * @var list<int>
     */
    public const MULTISELECT_DATA_TYPES = [33, 36, 44, 45];

    /**
     * Hidden input name emitted alongside editable multi-select fields so save
     * handlers can distinguish a cleared multi-select from an omitted or
     * disabled field.
     */
    public static function multiselectPresentMarkerName(string $fieldId): string
    {
        return 'layout_present_' . $fieldId;
    }

    /**
     * Render the hidden presence marker for an editable multi-select field, or
     * an empty string when the field is disabled.
     */
    public static function multiselectPresentMarkerHtml(string $fieldId, string $disabled = ''): string
    {
        if ($fieldId === '' || $disabled !== '') {
            return '';
        }

        $name = htmlspecialchars(self::multiselectPresentMarkerName($fieldId), ENT_QUOTES, 'UTF-8');
        return "<input type='hidden' name='{$name}' value='1' />";
    }

    /**
     * Return whether a layout field should be read from POST and saved.
     *
     * @param array<array-key, mixed> $post
     */
    public static function isSubmittedField(int $dataType, string $fieldId, array $post): bool
    {
        if ($fieldId === '') {
            return false;
        }

        if (isset($post['form_' . $fieldId]) || $dataType === 21) {
            return true;
        }

        return in_array($dataType, self::MULTISELECT_DATA_TYPES, true)
            && isset($post[self::multiselectPresentMarkerName($fieldId)]);
    }

    /**
     * Stored ids in a pipe-separated multi-select value that match none of the
     * ids the list can show, so the form can keep them selected instead of the
     * save silently dropping a value the user never saw.
     *
     * @param list<string> $knownIds
     * @return list<string>
     */
    public static function unmatchedStoredIds(string $stored, array $knownIds): array
    {
        $unmatched = [];
        foreach (explode('|', $stored) as $storedId) {
            if ($storedId === '' || $storedId === '0' || in_array($storedId, $knownIds, true) || in_array($storedId, $unmatched, true)) {
                continue;
            }
            $unmatched[] = $storedId;
        }
        return $unmatched;
    }

    /**
     * Returns the (translated) title of an active list option, or $option itself when it has none.
     */
    public static function getListItemTitle(string $list, ?string $option): ?string
    {
        $title = QueryUtils::fetchSingleValue(
            'SELECT `title` FROM `list_options` WHERE `list_id` = ? AND `option_id` = ? AND activity = 1',
            'title',
            [$list, $option]
        );
        if (!is_string($title) || $title === '' || $title === '0') {
            return $option;
        }
        return xl_list_label($title);
    }

    /**
     * Test if modifier $test is set in a layout row's edit options.
     *
     * A legacy string that also parses as a JSON number, such as "2" or "2E0",
     * has never matched anything.
     *
     * @param ?string $options JSON such as ["G","P","T"], or a legacy string of one-letter modifiers such as "GPT"
     */
    public static function isOption(?string $options, string $test): bool
    {
        return in_array($test, self::parseOptions($options), true);
    }

    /**
     * @return list<string>
     */
    private static function parseOptions(?string $options): array
    {
        // "0" and "null" have always meant no options here.
        if (in_array($options, [null, '', '0', 'null'], true)) {
            return [];
        }

        try {
            $decoded = JsonUtils::decodeArray($options);
        } catch (\JsonException) {
            // Not JSON. Without a comma it is a legacy string of one-letter modifiers.
            // Modifiers are ASCII; any other byte has always made the whole value unreadable.
            if (str_contains($options, ',') || !mb_check_encoding($options, 'ASCII')) {
                return [];
            }
            return str_split(trim($options));
        }

        if ($decoded === null) {
            return [];
        }
        return array_values(array_filter($decoded, is_string(...)));
    }
}
