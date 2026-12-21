<?php

/**
 * @package        OpenEMR
 * @link           https://www.open-emr.org
 * @author         Jerry Padgett <sjpadgett@gmail.com>
 * @author         Michael A. Smith <michael@opencoreemr.com>
 * @copyright      Copyright (c) 2025 <sjpadgett@gmail.com>
 * @copyright      Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license        https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\FaxSMS\Controller;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\Background\BackgroundServiceDefinition;
use OpenEMR\Services\Background\BackgroundServiceRegistry;

/**
 * Manages background task operations for Notifications.
 */
class NotificationTaskManager
{
    public function __construct(private readonly BackgroundServiceRegistry $registry = new BackgroundServiceRegistry())
    {
    }

    public function getTaskHours(string $type): int
    {
        $name = match ($type) {
            'email' => 'Notification_Email_Task',
            'sms' => 'Notification_SMS_Task',
            default => null,
        };
        $hours = $name === null ? 0 : ($this->registry->get($name)?->executionIntervalHours() ?? 0);
        return $hours > 0 ? $hours : 24;
    }

    /**
     * Check whether a reminder is eligible to send on this tick.
     *
     * Both parameters use whole-hour granularity. $remainHour is the
     * difference between hours-until-appointment and the configured
     * notification lead time. A value of 0 means "exactly time to send";
     * negative means the ideal send time has passed.
     *
     * $cronIntervalHours is the background-service execution interval
     * converted to hours (via getTaskHours()). Values below 1 are clamped
     * to 1 so the upper bound is never zero-width.
     *
     * Only the upper bound is enforced here: a reminder more than
     * $cronIntervalHours hours before its ideal send time is too early.
     * No lower bound is applied so a missed tick (pod restart, deploy,
     * lead-time change) does not silently drop the reminder. Dedup
     * prevents repeats: the SQL filter excludes events whose
     * pc_sendalertemail/pc_sendalertsms is already 'YES', and recurring
     * events are additionally checked against notification_log keyed on
     * (pc_eid, pc_eventDate, type). The runner is responsible for
     * skipping appointments that have already started.
     */
    public static function isWithinCronWindow(int $remainHour, int $cronIntervalHours): bool
    {
        // Keep a minimum one-hour window for callers that pass a non-positive interval.
        $cronIntervalHours = max(1, $cronIntervalHours);
        return $remainHour <= $cronIntervalHours;
    }

    /**
     * Creates or updates the background Notification task.
     *
     * An explicit interval is in hours. Without one, preserve the stored
     * minutes instead of rounding them through the reminder window.
     *
     * Returns true when a new service row was created, false when an
     * existing row was updated (or when $type is invalid). Uses
     * BackgroundServiceRegistry so the admin's enable/disable toggle is
     * preserved on re-registration.
     */
    public function manageService($type, $hours = 0): bool
    {
        if ($type == 'sms') {
            $name = 'Notification_SMS_Task';
            $fn = 'doSmsNotificationTask';
        } elseif ($type == 'email') {
            $name = 'Notification_Email_Task';
            $fn = 'doEmailNotificationTask';
        } else {
            return false;
        }

        $isNew = $this->registry->get($name) === null;
        $minutes = is_numeric($hours) ? round((float) $hours * 60) : 0;
        // execute_interval is a signed INT. Invalid overrides keep the stored schedule.
        $hasOverride = $minutes > 0 && $minutes <= 2_147_483_647;

        $this->registry->register(new BackgroundServiceDefinition(
            name: $name,
            title: 'Scheduled Automated Notifications',
            function: $fn,
            requireOnce: '/interface/modules/custom_modules/oe-module-faxsms/library/run_notifications.php',
            executeInterval: $hasOverride ? (int) $minutes : 24 * 60,
            sortOrder: 100,
            active: false,
        ), preservePositiveInterval: !$hasOverride);

        return $isNew;
    }

    /**
     * Deletes the background Notification task.
     */
    public function deleteService($type)
    {
        if ($type == 'sms') {
            $name = 'Notification_SMS_Task';
        } elseif ($type == 'email') {
            $name = 'Notification_Email_Task';
        } else {
            return false;
        }

        $sql = "DELETE FROM `background_services` WHERE `name` = ?";
        sqlStatementNoLog($sql, [$name]);
    }

    /**
     * Enables the background Notification task.
     */
    public function enableService($type, $period = 24)
    {
        if ($type == 'sms') {
            $name = 'Notification_SMS_Task';
        } elseif ($type == 'email') {
            $name = 'Notification_Email_Task';
        } else {
            return false;
        }
        $this->manageService($type, $period);

        $sql = "UPDATE `background_services` SET `active` = '1' WHERE `name` = ?";
        sqlStatementNoLog($sql, [$name]);
    }

    /**
     * Disables the background Notification task.
     */
    public function disableService($type)
    {
        if ($type == 'sms') {
            $name = 'Notification_SMS_Task';
        } elseif ($type == 'email') {
            $name = 'Notification_Email_Task';
        } else {
            return false;
        }

        $sql = "UPDATE `background_services` SET `active` = '0' WHERE `name` = ?";
        sqlStatementNoLog($sql, [$name]);
    }

    public function getServiceStatus($type): false|array
    {
        $name = match ($type) {
            'sms' => 'Notification_SMS_Task',
            'email' => 'Notification_Email_Task',
            default => null,
        };

        if ($name === null) {
            return false;
        }

        $sql = "SELECT * FROM `background_services` WHERE `name` = ? LIMIT 1";
        $result[$type] = QueryUtils::fetchRecordsNoLog($sql, [$name])[0] ?? false;

        return $result;
    }
}
