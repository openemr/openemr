<?php

/**
 * language.inc.php script
 *
 * Deprecated delegators, kept for code outside OpenEMR that still calls them. The bodies live in
 * LanguageService; see the migration tracker, openemr/openemr#11674.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\Deprecation;
use OpenEMR\Services\LanguageService;

/**
 * Whether $data matches the pattern $pat; see LanguageService::checkPattern().
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\LanguageService::checkPattern().
 *             Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
function check_pattern($data, $pat): bool
{
    Deprecation::emit('check_pattern() is deprecated; use ' . LanguageService::class . '::checkPattern().');
    return LanguageService::checkPattern((string) $data, (string) $pat);
}

/**
 * Inserts or modifies items in the language log table, lang_custom; see
 * LanguageService::insertLanguageLog(). Does nothing when an argument is not a string.
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\LanguageService::insertLanguageLog().
 *             Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
function insert_language_log($lang_desc, $lang_code, $cons_name, $def): void
{
    Deprecation::emit('insert_language_log() is deprecated; use ' . LanguageService::class . '::insertLanguageLog().');
    if (!is_string($lang_desc) || !is_string($lang_code) || !is_string($cons_name) || !is_string($def)) {
        return;
    }
    LanguageService::insertLanguageLog($lang_desc, $lang_code, $cons_name, $def);
}
