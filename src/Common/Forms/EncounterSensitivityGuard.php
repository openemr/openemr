<?php

/**
 * Checks the signed-in user's `sensitivities` permission for an encounter before a page shows,
 * changes, or opens it.
 *
 * An encounter's sensitivity (`form_encounter.sensitivity`, such as `high`) is a permission the
 * user must hold to see anything recorded in it, as the encounter screens check it. Form scripts
 * that can be reached directly, without the encounter screen in front of them, take the check
 * through this class, so they refuse the same encounters the encounter screens do.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Services\EncounterSensitivityLookupInterface;
use OpenEMR\Services\EncounterService;

final readonly class EncounterSensitivityGuard
{
    private EncounterSensitivityLookupInterface $sensitivityLookup;

    /** @var \Closure(string): bool */
    private \Closure $allowsSensitivity;

    /**
     * @param ?EncounterSensitivityLookupInterface $sensitivityLookup looks up the encounter's
     *        sensitivity; by default the EncounterService
     * @param ?\Closure(string): bool $allowsSensitivity whether the user holds this sensitivity;
     *        by default the user's `sensitivities` ACL
     */
    public function __construct(?EncounterSensitivityLookupInterface $sensitivityLookup = null, ?\Closure $allowsSensitivity = null)
    {
        $this->sensitivityLookup = $sensitivityLookup ?? new EncounterService();
        $this->allowsSensitivity = $allowsSensitivity
            ?? static fn(string $sensitivity): bool => AclMain::aclCheckCore('sensitivities', $sensitivity);
    }

    /**
     * Whether the user may see the patient's encounter. No encounter (0) and an encounter with no
     * sensitivity need no permission. An encounter the patient does not have is refused, so a
     * request cannot pair a patient the user may open with another patient's encounter.
     *
     * @throws \RuntimeException when the sensitivity lookup fails, so callers fail closed
     */
    public function mayOpen(int $pid, int $encounter): bool
    {
        if ($encounter <= 0) {
            return true;
        }
        $sensitivity = $this->sensitivityLookup->getSensitivity($pid, $encounter);
        if ($sensitivity === null) {
            return false;
        }
        return $sensitivity === '' || ($this->allowsSensitivity)($sensitivity);
    }

    /**
     * Ends the request with an audited 403 page unless the user may see the patient's encounter.
     */
    public function requireMayOpen(int $pid, int $encounter): void
    {
        if ($this->mayOpen($pid, $encounter)) {
            return;
        }
        AccessDeniedHelper::denyWithTemplate(
            sprintf('Encounter %d of patient %d needs a sensitivity permission the user lacks', $encounter, $pid),
            xl('Not authorized'),
        );
    }
}
