<?php

/**
 * The tab bar's requests to open, switch to, close, and list patient tabs, and to
 * show no patient (show_none, the Calendar badge).
 *
 * Every answer is {"active": id|null, "max": n, "tabs": [{id, pid, encounter,
 * fname, lname, dob, sex, pubpid}, ...]}. Opening one patient too many answers
 * 409 with "error": "limit" and the open tabs, so the user can pick one to close.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tabs\PatientTabs;

use OpenEMR\Common\Database\QueryUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class PatientTabsEndpoint
{
    /**
     * @param \Closure(list<int>): array<int, array<string, string>> $people the patients' names
     *        and birth dates by pid (fname, lname, DOB, sex, pubpid); see peopleFromDatabase()
     */
    public function __construct(
        private PatientTabService $service,
        private int $maxOpen,
        private \Closure $people,
    ) {
    }

    public static function forCurrentSite(PatientTabService $service, int $maxOpen): self
    {
        return new self($service, $maxOpen, self::peopleFromDatabase(...));
    }

    /**
     * Whether the request is about patients, and so takes the patient access check
     * (patients/demo, in library/ajax/set_pt.php). Claiming the window is not: every main
     * screen claims its window as it starts, whoever is logged in, and a refused claim
     * locks the whole screen, non-patient work included.
     */
    public static function needsPatientAccess(Request $request): bool
    {
        return $request->request->getString('action') !== 'claim_window';
    }

    public function respond(Request $request, SessionInterface $session): JsonResponse
    {
        $action = $request->request->getString('action');
        if ($action === 'claim_window') {
            return $this->claimWindow($request);
        }
        try {
            $set = match ($action) {
                // The service asks the dashboard's patient check first (PatientNotViewable).
                'open' => $this->service->open($this->pid($request)),
                'activate' => $this->service->activate($request->request->getString('tab')),
                'close' => $this->service->close($request->request->getString('tab')),
                'show_none' => $this->service->showNone(),
                default => $this->service->current($session),
            };
        } catch (PatientTabLimitReached) {
            $answer = $this->answer($this->service->current($session), JsonResponse::HTTP_CONFLICT, 'limit');
            $answer->headers->set(PatientTabLimitResponse::HEADER, (string) max(1, $this->maxOpen));
            return $answer;
        } catch (PatientNotViewable) {
            return new JsonResponse(['error' => 'forbidden'], JsonResponse::HTTP_FORBIDDEN);
        } catch (UnknownPatientTab) {
            return $this->answer($this->service->current($session), JsonResponse::HTTP_NOT_FOUND, 'unknown_tab');
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'bad_request'], JsonResponse::HTTP_BAD_REQUEST);
        }
        return $this->answer($set, JsonResponse::HTTP_OK, null);
    }

    /**
     * The answer names no patients: claiming the window takes no patient access
     * (needsPatientAccess()).
     */
    private function claimWindow(Request $request): JsonResponse
    {
        $window = $request->request->getString('window');
        if ($window === '' || strlen($window) > 64) {
            return new JsonResponse(['error' => 'bad_request'], JsonResponse::HTTP_BAD_REQUEST);
        }
        $this->service->claimWindow($window);
        return new JsonResponse(['claimed' => true]);
    }

    private function pid(Request $request): int
    {
        $raw = $request->request->getString('pid');
        if (!ctype_digit($raw) || (int) $raw <= 0) {
            throw new \InvalidArgumentException('pid must be a positive integer');
        }
        return (int) $raw;
    }

    private function answer(PatientTabSet $set, int $status, ?string $error): JsonResponse
    {
        $people = $set->tabs === [] ? [] : ($this->people)(array_map(static fn(PatientTab $tab): int => $tab->pid, $set->tabs));
        $tabs = [];
        foreach ($set->tabs as $tab) {
            $person = $people[$tab->pid] ?? [];
            $tabs[] = [
                'id' => $tab->id,
                'pid' => $tab->pid,
                'encounter' => $tab->encounter,
                'lastUsed' => $tab->lastUsed,
                'fname' => $person['fname'] ?? '',
                'lname' => $person['lname'] ?? '',
                'dob' => $person['DOB'] ?? '',
                'sex' => $person['sex'] ?? '',
                'pubpid' => $person['pubpid'] ?? '',
            ];
        }
        $body = ['active' => $set->activeId, 'max' => max(1, $this->maxOpen), 'tabs' => $tabs];
        if ($error !== null) {
            $body['error'] = $error;
        }
        // Symfony marks it private (no shared caches), which patient data needs.
        return new JsonResponse($body, $status);
    }

    /**
     * @param list<int> $pids
     * @return array<int, array<string, string>>
     */
    public static function peopleFromDatabase(array $pids): array
    {
        if ($pids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($pids), '?'));
        $rows = QueryUtils::fetchRecords(
            "SELECT pid, fname, lname, DOB, sex, pubpid FROM patient_data WHERE pid IN ({$marks})",
            $pids,
        );
        $people = [];
        foreach ($rows as $row) {
            $pid = $row['pid'] ?? null;
            if (!is_numeric($pid)) {
                continue;
            }
            $person = [];
            foreach ($row as $column => $value) {
                $person[(string) $column] = is_scalar($value) ? (string) $value : '';
            }
            $people[(int) $pid] = $person;
        }
        return $people;
    }
}
