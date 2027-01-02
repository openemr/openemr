<?php

/**
 * Encounter-form access guard.
 *
 * Confirms that a form identified by (form_id, formdir) belongs to the
 * session's active patient, or to the therapy group open in place of one (and
 * optionally, to the session's active encounter).
 * Intended to be called at the top of form entry-point scripts
 * (`interface/forms/<form>/save.php`, `view.php`, `new.php`, and equivalents)
 * that read the form id from the request.
 *
 * Generalization of the portal-only guard previously offered by
 * `CoreFormToPortalUtility::confirmFormBootstrapPatient`. Where a form
 * has additional invariants (e.g. eye_mag's per-encounter binding), the
 * caller can opt into encounter enforcement via the fourth argument.
 *
 * Design: the ownership comparison is isolated in the pure
 * `isFormOwnedBySession()` method (unit-testable, no DB, no session, no
 * process termination). `assertFormBelongsToSessionPatient()` composes
 * the pure check with a DB fetch and terminates the request on mismatch
 * via `AccessDeniedHelper::deny()`.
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
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\TherapyGroupSessionUtil;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Response;

final class EncounterFormAccess
{
    /** The levels of `groups|glog` that open a therapy group's encounter page. */
    private const GROUP_LOG_VIEW_LEVELS = ['view', 'write'];

    /**
     * Pure comparison: does the form's owner pid/encounter permit access from
     * the given session pid/encounter?
     *
     * A `null` $ownerPid represents "form not found" (fetch returned no row);
     * that case always returns false. A `$sessionPid <= 0` means "no active
     * patient in session" (PatientSessionUtil::getPid() sentinel); also always
     * denies. Encounter enforcement only fires when `$sessionEncounter` is
     * non-null (opt-in per caller); when omitted, the check is pid-only.
     */
    public static function isFormOwnedBySession(
        ?int $ownerPid,
        int $sessionPid,
        ?int $ownerEncounter = null,
        ?int $sessionEncounter = null,
    ): bool {
        if ($sessionPid <= 0 || $ownerPid === null || $ownerPid !== $sessionPid) {
            return false;
        }

        if ($sessionEncounter !== null && $ownerEncounter !== $sessionEncounter) {
            return false;
        }

        return true;
    }

    /**
     * Confirm the form belongs to the session patient, or to the open therapy
     * group (and optionally the session encounter). Terminates the request
     * with an audit-logged 404 on mismatch, via `AccessDeniedHelper::deny()`.
     *
     * Callers pass the form-scoped identifiers they already have on hand.
     * The check is skipped when `$formId` is not a positive integer — this
     * covers the "new form being created" case (no existing row to verify)
     * as well as absent/malformed request input. `int|false|null` is chosen
     * to accept `filter_input(..., FILTER_VALIDATE_INT)` directly so callers
     * do not need to widen the value before calling.
     *
     * @param int|false|null $formId           The `forms.form_id` of the target row.
     * @param string         $formDir          The `forms.formdir` of the target row.
     * @param int|null       $sessionPid       Session's active patient id. Defaults to `$_SESSION['pid']`.
     * @param int|null       $sessionEncounter If non-null, additionally require the form's encounter to match.
     */
    public static function assertFormBelongsToSessionPatient(
        int|false|null $formId,
        string $formDir,
        ?int $sessionPid = null,
        ?int $sessionEncounter = null,
    ): void {
        if (!is_int($formId) || $formId <= 0) {
            return;
        }

        $sessionPid ??= PatientSessionUtil::getPid();
        $owner = self::fetchOpenFormOwner($formId, $formDir, $sessionPid, $sessionEncounter);

        if ($owner === null || ($sessionEncounter !== null && $owner['encounter'] !== $sessionEncounter)) {
            AccessDeniedHelper::deny(
                sprintf('Form %d/%s not accessible by session pid %d', $formId, $formDir, $sessionPid),
                'security-access',
                Response::HTTP_NOT_FOUND,
            );
        }
    }

    /**
     * For a page that shows one saved form at its own URL: apply the checks view_form.php makes
     * before it shows that form, and return the form's id. The user needs the form's permission,
     * the form must belong to the session patient, and the user must hold the sensitivity of the
     * session's encounter and the form's. Ends the request with an audited 403 or 404 otherwise.
     *
     * @param InputBag<string> $query
     */
    public static function requireViewableForm(InputBag $query, string $idKey, string $formDir, string $pageTitle): int
    {
        if (!AclMain::aclCheckForm($formDir)) {
            AccessDeniedHelper::denyWithTemplate('ACL check failed for form: ' . $formDir, $pageTitle);
        }

        $formId = self::requirePositiveFormId(self::requestId($query, $idKey), $formDir);
        self::requireOpenPatientAndEncounter($formId, $formDir);

        return $formId;
    }

    /**
     * For a page that shows an encounter form, saved or blank: apply the checks load_form.php and
     * view_form.php make before they include it, and return the form's id, 0 for a blank form.
     * Ends the request with an audited 403 or 404 otherwise.
     *
     * @param InputBag<string> $query
     */
    public static function requireViewAccess(InputBag $query, string $idKey, string $formDir): int
    {
        FormAclGuard::assertCanView($formDir);
        $formId = self::requireRequestId($query, $idKey, $formDir);
        self::requireOpenPatientAndEncounter($formId, $formDir);

        return $formId;
    }

    /**
     * For a page that saves an encounter form: requireViewAccess(), but the user needs the levels
     * the encounter page asks for before it offers to add a form (id 0) or edit one.
     *
     * @param InputBag<string> $query
     */
    public static function requireSaveAccess(InputBag $query, string $idKey, string $formDir): int
    {
        $formId = self::requireRequestId($query, $idKey, $formDir);
        FormAclGuard::assertCanSave($formDir, $formId);
        self::requireOpenPatientAndEncounter($formId, $formDir);

        return $formId;
    }

    /**
     * For a therapy group's own pages: ends the request with an audited 404 unless a group is open
     * in place of a patient, or a 403 unless the user holds the group encounter log at one of these
     * levels. Returns the group's id.
     *
     * @param list<string> $levels
     */
    public static function requireOpenGroup(string $formDir, array $levels = self::GROUP_LOG_VIEW_LEVELS): int
    {
        $groupId = self::openGroupId(PatientSessionUtil::getPid());
        if ($groupId === null) {
            AccessDeniedHelper::deny(
                sprintf('No therapy group open for %s', $formDir),
                'security-access',
                Response::HTTP_NOT_FOUND,
            );
        }
        self::requireGroupLog($levels);

        return $groupId;
    }

    /**
     * @param list<string> $levels
     */
    private static function requireGroupLog(array $levels): void
    {
        if (!self::holdsGroupLog($levels)) {
            AccessDeniedHelper::denyWithTemplate('ACL check failed for groups/glog', xl('Group Encounter Form'));
        }
    }

    /**
     * @param list<string> $levels
     */
    private static function holdsGroupLog(array $levels): bool
    {
        return AclMain::aclCheckCore('groups', 'glog', '', $levels);
    }

    /**
     * Ends the request unless a saved form belongs to the session patient and the user holds the
     * sensitivity of the session's encounter and of the form's own, which can differ. With a
     * therapy group open in place of a patient, the same goes for the group, and the user needs
     * the group encounter log, as on the encounter page.
     */
    private static function requireOpenPatientAndEncounter(int $formId, string $formDir): void
    {
        $pid = PatientSessionUtil::getPid();
        $encounter = EncounterSessionUtil::getEncounter();
        if (self::openGroupId($pid) !== null) {
            self::requireGroupLog(self::GROUP_LOG_VIEW_LEVELS);
        }
        self::assertFormBelongsToSessionPatient($formId, $formDir, $pid);

        $sensitivityGuard = new EncounterSensitivityGuard();
        $sensitivityGuard->requireMayOpen($pid, $encounter);
        if ($formId > 0) {
            $owner = self::fetchOpenFormOwner($formId, $formDir, $pid, $encounter);
            $sensitivityGuard->requireMayOpenForm($pid, $formId, $owner['encounter'] ?? null, 0);
        }
    }

    /**
     * Parse a request id the way a guard must read it. Returns 0 when absent or empty, the id
     * when it is a canonical decimal, and null for anything else (`00042`, `42abc`, an array)
     * that a later `(int)` cast or SQL comparison would read as a different row than the guard
     * checked.
     *
     * @param InputBag<string> $query
     */
    public static function requestId(InputBag $query, string $key): ?int
    {
        // Read the raw value: getInt() reads `42abc` as 0 and getString() throws on an array.
        $raw = $query->all()[$key] ?? null;
        if ($raw === null || $raw === '') {
            return 0;
        }
        return self::canonicalId($raw);
    }

    /**
     * For a page that adds a form when it gets no id and changes one when it does: requestId(),
     * but a malformed id ends the request with an audited 404, so it is never read as "no id".
     *
     * @param InputBag<string> $query
     */
    public static function requireRequestId(InputBag $query, string $key, string $formDir): int
    {
        $formId = self::requestId($query, $key);
        if ($formId === null) {
            AccessDeniedHelper::deny(
                sprintf('Malformed form id for %s', $formDir),
                'security-access',
                Response::HTTP_NOT_FOUND,
            );
        }
        return $formId;
    }

    /**
     * The id a non-negative int or canonical decimal string (`42`, not `042`, `4.2` or `1e3`)
     * stands for, or null for anything else. Reads database ids as well as request ones.
     */
    public static function canonicalId(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw >= 0 ? $raw : null;
        }
        if (!is_string($raw) || !ctype_digit($raw)) {
            return null;
        }
        $id = (int) $raw;
        return (string) $id === $raw ? $id : null;
    }

    /**
     * Pure predicate: is the given value a positive integer form id?
     *
     * @phpstan-assert-if-true int $formId
     */
    public static function isPositiveFormId(int|false|null $formId): bool
    {
        return is_int($formId) && $formId > 0;
    }

    /**
     * Terminates the request with an audit-logged 404 unless `$formId` is a
     * positive integer. Intended for update-mode branches where a missing or
     * malformed form id should not silently proceed as a no-op UPDATE.
     */
    public static function requirePositiveFormId(int|false|null $formId, string $formDir): int
    {
        if (!self::isPositiveFormId($formId)) {
            AccessDeniedHelper::deny(
                sprintf('Missing or invalid form id for %s', $formDir),
                'security-access',
                Response::HTTP_NOT_FOUND,
            );
        }
        return $formId;
    }

    /**
     * Ends the request with an audited 404 unless a hydrated form still has the id that was
     * checked, or none for a new form. `Controller::populate_object` drops punctuation from
     * the posted names and method names ignore case, so a posted `ID` sets the id as `id` does.
     */
    public static function requireUnchangedFormId(mixed $hydratedId, int $formId, string $formDir): void
    {
        $id = in_array($hydratedId, [null, ''], true) ? 0 : self::canonicalId($hydratedId);
        if ($id !== $formId) {
            AccessDeniedHelper::deny(
                sprintf('Form id changed while saving %s', $formDir),
                'security-access',
                Response::HTTP_NOT_FOUND,
            );
        }
    }

    /**
     * Set a hydrated form object's pid to the session patient. Intended to
     * run after a generic hydration step (e.g. `Controller::populate_object`
     * which iterates `$_POST` and calls `set_$field` for each key), so the
     * persisted row's pid tracks session context rather than whatever the
     * caller submitted.
     *
     * Fails closed (audit-logged 404) when the session has no active patient
     * (`PatientSessionUtil::getPid()` returns a non-positive value) — form
     * save flows require a patient context. `$sessionPid` may be supplied
     * for tests.
     */
    public static function applySessionPidToForm(mixed $form, ?int $sessionPid = null): void
    {
        $sessionPid ??= PatientSessionUtil::getPid();
        if ($sessionPid <= 0) {
            AccessDeniedHelper::deny(
                'Form save attempted without an active patient session',
                'security-access',
                Response::HTTP_NOT_FOUND,
            );
        }
        if (is_object($form) && method_exists($form, 'set_pid')) {
            $form->set_pid($sessionPid);
        }
    }

    /**
     * The patient and encounter a Billing Manager link names, or null when
     * the request is not one.
     *
     * The Billing Manager opens Misc Billing Options for any claim, so the
     * form's patient is often not the open chart; the form switches to the
     * link's patient and encounter when it loads. Only that form honors
     * `isBilling`. For every other form the session patient stays the one
     * the form must belong to.
     *
     * @param InputBag<string> $query the page's query string
     *
     * @return array{pid: int, encounter: int}|null
     */
    public static function billingLinkTarget(InputBag $query, string $formDir): ?array
    {
        if ($formDir !== 'misc_billing_options' || !$query->has('isBilling')) {
            return null;
        }
        return ['pid' => $query->getInt('pid'), 'encounter' => $query->getInt('enc')];
    }

    /**
     * The owner of a saved form, or null unless it belongs to this patient or, for pid 0, to the
     * therapy group open in place of one. A group's form has pid 0 here, and is null for a user
     * without the group encounter log, so every caller asks for what the encounter page does.
     *
     * @param ?int $openEncounter preferred when the form is in several encounters; not required to match
     *
     * @return array{pid: int, encounter: int}|null
     */
    public static function fetchOpenFormOwner(
        int $formId,
        string $formDir,
        int $pid,
        ?int $openEncounter = null,
    ): ?array {
        $groupId = self::openGroupId($pid);
        if ($groupId !== null) {
            return self::holdsGroupLog(self::GROUP_LOG_VIEW_LEVELS)
                ? self::fetchGroupFormOwner($formId, $formDir, $groupId, $openEncounter)
                : null;
        }
        $owner = self::fetchFormOwner($formId, $formDir, $pid, $openEncounter);
        return self::isFormOwnedBySession($owner['pid'] ?? null, $pid) ? $owner : null;
    }

    /**
     * The therapy group open in place of a patient, or null when this is a patient or no group is open.
     */
    private static function openGroupId(int $pid): ?int
    {
        return $pid === 0 ? TherapyGroupSessionUtil::getGroupId() : null;
    }

    /**
     * @return array{pid: int, encounter: int}|null
     */
    private static function fetchGroupFormOwner(
        int $formId,
        string $formDir,
        int $groupId,
        ?int $openEncounter,
    ): ?array {
        $row = QueryUtils::querySingleRow(
            <<<'SQL'
            SELECT encounter
            FROM forms
            WHERE form_id = ? AND formdir = ? AND therapy_group_id = ? AND deleted = 0
            ORDER BY encounter = ? DESC, id ASC LIMIT 1
            SQL,
            [$formId, $formDir, $groupId, $openEncounter],
        );
        $encounter = is_array($row) ? ($row['encounter'] ?? null) : null;
        return is_numeric($encounter) ? ['pid' => 0, 'encounter' => (int) $encounter] : null;
    }

    /**
     * Look up the pid+encounter of a form. Returns null when the form row is
     * absent or deleted. Callers that need the form's encounter for downstream
     * checks (e.g. sensitivity ACL) can compose this with
     * `isFormOwnedBySession()` and reuse the returned encounter.
     *
     * One form id can have several rows: a C-CDA import registers the same id in each encounter
     * its notes belong to. Name the open patient and encounter to get their row if there is one.
     * Otherwise this returns the oldest.
     *
     * @return array{pid: int, encounter: int}|null
     */
    public static function fetchFormOwner(
        int $formId,
        string $formDir,
        ?int $openPid = null,
        ?int $openEncounter = null,
    ): ?array {
        $row = QueryUtils::querySingleRow(
            <<<'SQL'
            SELECT
                pid,
                encounter
            FROM forms
            WHERE form_id = ? AND formdir = ? AND deleted = 0
            ORDER BY pid = ? DESC, encounter = ? DESC, id ASC LIMIT 1
            SQL,
            [$formId, $formDir, $openPid, $openEncounter],
        );
        if (!is_array($row)) {
            return null;
        }
        $pidRaw = $row['pid'] ?? null;
        $encounterRaw = $row['encounter'] ?? null;
        if (!is_numeric($pidRaw) || !is_numeric($encounterRaw)) {
            return null;
        }
        return ['pid' => (int) $pidRaw, 'encounter' => (int) $encounterRaw];
    }
}
