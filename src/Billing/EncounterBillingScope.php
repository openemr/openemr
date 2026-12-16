<?php

/**
 * Permission to change billing rows in the session's open encounter. The only
 * way to get one is authorize(), which applies the encounter ownership rule,
 * and its writes reach only rows in that patient's encounter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use OpenEMR\Common\Database\QueryUtils;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class EncounterBillingScope
{
    private function __construct(
        public int $pid,
        public int $encounter,
    ) {
    }

    /**
     * Reads the patient, encounter and user from the session, never the request.
     * Without encounters/coding_a, only the encounter's creator may edit it, the
     * rule diagnosis.php applies.
     */
    public static function authorize(
        SessionInterface $session,
        bool $canCodeAnyEncounter,
    ): self|EncounterBillingRefusal {
        $pid = self::parseId($session->get('pid'));
        $encounter = self::parseId($session->get('encounter'));
        $user = $session->get('authUser');
        if ($pid === null || $encounter === null || !is_string($user) || $user === '') {
            return EncounterBillingRefusal::NoActiveEncounter;
        }
        if (!$canCodeAnyEncounter && self::encounterCreator($pid, $encounter) !== $user) {
            return EncounterBillingRefusal::NotEncounterCreator;
        }
        return new self($pid, $encounter);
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
     * Deactivates the row only if it belongs to this patient and encounter.
     */
    public function deleteBilling(int $id): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE billing SET activity = 0 WHERE id = ? AND pid = ? AND encounter = ?',
            [$id, $this->pid, $this->encounter],
        );
    }

    /**
     * Clears the row's justification only if it belongs to this patient and encounter.
     */
    public function clearJustification(int $id): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE billing SET justify = ''
            WHERE id = ? AND pid = ? AND encounter = ?
            SQL,
            [$id, $this->pid, $this->encounter],
        );
    }

    /**
     * The user on the encounter's newpatient form, or null when it has none.
     */
    private static function encounterCreator(int $pid, int $encounter): ?string
    {
        $user = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT user FROM forms
            WHERE pid = ? AND encounter = ? AND formdir = 'newpatient' AND deleted = 0
            ORDER BY id
            LIMIT 1
            SQL,
            'user',
            [$pid, $encounter],
        );
        return is_string($user) ? $user : null;
    }
}
