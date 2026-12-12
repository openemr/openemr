<?php

/**
 * Stops a request made by a page of a patient tab that is not the active one,
 * or by an OpenEMR window that is not the one in use.
 *
 * Pages name their window and patient tab on each request
 * (library/js/patient-tab-tagging.js: the X-OpenEMR-Window and
 * X-OpenEMR-Patient-Tab headers, or oe_window / oe_patient_tab fields). The
 * session's main pid is the active tab's patient, so a request from any other
 * tab — a hidden tab's autosave, a save still under way when the user switched
 * — or from a locked window would act on the wrong patient. It is refused with
 * a 409 instead.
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

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class PatientTabGuard
{
    public const TAB_HEADER = 'X-OpenEMR-Patient-Tab';
    public const TAB_FIELD = 'oe_patient_tab';
    public const WINDOW_HEADER = 'X-OpenEMR-Window';
    public const WINDOW_FIELD = 'oe_window';
    /** Sent by the window taking over; its own window ID is not the one in use yet. */
    public const WINDOW_CLAIM_HEADER = 'X-OpenEMR-Window-Claim';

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
        string $otherTabMessage,
        string $otherWindowMessage,
    ): ?Response {
        $window = self::named($request, self::WINDOW_HEADER, self::WINDOW_FIELD);
        if (
            $window !== null
            && $windowInUse !== null
            && $window !== $windowInUse
            && !$request->headers->has(self::WINDOW_CLAIM_HEADER)
        ) {
            return self::refuse($request, 'window_not_in_use', $otherWindowMessage);
        }
        $tab = self::named($request, self::TAB_HEADER, self::TAB_FIELD);
        if ($tab !== null && $tab !== $tabs->activeId) {
            return self::refuse($request, 'patient_tab_inactive', $otherTabMessage);
        }
        return null;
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

    private static function refuse(Request $request, string $error, string $message): Response
    {
        if ($request->headers->has(self::TAB_HEADER) || $request->headers->has(self::WINDOW_HEADER)) {
            return new JsonResponse(['error' => $error, 'message' => $message], Response::HTTP_CONFLICT);
        }
        return new Response($message, Response::HTTP_CONFLICT, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
