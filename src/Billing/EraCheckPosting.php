<?php

/**
 * Keeps an ERA check from being posted twice: finds the payment session an
 * earlier run created for the check, and which claims it already posted.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use OpenEMR\Billing\EraPosting\PostingLock;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\Insurance\CoverageDay;
use OpenEMR\Services\Insurance\EffectiveInsuranceRule;
use Symfony\Component\HttpFoundation\Request;

final class EraCheckPosting
{
    /** @var array<string, array{string, int}> by lock name (check number and date): the check number and the payment session its claims post to */
    private array $sessions = [];

    /** @var array<string, int> by lock name: the payment session reused for the check, until it is reported */
    private array $reusedSessions = [];

    /** @var array<string, true> claims posted from each check in this run */
    private array $postedClaims = [];

    /** @var array<string, array<string, int>> claim and level => code => service lines still pended in this run */
    private array $pendedLines = [];

    /** @var array<string, true> the check locks this run holds, by lock name (check number and date) */
    private array $heldLocks = [];

    /** @var array<string, bool> by lock name: checks another posting holds, and whether that was reported yet */
    private array $busyChecks = [];

    /**
     * @param string $payerId         the insurance company the ERA is posted for
     * @param int    $lockWaitSeconds how long this run waits for another posting of a check to finish
     */
    public function __construct(private readonly string $payerId, private readonly int $lockWaitSeconds = 5)
    {
    }

    /**
     * Take the check for this run, so that no other posting of it, by a person or by
     * unattended posting, runs alongside. Held until releaseLocks().
     *
     * A file may list a check more than once: the run takes its lock once, since the database
     * wants a release for every time a lock was taken, and a check that was busy stays busy
     * for the run, so that none of it is posted even if the other posting ends meanwhile.
     *
     * @return bool false when another posting has the check: nothing of it is to be posted now
     */
    public function lockCheck(string $checkNumber, string $checkDate): bool
    {
        $lock = PostingLock::forCheck($checkNumber, $checkDate);
        if (isset($this->heldLocks[$lock])) {
            return true;
        }
        if (isset($this->busyChecks[$lock])) {
            return false;
        }
        if (!PostingLock::acquire($lock, $this->lockWaitSeconds)) {
            $this->busyChecks[$lock] = false;
            return false;
        }
        $this->heldLocks[$lock] = true;
        return true;
    }

    /**
     * Whether another posting had the check when this run asked for it. The same number on
     * another date is another check.
     */
    public function isBusy(string $checkNumber, string $checkDate): bool
    {
        return isset($this->busyChecks[PostingLock::forCheck($checkNumber, $checkDate)]);
    }

    /**
     * True the first time it is asked about a busy check, so that it is reported once.
     */
    public function takeBusyNotice(string $checkNumber, string $checkDate): bool
    {
        $lock = PostingLock::forCheck($checkNumber, $checkDate);
        if (($this->busyChecks[$lock] ?? true) === true) {
            return false;
        }
        $this->busyChecks[$lock] = true;
        return true;
    }

    public function releaseLocks(): void
    {
        foreach (array_keys($this->heldLocks) as $lock) {
            PostingLock::release($lock);
        }
        $this->heldLocks = [];
    }

    /**
     * The insurance companies other than this run's that have a payment session for the
     * check, as when it was posted before for a different one. Posting it for this run's
     * company does not see those postings and would repeat them.
     *
     * @return list<string> their names, each once; '' for a session with no insurance company
     */
    public function otherPayers(string $checkNumber, string $checkDate): array
    {
        [$bare, $era] = self::references($checkNumber);
        $rows = QueryUtils::fetchRecords(
            'SELECT DISTINCT s.`payer_id`, i.`name` FROM `ar_session` AS s'
            . ' LEFT JOIN `insurance_companies` AS i ON i.`id` = s.`payer_id`'
            . " WHERE s.`reference` IN (?, ?) AND s.`payer_id` != ? AND s.`payment_type` = 'insurance'"
            . " AND (? = '' OR s.`check_date` = ?) ORDER BY s.`payer_id`",
            [$bare, $era, $this->payerId, $checkDate, $checkDate]
        );
        $names = [];
        foreach ($rows as $row) {
            $name = $row['name'] ?? null;
            $id = $row['payer_id'] ?? null;
            $names[] = is_string($name) && $name !== '' ? $name : (is_numeric($id) && (int) $id > 0 ? '#' . (int) $id : '');
        }
        return $names;
    }

    /**
     * The name of the posting window's tick box for a check, and of the request value that
     * says the check was chosen. It goes by number and date, as the lock does, so that the same
     * number on another date is chosen on its own; and it holds only letters and digits, since
     * PHP rewrites a request name that has a space or a dot in it.
     */
    public static function selectionName(string $checkNumber, string $checkDate): string
    {
        return 'chk' . sha1(PostingLock::forCheck($checkNumber, $checkDate));
    }

    /**
     * The one instance for this request, shared by the check and claim callbacks.
     */
    public static function forRequest(Request $request): self
    {
        $run = $request->attributes->get(self::class);
        if (!$run instanceof self) {
            $run = new self($request->query->getString('InsId'));
            $request->attributes->set(self::class, $run);
        }
        return $run;
    }

    /**
     * ar_session.reference values a check may be posted under: ERA posting stores
     * "ePay - <check>", manual posting the bare check number.
     *
     * @return array{string, string}
     */
    public static function references(string $checkNumber): array
    {
        return [$checkNumber, 'ePay - ' . $checkNumber];
    }

    /**
     * The payment session an earlier run created for this check from this payer,
     * or 0. The check date (yyyymmdd, BPR16) must match too, since some payers reuse
     * placeholder check numbers; with no check date, the number and payer decide.
     */
    public function existingSession(string $checkNumber, string $checkDate): int
    {
        [$bare, $era] = self::references($checkNumber);
        $sessionId = QueryUtils::fetchSingleValue(
            "SELECT session_id FROM ar_session WHERE reference IN (?, ?) AND payer_id = ? AND (? = '' OR check_date = ?) "
            . "ORDER BY session_id LIMIT 1",
            'session_id',
            [$bare, $era, $this->payerId, $checkDate, $checkDate]
        );
        return is_numeric($sessionId) ? (int) $sessionId : 0;
    }

    /**
     * The payment session this run posts the check's claims to. Kept by number and date, as
     * the lock is: the same number on another date is another check, with its own session.
     */
    public function postTo(string $checkNumber, string $checkDate, int $sessionId): void
    {
        if ($sessionId > 0) {
            $this->sessions[PostingLock::forCheck($checkNumber, $checkDate)] = [$checkNumber, $sessionId];
        }
    }

    /**
     * The payment session set for the check with postTo(), or 0.
     */
    public function sessionFor(string $checkNumber, string $checkDate): int
    {
        return $this->sessions[PostingLock::forCheck($checkNumber, $checkDate)][1] ?? 0;
    }

    /**
     * Every check this run has a payment session for, in the order they were set.
     *
     * @return list<array{string, int}> check number and payment session
     */
    public function sessions(): array
    {
        return array_values($this->sessions);
    }

    public function reuseSession(string $checkNumber, string $checkDate, int $sessionId): void
    {
        $this->reusedSessions[PostingLock::forCheck($checkNumber, $checkDate)] = $sessionId;
    }

    /**
     * Record one claim payment's (CLP's) service lines for the claim at this
     * insurance level: the codes of the lines it pended (adjustment reason 133)
     * and of the lines it answered, one entry per line. Each answered line
     * settles one line of the same code pended by an earlier CLP in this run;
     * a line answered in the same CLP doesn't settle a line pended there. The
     * 835 carries no line control number here (claims go out without REF*6R),
     * so lines with the same code are counted rather than told apart.
     *
     * @param list<string> $pendedCodes
     * @param list<string> $answeredCodes
     */
    public function recordClaimPayment(int $pid, int $encounter, int $level, array $pendedCodes, array $answeredCodes): void
    {
        $key = self::claimLevel($pid, $encounter, $level);
        $pended = $this->pendedLines[$key] ?? [];
        foreach ($answeredCodes as $code) {
            if (($pended[$code] ?? 0) > 0) {
                --$pended[$code];
            }
        }
        foreach ($pendedCodes as $code) {
            $pended[$code] = ($pended[$code] ?? 0) + 1;
        }
        $this->pendedLines[$key] = $pended;
    }

    /**
     * How many of the claim's service lines are still pended at this level in this run.
     */
    public function pendedLineCount(int $pid, int $encounter, int $level): int
    {
        return array_sum($this->pendedLines[self::claimLevel($pid, $encounter, $level)] ?? []);
    }

    private static function claimLevel(int $pid, int $encounter, int $level): string
    {
        return $pid . '-' . $encounter . '-' . $level;
    }

    /**
     * The session reused for this check, once: the next call returns null.
     */
    public function takeReusedSession(string $checkNumber, string $checkDate): ?int
    {
        $lock = PostingLock::forCheck($checkNumber, $checkDate);
        $sessionId = $this->reusedSessions[$lock] ?? null;
        unset($this->reusedSessions[$lock]);
        return $sessionId;
    }

    /**
     * Whether this claim was posted from this check before this run. A claim first
     * seen on this check in this run is recorded, so further claim lines (CLPs) for
     * it on the same check still post. The check is part of the key: the same claim
     * under another check in the ERA gets its own lookup.
     */
    public function postedBefore(int $pid, int $encounter, string $checkNumber, string $checkDate): bool
    {
        $key = $pid . '-' . $encounter . "\0" . $checkNumber . "\0" . $checkDate;
        if (isset($this->postedClaims[$key])) {
            return false;
        }
        if ($this->claimHasPostings($pid, $encounter, $checkNumber, $checkDate)) {
            return true;
        }
        $this->postedClaims[$key] = true;
        return false;
    }

    /**
     * Whether the claim's latest version already records this denial: denied
     * (status 7) by this payer at this level with the same reason codes. A denial
     * posts nothing to ar_activity, so postedBefore() can't see it, and each
     * re-post of the ERA would add another denied claim version. A claim rebilled
     * since the denial has a newer version, so a later denial is recorded.
     *
     * @param string $reasons the denial's code_mod_group_reason list, as stored in process_file
     */
    public function denialRecorded(int $pid, int $encounter, int $payerType, string $reasons): bool
    {
        $count = QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS n FROM claims AS c WHERE c.patient_id = ? AND c.encounter_id = ? "
            . "AND c.version = (SELECT MAX(l.version) FROM claims AS l WHERE l.patient_id = c.patient_id AND l.encounter_id = c.encounter_id) "
            . "AND c.status = 7 AND c.payer_id = ? AND c.payer_type = ? AND c.process_file = LEFT(?, 255)",
            'n',
            [$pid, $encounter, $this->payerId, $payerType, $reasons]
        );
        return is_numeric($count) && (int) $count > 0;
    }

    /**
     * Whether the payer the ERA is posted for has to do with the claim: the encounter was
     * billed to it, or it is one of the patient's insurances on the date of service. A claim
     * only queued for the payer (status 1, as SLEOB::arSetupSecondary() leaves the next
     * payer's) was not billed to it. With no payer chosen (EOB Posting - Search) there is
     * nothing to compare, and a person is reading the ERA.
     */
    public function payerOnClaim(int $pid, int $encounter, string $dateOfService): bool
    {
        if ($this->payerId === '') {
            return true;
        }
        $billed = QueryUtils::fetchRecords(
            'SELECT 1 FROM claims WHERE patient_id = ? AND encounter_id = ? AND payer_id = ? AND status > 1 LIMIT 1',
            [$pid, $encounter, $this->payerId]
        );
        if ($billed !== []) {
            return true;
        }
        $day = CoverageDay::fromStored($dateOfService);
        if ($day === null) {
            return false;
        }
        // The rule every effective-insurance lookup uses, so a 0000-00-00 end is open here too.
        $policies = EffectiveInsuranceRule::choose(
            QueryUtils::fetchRecords('SELECT * FROM `insurance_data` WHERE `pid` = ?', [$pid]),
            $day
        );
        foreach ($policies as $policy) {
            if ((string) $policy->companyId === $this->payerId) {
                return true;
            }
        }
        return false;
    }

    private function claimHasPostings(int $pid, int $encounter, string $checkNumber, string $checkDate): bool
    {
        [$bare, $era] = self::references($checkNumber);
        $count = QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS n FROM ar_activity AS a JOIN ar_session AS s ON s.session_id = a.session_id "
            . "WHERE a.pid = ? AND a.encounter = ? AND a.deleted IS NULL "
            . "AND s.reference IN (?, ?) AND s.payer_id = ? AND (? = '' OR s.check_date = ?)",
            'n',
            [$pid, $encounter, $bare, $era, $this->payerId, $checkDate, $checkDate]
        );
        return is_numeric($count) && (int) $count > 0;
    }
}
