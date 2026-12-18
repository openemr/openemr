<?php

/**
 * The views opened from the badges at the top of the page, left of the open
 * patients: Calendar, Finder and Flow Board. Each shows no patient, and while
 * one is shown the patient bar and the tab row are hidden
 * (public/js/patient-tabs/patient-tabs.js). They replace the menu items that
 * opened the same pages, so each asks what those items asked.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tabs;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Core\OEGlobalsBag;

/**
 * Backed by the name of the view's tab, which the page's script uses.
 */
enum HomeView: string
{
    case Calendar = 'cal';
    case Finder = 'fin';
    case FlowBoard = 'flb';

    /**
     * The page, relative to the web root.
     */
    public function url(): string
    {
        return match ($this) {
            self::Calendar => '/interface/main/main_info.php',
            self::Finder => '/interface/main/finder/dynamic_finder.php',
            self::FlowBoard => '/interface/patient_tracker/patient_tracker.php?skip_timeout_reset=1',
        };
    }

    /**
     * The access control section and value the view needs.
     *
     * @return array{string, string}
     */
    public function acl(): array
    {
        return match ($this) {
            self::Calendar, self::FlowBoard => ['patients', 'appt'],
            self::Finder => ['patients', 'demo'],
        };
    }

    /**
     * Globals that, when set, turn the view off.
     *
     * @return list<string>
     */
    public function disabledBy(): array
    {
        return match ($this) {
            self::Calendar => ['disable_calendar'],
            self::Finder => [],
            self::FlowBoard => ['disable_pat_trkr', 'disable_calendar'],
        };
    }

    /**
     * The views the user may open, in badge order.
     *
     * @param \Closure(string, string): bool $allowed whether the user has this access
     * @param \Closure(string): bool $isSet whether this global is set
     * @return list<self>
     */
    public static function available(\Closure $allowed, \Closure $isSet): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn(self $view): bool => $allowed(...$view->acl())
                && array_filter($view->disabledBy(), $isSet) === [],
        ));
    }

    /**
     * The views the logged-in user may open on this site.
     *
     * @return list<self>
     */
    public static function availableToCurrentUser(): array
    {
        $globals = OEGlobalsBag::getInstance();
        return self::available(
            static fn(string $section, string $value): bool => AclMain::aclCheckCore($section, $value),
            static fn(string $global): bool => $globals->getBoolean($global),
        );
    }
}
