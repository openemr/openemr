<?php

/**
 * Stops a request made by a page of a patient tab that is not the active one,
 * or by an OpenEMR window that is not the one in use.
 *
 * Pages name their window and patient tab on each request
 * (public/js/patient-tabs/request-tagging.js: the X-OpenEMR-Window and
 * X-OpenEMR-Patient-Tab headers, or oe_window / oe_patient_tab fields). The
 * session's main pid is the active tab's patient, so a request from any other
 * tab — a hidden tab's autosave, a save still under way when the user switched
 * — or from a locked window would act on the wrong patient. It is refused with
 * a 409 instead. A refusal for a patient tab names that tab in the
 * X-OpenEMR-Patient-Tab-Refused header, so the main window can mark it "not
 * saved"; a refused page load (a form post in a hidden frame) gets a short
 * "not saved" page.
 *
 * Pages also send their page stamp (PatientPageStamp): the patient tab the page was built
 * for, signed by the server. Every patient tab a request names, the browser's tag and the
 * stamp, must be the active one. A page built for one patient that ends up in another
 * patient's frame is refused even though the frame's tag is active. A request whose stamp is
 * not the active tab but that names no tab (a shared tab such as the Calendar, or a popup) is
 * only logged for now, to find the pages that belong to no patient before refusing there.
 *
 * A request that names nothing is let through. That keeps pages that do not
 * yet name their tab working; see docs/multi-patient-tabs.md.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tabs\PatientTabs;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Twig\Environment;

final readonly class PatientTabGuard
{
    public const TAB_HEADER = 'X-OpenEMR-Patient-Tab';
    public const TAB_FIELD = 'oe_patient_tab';
    public const WINDOW_HEADER = 'X-OpenEMR-Window';
    public const WINDOW_FIELD = 'oe_window';
    /** Sent by the window taking over; its own window ID is not the one in use yet. */
    public const WINDOW_CLAIM_HEADER = 'X-OpenEMR-Window-Claim';
    /** The page the claim goes to (mode patient_tabs, action claim_window). */
    private const CLAIM_SCRIPT = '/library/ajax/set_pt.php';

    /**
     * The fields request-tagging.js adds to a form post. They are for this guard alone:
     * interface/globals.php takes them out of the request once it has run, because many
     * pages save their whole post, one column per field (formSubmit()).
     */
    public const ROUTING_FIELDS = [self::WINDOW_FIELD, self::TAB_FIELD, PatientPageStamp::FIELD];
    /** On a refusal for a patient tab that is not active: that tab's ID. */
    public const REFUSED_TAB_HEADER = 'X-OpenEMR-Patient-Tab-Refused';
    /** On a refusal for a window that is not the one in use; that window then locks itself. */
    public const REFUSED_WINDOW_HEADER = 'X-OpenEMR-Window-Not-In-Use';

    public function __construct(private Environment $twig, private LoggerInterface $logger)
    {
    }

    /**
     * The response that refuses the request, or null to let it through.
     *
     * @param ?string $windowInUse the window that claimed this login, null before any did
     * @param string $otherTabMessage translated text for a request from a tab that is not active
     * @param string $otherWindowMessage translated text for a request from a window not in use
     */
    public function check(
        Request $request,
        PatientTabSet $tabs,
        ?string $windowInUse,
        SessionInterface $session,
        string $otherTabMessage,
        string $otherWindowMessage,
    ): ?Response {
        $window = self::named($request, self::WINDOW_HEADER, self::WINDOW_FIELD);
        if (
            $window !== null
            && $windowInUse !== null
            && $window !== $windowInUse
            && !self::isWindowClaim($request)
        ) {
            $headers = [self::REFUSED_WINDOW_HEADER => '1'];
            if (self::isScriptRequest($request)) {
                return new JsonResponse(['error' => 'window_not_in_use', 'message' => $otherWindowMessage], Response::HTTP_CONFLICT, $headers);
            }
            // A form posted from a window no longer in use: the "not saved" page, which also
            // locks the window.
            $page = $this->twig->render('patient_tabs/not_saved.html.twig', ['patientTab' => '', 'windowNotInUse' => true]);
            return new Response($page, Response::HTTP_CONFLICT, $headers + ['Content-Type' => 'text/html; charset=utf-8']);
        }
        $tab = self::requestTab($request);
        if ($tab !== null && $tab !== $tabs->activeId) {
            return $this->refusedTab($request, $tab, $otherTabMessage);
        }
        $rawStamp = self::named($request, PatientPageStamp::HEADER, PatientPageStamp::FIELD);
        if ($rawStamp === null) {
            return null;
        }
        $stamp = PatientPageStamp::fromRequestValue($rawStamp, $session);
        $active = $tabs->active();
        if ($stamp !== null && $active !== null && $stamp->tabId === $active->id && $stamp->pid === $active->pid) {
            return null;
        }
        if ($tab !== null) {
            // A page built for another patient (or with a stamp that is not this session's)
            // in the shown patient's frame. The refusal names the frame's tab, where the page
            // is; the main window has already covered that page (checkPatientPage() in
            // patient-tabs.js), so this only catches what got past the cover.
            return $this->refusedTab($request, $tab, $otherTabMessage, true);
        }
        $this->logger->info('Patient tabs: a page built for another patient tab sent a request that names no patient tab (not refused yet)', [
            'script' => $request->getScriptName(),
            'stampValid' => $stamp !== null,
            'stampTab' => $stamp?->tabId,
            'activeTab' => $active?->id,
        ]);
        return null;
    }

    /**
     * The patient tab a request names, or null when it names none.
     */
    public static function requestTab(Request $request): ?string
    {
        return self::named($request, self::TAB_HEADER, self::TAB_FIELD);
    }

    /**
     * The refusal of a request that belongs to another patient than the one shown: JSON for a
     * script request, the "Not saved" page for a page load. $tab ('' when the request named
     * none) gets the "not saved" mark.
     */
    /**
     * @param bool $stalePage the form's frame is shown, but its page was built for another
     *        patient: saving it again from that page would be refused again
     */
    public function refusedTab(Request $request, string $tab, string $otherTabMessage, bool $stalePage = false): Response
    {
        $headers = [self::REFUSED_TAB_HEADER => $tab];
        if (self::isScriptRequest($request)) {
            return new JsonResponse(['error' => 'patient_tab_inactive', 'message' => $otherTabMessage], Response::HTTP_CONFLICT, $headers);
        }
        $page = $this->twig->render('patient_tabs/not_saved.html.twig', ['patientTab' => $tab, 'windowNotInUse' => false, 'stalePage' => $stalePage]);
        return new Response($page, Response::HTTP_CONFLICT, $headers + ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * The window taking over claiming the login (window-lock.js). Only that request is let
     * through from a window not in use; the header alone lets nothing else through.
     */
    private static function isWindowClaim(Request $request): bool
    {
        return $request->headers->has(self::WINDOW_CLAIM_HEADER)
            && str_ends_with($request->getScriptName(), self::CLAIM_SCRIPT)
            && $request->request->getString('mode') === 'patient_tabs'
            && $request->request->getString('action') === 'claim_window';
    }

    private static function named(Request $request, string $header, string $field): ?string
    {
        $value = $request->headers->get($header);
        if (is_string($value) && $value !== '') {
            return $value;
        }
        $fromBody = $request->request->all()[$field] ?? null;
        if (is_string($fromBody) && $fromBody !== '') {
            return $fromBody;
        }
        $fromQuery = $request->query->all()[$field] ?? null;
        return is_string($fromQuery) && $fromQuery !== '' ? $fromQuery : null;
    }

    /**
     * Requests from script name their tab in a header; page loads (form posts)
     * name it in a field.
     */
    private static function isScriptRequest(Request $request): bool
    {
        return $request->headers->has(self::TAB_HEADER) || $request->headers->has(self::WINDOW_HEADER);
    }
}
