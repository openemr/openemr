<?php

/**
 * Whether the task list is turned on: Administration > Config > Features > Disable Tasks. With it
 * turned off, the Tasks page, menu items, tab bar count, dashboard card, background sweep and
 * modules' task requests are gone; the FHIR Task API stays, since referrals and questionnaires
 * keep their tasks through it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use Symfony\Component\HttpFoundation\ParameterBag;

final class TaskFeature
{
    /** The global that turns the task list off; it is on unless this is set. */
    public const DISABLE_GLOBAL = 'disable_tasks';

    /** Whether tasks are turned on in these settings (OEGlobalsBag at the call site). */
    public static function isOn(ParameterBag $globals): bool
    {
        return !$globals->getBoolean(self::DISABLE_GLOBAL);
    }
}
