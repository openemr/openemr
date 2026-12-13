<?php

/**
 * The colors a patient flag badge can take. Stored in patient_flag_option.badge_style, so the
 * values are the Bootstrap 4 badge modifiers they render as (badge-danger, badge-warning, ...).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

enum BadgeStyle: string
{
    case Danger = 'danger';
    case Warning = 'warning';
    case Info = 'info';
    case Success = 'success';
    case Primary = 'primary';
    case Secondary = 'secondary';
    case Dark = 'dark';
}
