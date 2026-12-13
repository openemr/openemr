<?php

/**
 * The tab bar's requests to open, switch to, close, and list patient tabs.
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
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\PatientDemographics\ViewEvent;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class PatientTabsEndpoint
{
    /**
     * @param \Closure(list<int>): array<int, array<string, string>> $people the patients' names
     *        and birth dates by pid (fname, lname, DOB, sex, pubpid); see peopleFromDatabase()
     * @param \Closure(int): bool $mayView whether the user may open this patient's chart; see
     *        mayViewByEvent()
     */
    public function __construct(
        private PatientTabService $service,
        private int $maxOpen,
        private \Closure $people,
        private \Closure $mayView,
    ) {
    }

    public static function forCurrentSite(PatientTabService $service, int $maxOpen): self
    {
        return new self($service, $maxOpen, self::peopleFromDatabase(...), self::mayViewByEvent(...));
    }

    /**
     * The dashboard's patient check (interface/patient_file/summary/demographics.php):
     * listeners of ViewEvent, such as the PatientFilter module, may refuse a patient.
     */
    public static function mayViewByEvent(int $pid): bool
    {
        $event = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch(new ViewEvent($pid), ViewEvent::EVENT_HANDLE);
        return $event->authorized();
    }

    public function respond(Request $request, SessionInterface $session): JsonResponse
    {
        $action = $request->request->getString('action');
        try {
            $set = match ($action) {
                'open' => $this->open($this->pid($request)),
                'activate' => $this->service->activate($request->request->getString('tab')),
                'close' => $this->service->close($request->request->getString('tab')),
                'claim_window' => $this->claimWindow($request, $session),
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
     * Open a patient the user may view; the session and the answer are left alone otherwise.
     *
     * @throws PatientNotViewable
     * @throws PatientTabLimitReached
     */
    private function open(int $pid): PatientTabSet
    {
        if (!($this->mayView)($pid)) {
            throw new PatientNotViewable();
        }
        return $this->service->open($pid);
    }

    private function claimWindow(Request $request, SessionInterface $session): PatientTabSet
    {
        $window = $request->request->getString('window');
        if ($window === '' || strlen($window) > 64) {
            throw new \InvalidArgumentException('window must be a short non-empty string');
        }
        $this->service->claimWindow($window);
        return $this->service->current($session);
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
