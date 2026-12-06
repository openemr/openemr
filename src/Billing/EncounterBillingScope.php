<?php

/**
 * The patient and encounter a fee sheet diagnosis write is confined to, read
 * from the session rather than the request, and the user making the write.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class EncounterBillingScope
{
    private function __construct(
        public int $pid,
        public int $encounter,
        public string $user,
    ) {
    }

    /**
     * Null when the session has no open patient and encounter, or no signed-in user.
     */
    public static function fromSession(SessionInterface $session): ?self
    {
        $pid = self::parseId($session->get('pid'));
        $encounter = self::parseId($session->get('encounter'));
        $user = $session->get('authUser');
        if ($pid === null || $encounter === null || !is_string($user) || $user === '') {
            return null;
        }
        return new self($pid, $encounter, $user);
    }

    /**
     * A positive whole-number id, or null for anything else ("1.5", "1e3", "", arrays).
     */
    public static function parseId(mixed $value): ?int
    {
        $id = match (true) {
            is_int($value) => $value,
            is_string($value) && ctype_digit($value) => (int) $value,
            default => 0,
        };
        return $id > 0 ? $id : null;
    }

    /**
     * encounters/coding without coding_a covers only encounters the user created,
     * the rule diagnosis.php applies.
     */
    public function mayEdit(bool $canCodeAnyEncounter): bool
    {
        return $canCodeAnyEncounter
            || BillingUtilities::getEncounterCreator($this->pid, $this->encounter) === $this->user;
    }

    /**
     * Deactivates the row only if it belongs to this patient and encounter.
     */
    public function deleteBilling(int $id): void
    {
        BillingUtilities::deleteBillingInEncounter($id, $this->pid, $this->encounter);
    }

    /**
     * Clears the row's justification only if it belongs to this patient and encounter.
     */
    public function clearJustification(int $id): void
    {
        BillingUtilities::clearBillingInEncounter($id, $this->pid, $this->encounter);
    }
}
