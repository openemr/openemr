<?php

/**
 * Checks the signed-in user's `sensitivities` permission for an encounter before a page shows,
 * changes, or opens it.
 *
 * An encounter's sensitivity (`form_encounter.sensitivity`, such as `high`) is a permission the
 * user must hold to see anything recorded in it, as the encounter screens check it. Every page
 * that reads or writes an encounter's forms, and every page that makes an encounter the
 * session's, takes the check through this class, so a page reached directly and the wrapper that
 * normally loads it refuse the same encounters.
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
use OpenEMR\Services\EncounterService;

final readonly class EncounterSensitivityGuard
{
    /** @var \Closure(string): bool */
    private \Closure $allowsSensitivity;

    /** @var \Closure(int, int): ?string */
    private \Closure $sensitivityOf;

    /**
     * @param ?\Closure(string): bool $allowsSensitivity whether the user holds this sensitivity;
     *        by default the user's `sensitivities` ACL
     * @param ?\Closure(int, int): ?string $sensitivityOf the sensitivity of the patient's
     *        encounter, null when there is no such encounter; must throw when the lookup fails
     */
    public function __construct(?\Closure $allowsSensitivity = null, ?\Closure $sensitivityOf = null)
    {
        $this->allowsSensitivity = $allowsSensitivity
            ?? static fn(string $sensitivity): bool => AclMain::aclCheckCore('sensitivities', $sensitivity);
        $this->sensitivityOf = $sensitivityOf
            ?? static fn(int $pid, int $encounter): ?string => (new EncounterService())->getSensitivity($pid, $encounter);
    }

    /**
     * Whether the user may see the patient's encounter. No encounter (0), an encounter the patient
     * does not have, and one with no sensitivity need no permission.
     *
     * @throws \RuntimeException when the sensitivity lookup fails, so callers fail closed
     */
    public function mayOpen(int $pid, int $encounter): bool
    {
        if ($encounter <= 0) {
            return true;
        }
        $sensitivity = ($this->sensitivityOf)($pid, $encounter);
        return $sensitivity === null || $sensitivity === '' || ($this->allowsSensitivity)($sensitivity);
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
