<?php

/**
 * Sent after a change to a patient's flag is saved, so other parts of OpenEMR (tasks, rules, a
 * module) can act on it without polling the flag tables.
 *
 * It is sent once the change's transaction has committed, so a change that was rolled back is
 * never announced. When the caller wraps setFlag() in a transaction of its own (a smart
 * transaction), the event goes out before that outer transaction commits. A listener that throws
 * doesn't undo the change, which is already saved: setFlag() throws
 * PatientFlagChangeNotAnnouncedException, wrapping the listener's exception, so the caller can
 * report the change as saved.
 *
 * Clearing a flag that had no answer changes nothing and sends no event. Setting the same answer
 * again does send one (it restarts the answer's days valid), with the same old and new answer.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\PatientFlags;

use OpenEMR\Services\PatientFlags\FlagChangeSource;
use OpenEMR\Services\PatientFlags\FlagDefinitionId;
use OpenEMR\Services\PatientFlags\FlagOptionId;
use OpenEMR\Services\PatientFlags\PatientId;
use OpenEMR\Services\PatientFlags\UserId;
use Symfony\Contracts\EventDispatcher\Event;

final class PatientFlagChangedEvent extends Event
{
    public const EVENT_NAME = 'patient_flag.changed';

    /**
     * @param ?FlagOptionId $oldOptionId the answer stored before the change, even if it had lapsed; null when there was none
     * @param ?FlagOptionId $newOptionId the answer after the change; null when the flag was cleared
     * @param ?string $newOptionCode the new answer's code; null when it has none or the flag was cleared
     * @param UserId $userId the user who made or confirmed the change
     * @param ?\DateTimeImmutable $expiresAt when the new answer lapses; null when it never does or the flag was cleared
     */
    public function __construct(
        public readonly PatientId $pid,
        public readonly FlagDefinitionId $definitionId,
        public readonly ?FlagOptionId $oldOptionId,
        public readonly ?FlagOptionId $newOptionId,
        public readonly ?string $newOptionCode,
        public readonly UserId $userId,
        public readonly FlagChangeSource $source,
        public readonly ?int $sourceId,
        public readonly \DateTimeImmutable $changedAt,
        public readonly ?\DateTimeImmutable $expiresAt,
    ) {
    }
}
