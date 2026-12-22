<?php

/**
 * The views opened from the badges at the top of the page, left of the open
 * patients: Calendar, Finder, Flow Board, Recalls, Messages and Tasks, the
 * pages that are about no one patient. Calendar and Finder are always there;
 * Flow Board, Recalls, Messages and Tasks are worklists, which the user adds
 * from the Worklists menu and removes with their x (Flow Board is there until
 * the user first changes their worklists). Each shows no patient, and while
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
use OpenEMR\Services\Globals\UserSettingsService;

/**
 * Backed by the name of the view's tab, which the page's script uses.
 */
enum HomeView: string
{
    case Calendar = 'cal';
    case Finder = 'fin';
    case FlowBoard = 'flb';
    case Recalls = 'rcb';
    case Messages = 'msg';
    case Tasks = 'tsk';

    /**
     * The user setting that lists the worklists on the user's badge row (patient-tabs.js
     * saves it as their names, comma separated, through library/ajax/user_settings.php).
     */
    public const PINNED_SETTING = 'patient_tabs_worklists';

    /**
     * Whether the user adds and removes the view's badge (Flow Board, Recalls, Messages,
     * Tasks), rather than it always being on the badge row.
     */
    public function isWorklist(): bool
    {
        return match ($this) {
            self::Calendar, self::Finder => false,
            self::FlowBoard, self::Recalls, self::Messages, self::Tasks => true,
        };
    }

    /**
     * The worklists on the row of a user who has never added or removed one: the Flow Board,
     * so a clinic that runs on it finds it where it was.
     *
     * @return list<self>
     */
    public static function defaultWorklists(): array
    {
        return [self::FlowBoard];
    }

    /**
     * The worklists named in a saved PINNED_SETTING value, or the defaults when nothing is
     * saved (null). An empty value means the user removed them all. Anything that is not a
     * worklist is ignored.
     *
     * @return list<self>
     */
    public static function pinnedWorklists(?string $saved): array
    {
        if ($saved === null) {
            return self::defaultWorklists();
        }
        $views = [];
        foreach (explode(',', $saved) as $name) {
            $view = self::tryFrom(trim($name));
            if ($view !== null && $view->isWorklist() && !in_array($view, $views, true)) {
                $views[] = $view;
            }
        }
        return $views;
    }

    /**
     * The worklists on the logged-in user's badge row. Only the user's own setting counts:
     * library/ajax/user_settings.php also saves the first value anyone saves as the default
     * (user 0), and one user's worklists are not everyone's.
     *
     * @return list<self>
     */
    public static function pinnedWorklistsOfCurrentUser(): array
    {
        // The session holds the logged-in user's ID as an int or a digit string.
        $raw = UserSettingsService::effectiveUser(null);
        $user = is_int($raw) ? $raw : (is_string($raw) && ctype_digit($raw) ? (int) $raw : 0);
        if ($user <= 0) {
            return [];
        }
        $saved = UserSettingsService::getUserSetting(self::PINNED_SETTING, $user, $user);
        return self::pinnedWorklists(is_string($saved) ? $saved : null);
    }

    /**
     * The page, relative to the web root.
     */
    public function url(): string
    {
        return match ($this) {
            self::Calendar => '/interface/main/main_info.php',
            self::Finder => '/interface/main/finder/dynamic_finder.php',
            self::FlowBoard => '/interface/patient_tracker/patient_tracker.php?skip_timeout_reset=1',
            self::Recalls => '/interface/main/messages/messages.php?go=Recalls',
            self::Messages => '/interface/main/messages/messages.php?form_active=1',
            self::Tasks => '/interface/main/tasks/tasks.php',
        };
    }

    /**
     * The access the view needs: any one of these access control sections and values.
     *
     * @return non-empty-list<array{string, string}>
     */
    public function acl(): array
    {
        return match ($this) {
            self::Calendar, self::FlowBoard, self::Recalls => [['patients', 'appt']],
            self::Finder => [['patients', 'demo']],
            self::Messages => [['patients', 'notes']],
            self::Tasks => [['patients', 'med'], ['patients', 'notes']],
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
            self::Recalls => ['disable_rcb'],
            self::Messages => [],
            self::Tasks => ['disable_tasks'],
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
            static fn(self $view): bool => array_filter($view->acl(), static fn(array $acl): bool => $allowed(...$acl)) !== []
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
