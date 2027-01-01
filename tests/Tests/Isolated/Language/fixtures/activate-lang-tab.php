<?php

/**
 * Stands in for the function interface/language/language.php defines before it
 * loads a tab. That page prints as it loads, so a test can't require it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Cyril Beslay <cicoub13@users.noreply.github.com>
 * @copyright Copyright (c) 2027 Cyril Beslay
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

// @phpstan-ignore openemr.noGlobalNsFunctions (the page calls it as a global function)
function activate_lang_tab(string $linkid): string
{
    return '';
}
