<?php

/**
 * Settings for a form's action bar
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2024 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

use OpenEMR\Core\OEGlobalsBag;

class FormActionBarSettings
{
    const ACTION_BAR_DISPLAY_FORM_TOP = '0';
    const ACTION_BAR_DISPLAY_FORM_BOTTOM = '1';

    // TODO: @adunsulag demographics_full.php does NOT like the TOP_AND_BOTTOM option so going to skip this for now as a valid setting.
    const ACTION_BAR_DISPLAY_FORM_TOP_AND_BOTTOM = '2';

    /**
     * Link target that leaves an encounter form without saving it.
     */
    public const EXIT_URL = 'javascript:parent.closeTab(window.name, false)';

    public static function getGlobalSettingsList(): array
    {
        return [
            self::ACTION_BAR_DISPLAY_FORM_TOP => xl('Top of Form (default)')
            ,self::ACTION_BAR_DISPLAY_FORM_BOTTOM => xl('Bottom of Form')
//            ,self::ACTION_BAR_DISPLAY_FORM_TOP_AND_BOTTOM => xl('Top and Bottom of Form')
        ];
    }

    public static function getDefaultSetting(): string
    {
        return self::ACTION_BAR_DISPLAY_FORM_TOP;
    }

    public static function shouldDisplayTopActionBar(): bool
    {
        // probably could make this more efficient by doing integer position comparisons, but the global values are stored as strings...
        return OEGlobalsBag::getInstance()->get('form_actionbar_position') == self::ACTION_BAR_DISPLAY_FORM_TOP
            || OEGlobalsBag::getInstance()->get('form_actionbar_position') == self::ACTION_BAR_DISPLAY_FORM_TOP_AND_BOTTOM;
    }
    public static function shouldDisplayBottomActionBar(): bool
    {
        return OEGlobalsBag::getInstance()->get('form_actionbar_position') == self::ACTION_BAR_DISPLAY_FORM_BOTTOM
            || OEGlobalsBag::getInstance()->get('form_actionbar_position') == self::ACTION_BAR_DISPLAY_FORM_TOP_AND_BOTTOM;
    }
}
