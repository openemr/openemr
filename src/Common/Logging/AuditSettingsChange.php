<?php

/**
 * Audits a globals save that turns audit logging or forced break-glass
 * logging on or off, for tamper resistance.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;

final readonly class AuditSettingsChange
{
    private const SETTINGS = ['enable_auditlog', 'gbl_force_log_breakglass'];

    /**
     * @param array<string, bool> $before
     */
    private function __construct(private array $before)
    {
    }

    /** Captures the settings as they were when the request started. */
    public static function before(OEGlobalsBag $globals): self
    {
        $before = [];
        foreach (self::SETTINGS as $name) {
            $before[$name] = $globals->getBoolean($name);
        }
        return new self($before);
    }

    /** Reads the saved settings, so call it after the save commits. */
    public function auditSaved(EventAuditLogger $auditLogger): void
    {
        foreach ($this->before as $name => $wasOn) {
            $saved = QueryUtils::fetchSingleValue('SELECT `gl_value` FROM `globals` WHERE `gl_name` = ? AND `gl_index` = 0', 'gl_value', [$name]);
            if (($saved === '1') !== $wasOn) {
                $auditLogger->auditSQLAuditTamper($name, $saved);
            }
        }
    }
}
