<?php

/**
 * Checks the signed-in user's `sensitivities` permission for an encounter before a page shows,
 * changes, or opens it.
 *
 * An encounter's sensitivity (`form_encounter.sensitivity`, such as `high`) is a permission the
 * user must hold to see anything recorded in it, as the encounter screens check it. Form scripts
 * that can be reached directly, without the encounter screen in front of them, take the check
 * through this class. It also refuses an encounter the patient does not have. With a therapy group
 * open instead of a patient, it checks the group's encounter (`form_groups_encounter.sensitivity`).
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
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\TherapyGroupSessionUtil;
use OpenEMR\Services\EncounterSensitivityLookupInterface;
use OpenEMR\Services\EncounterService;

final readonly class EncounterSensitivityGuard
{
    private EncounterSensitivityLookupInterface $sensitivityLookup;

    /** @var \Closure(string): bool */
    private \Closure $allowsSensitivity;

    /** @var \Closure(): ?int */
    private \Closure $openGroupId;

    /**
     * @param ?EncounterSensitivityLookupInterface $sensitivityLookup looks up the encounter's
     *        sensitivity; by default the EncounterService
     * @param ?\Closure(string): bool $allowsSensitivity whether the user holds this sensitivity;
     *        by default the user's `sensitivities` ACL
     * @param ?\Closure(): ?int $openGroupId the therapy group open in place of a patient, or null;
     *        by default the session's, as `interface/globals.php` sets `$attendant_type`
     */
    public function __construct(
        ?EncounterSensitivityLookupInterface $sensitivityLookup = null,
        ?\Closure $allowsSensitivity = null,
        ?\Closure $openGroupId = null,
    ) {
        $this->sensitivityLookup = $sensitivityLookup ?? new EncounterService();
        $this->allowsSensitivity = $allowsSensitivity
            ?? static fn(string $sensitivity): bool => AclMain::aclCheckCore('sensitivities', $sensitivity);
        $this->openGroupId = $openGroupId
            ?? static fn(): ?int => PatientSessionUtil::getPid() === 0 ? TherapyGroupSessionUtil::getGroupId() : null;
    }

    /**
     * Whether the user may see the patient's encounter. No encounter (0) and an encounter with no
     * sensitivity need no permission. An encounter the patient does not have is refused, so a
     * request cannot pair a patient the user may open with another patient's encounter.
     *
     * With no patient (pid 0) and a therapy group open, the encounter is the group's, and the
     * same rules apply to the group's encounters. With neither, any encounter is refused.
     *
     * @throws \RuntimeException when the sensitivity lookup fails, so callers fail closed
     */
    public function mayOpen(int $pid, int $encounter): bool
    {
        if ($encounter <= 0) {
            return true;
        }
        $sensitivity = $pid === 0
            ? $this->groupSensitivity($encounter)
            : $this->sensitivityLookup->getSensitivity($pid, $encounter);
        if ($sensitivity === null) {
            return false;
        }
        return $sensitivity === '' || ($this->allowsSensitivity)($sensitivity);
    }

    /**
     * Whether the user may see the encounter that holds a form: the form's own encounter, which
     * need not be the session's, or the session's encounter for a new form (form id 0). An
     * existing form whose encounter is unknown is refused.
     *
     * @param ?int $formEncounter the encounter of the form's `forms` row; null when it has none
     */
    public function mayOpenForm(int $pid, int $formId, ?int $formEncounter, int $sessionEncounter): bool
    {
        if ($formId <= 0) {
            return $this->mayOpen($pid, $sessionEncounter);
        }
        return $formEncounter !== null && $this->mayOpen($pid, $formEncounter);
    }

    /**
     * Ends the request with an audited 403 page unless the user may see the encounter that
     * holds the form, as mayOpenForm() decides.
     *
     * @param ?int $formEncounter the encounter of the form's `forms` row; null when it has none
     */
    public function requireMayOpenForm(int $pid, int $formId, ?int $formEncounter, int $sessionEncounter): void
    {
        if ($this->mayOpenForm($pid, $formId, $formEncounter, $sessionEncounter)) {
            return;
        }
        AccessDeniedHelper::denyWithTemplate(
            sprintf('Form %d in an encounter of patient %d needs a sensitivity permission the user lacks', $formId, $pid),
            xl('Not authorized'),
        );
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

    /**
     * The sensitivity of the open therapy group's encounter, or null when no group is open or the
     * group has no such encounter.
     */
    private function groupSensitivity(int $encounter): ?string
    {
        $groupId = ($this->openGroupId)();
        if ($groupId === null) {
            return null;
        }
        return $this->sensitivityLookup->getGroupSensitivity($groupId, $encounter);
    }
}
