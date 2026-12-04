<?php

/**
 * The patient cards a site has turned off (the hide_dashboard_cards global).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards;

use OpenEMR\Common\Database\QueryUtils;

final class HiddenCards
{
    /**
     * Card ids such as 'card_insurance'. The global is a multi-select, stored as one
     * globals row per selected card.
     *
     * @return list<string>
     */
    public static function forSite(): array
    {
        $values = QueryUtils::fetchTableColumn(
            "SELECT gl_value FROM `globals` WHERE `gl_name` = 'hide_dashboard_cards'",
            'gl_value'
        );

        return array_values(array_filter($values, is_string(...)));
    }
}
