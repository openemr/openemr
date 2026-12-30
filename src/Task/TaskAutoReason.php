<?php

/**
 * Why OpenEMR changed a task on its own, kept with the change in its history (task_note.text).
 * The history shows each one in the reader's language, so the stored value is a code, not text.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

enum TaskAutoReason: string
{
    /** Overdue for longer than its queue allows. */
    case Escalated = 'openemr:escalated';

    /** The result it was opened for was marked reviewed. */
    case ResultReviewed = 'openemr:result-reviewed';

    /** The patient's request it was opened for was approved or denied. */
    case RequestDecided = 'openemr:request-decided';

    /** The patient's request it was opened for was withdrawn. */
    case RequestCancelled = 'openemr:request-cancelled';

    /** The module that asked for it says its work is dealt with. */
    case SourceResolved = 'openemr:source-resolved';

    /** A value in the result it was opened for came back abnormal after the task was. */
    case AbnormalResult = 'openemr:abnormal-result';

    /** The portal message it was opened for was read, answered or finished by staff. */
    case MessageHandled = 'openemr:message-handled';

    /** The portal message it was opened for was deleted. */
    case MessageDeleted = 'openemr:message-deleted';

    /** The patient's flag it was opened for no longer has the answer that called for it. */
    case FlagChanged = 'openemr:flag-changed';

    /** The patient's flag it was opened to renew was answered again. */
    case FlagRenewed = 'openemr:flag-renewed';
}
