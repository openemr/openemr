<?php

/**
 * Writes the direct-message-check rows of the audit log, which operators search by their text.
 *
 * @package   OpenEMR
 * @author    EMR Direct <https://www.emrdirect.com/>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2013, 2021 EMR Direct <https://www.emrdirect.com/>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\DirectMessaging;

use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\Common\Logging\EventAuditLogger;
use Psr\Log\LoggerInterface;

final readonly class PhiMailAuditLog
{
    private const EVENT = 'direct-message-check';
    private const USER = 'phimail-service';

    public function __construct(
        private EventAuditLogger $auditLogger,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Write an audit row.
     *
     * @param bool $failing true when the caller is about to report a check
     *     failure. A failed audit write is then logged instead of thrown, so it
     *     cannot replace that failure. On every other path it propagates, so a
     *     broken audit log fails the run.
     * @throws DbalException when the row cannot be written and $failing is false
     */
    public function record(bool $success, string $text, ?int $patientId = 0, bool $failing = false): void
    {
        if (!$success) {
            $this->logger->error('phiMail {event}: {text}', ['event' => self::EVENT, 'text' => $text, 'pid' => $patientId]);
        }
        try {
            $this->auditLogger->newEvent(self::EVENT, self::USER, 0, $success ? 1 : 0, $text, $patientId);
        } catch (DbalException $e) {
            if (!$failing) {
                throw $e;
            }
            $this->logger->error('phiMail could not write the audit row', ['event' => self::EVENT, 'exception' => $e]);
        }
    }
}
