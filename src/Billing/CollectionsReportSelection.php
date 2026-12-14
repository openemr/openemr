<?php

/**
 * Invoice selections for the Collections report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    amp42 <73375425+amp42@users.noreply.github.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 amp42
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final class CollectionsReportSelection
{
    /**
     * The CSV download, Export Selected to Collections and Clear Insurance
     * Debt send a single list, so PHP's max_input_vars can't truncate the
     * checkboxes and the options after them. Keep the original checkbox map
     * for clients that do not support the formdata event.
     *
     * @param array<array-key, mixed> $post
     * @return array<array-key, mixed>
     */
    public static function fromPost(array $post): array
    {
        $exporting = ($post['form_csvexport'] ?? null) === 'true' || ($post['form_export'] ?? '') !== '';
        if (!$exporting || !isset($post['form_csv_invoices'])) {
            return is_array($post['form_cb'] ?? null) ? $post['form_cb'] : [];
        }

        $encoded = $post['form_csv_invoices'];
        $invoices = is_string($encoded) ? json_decode($encoded) : null;
        if (!is_array($invoices)) {
            return [];
        }

        $selection = [];
        foreach ($invoices as $invoice) {
            if (!is_string($invoice) || !preg_match('/^\d+\.\d+$/D', $invoice)) {
                return [];
            }
            $selection[$invoice] = 'on';
        }
        return $selection;
    }
}
