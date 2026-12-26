<?php

/**
 * A change to a patient's flag was saved, but announcing it failed: a PatientFlagChangedEvent
 * listener threw. The change stays saved, so callers should report it as saved, with a warning
 * that whatever follows flag changes may not have seen it. The listener's exception is the
 * previous exception.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

use OpenEMR\Events\PatientFlags\PatientFlagChangedEvent;

final class PatientFlagChangeNotAnnouncedException extends \RuntimeException
{
    public function __construct(public readonly PatientFlagChangedEvent $event, \Throwable $previous)
    {
        parent::__construct('A saved patient flag change could not be announced', 0, $previous);
    }
}
