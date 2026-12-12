<?php

/**
 * Display message text without the routing headers written by addPnote() and updatePnote().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards;

final class MessageWidgetBody
{
    public static function withoutHeaders(mixed $body, mixed $sender): string
    {
        if (!is_string($body)) {
            return '';
        }

        $timestamp = '\d{4}-\d{2}-\d{2} \d{2}:\d{2}';
        $header = '^' . $timestamp . ' \([^()\r\n]+ to [^()\r\n]+\) ';
        // Only the initial header can be identified by the note's author alone.
        // Later lines with the same date and author may be part of the message.
        if (is_string($sender) && $sender !== '') {
            $header .= '|\A' . $timestamp . ' \(' . preg_quote($sender, '/') . '\) ';
        }

        return preg_replace('/' . $header . '/m', '', $body) ?? $body;
    }
}
