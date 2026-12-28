<?php

/**
 * Links that open the Billing Manager with its search already set
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use DomainException;

final class BillingManagerLink
{
    /** The Billing Manager, relative to interface/ as the tab loader takes it */
    public const SCRIPT = 'billing/billing_report.php';

    /** The tab the main menu opens the Billing Manager in */
    public const TAB = 'bil0';

    /** The criterion key BillingReport reads an encounter filter from */
    public const ENCOUNTER_CRITERION = 'form_encounter.encounter';

    /**
     * The Billing Manager with one encounter as its only search criterion.
     *
     * The Billing Manager takes its criteria from the request, the same
     * fields its own search form posts. Sending "mode" keeps it from adding
     * its opening criteria (today's date of service, unbilled), which would
     * hide any encounter that is older or already billed.
     *
     * @param int    $encounter      The encounter number
     * @param string $encounterLabel The translated name of the Encounter criterion, shown in the criteria list
     * @return string Path and query relative to interface/
     *
     * @throws DomainException when the encounter number is not positive
     */
    public static function forEncounter(int $encounter, string $encounterLabel): string
    {
        if ($encounter <= 0) {
            throw new DomainException('Encounter number must be positive');
        }

        return self::SCRIPT . '?' . http_build_query([
            'mode' => 'encounter',
            'final_this_page_criteria' => [self::ENCOUNTER_CRITERION . '|=|' . $encounter],
            'final_this_page_criteria_text' => [$encounterLabel . ' = ' . $encounter],
            'text_master_' . str_replace('.', '_', self::ENCOUNTER_CRITERION) => $encounter,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
