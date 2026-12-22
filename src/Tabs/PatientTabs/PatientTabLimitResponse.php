<?php

/**
 * The response when opening one more patient would pass the max.
 *
 * Script requests (XMLHttpRequest, fetch) get a JSON 409. A page loaded in a
 * frame gets a short page that asks the main window to show the limit
 * dialog. Both carry the X-OpenEMR-Patient-Limit header, which
 * public/js/patient-tabs/request-tagging.js watches for so any script request that
 * hits the limit shows the dialog too.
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
use Twig\Environment;

final class PatientTabLimitResponse
{
    public const HEADER = 'X-OpenEMR-Patient-Limit';

    public static function create(Request $request, int $max, Environment $twig): Response
    {
        $headers = [self::HEADER => (string) $max];
        if (self::wantsPage($request)) {
            $page = $twig->render('patient_tabs/limit_reached.html.twig', ['max' => $max]);
            return new Response($page, Response::HTTP_CONFLICT, $headers + ['Content-Type' => 'text/html; charset=utf-8']);
        }
        return new JsonResponse(['error' => 'limit', 'max' => $max], Response::HTTP_CONFLICT, $headers);
    }

    /**
     * Whether the request is a page load (a frame or the window) rather than a script request.
     */
    private static function wantsPage(Request $request): bool
    {
        $dest = $request->headers->get('Sec-Fetch-Dest');
        if (is_string($dest) && $dest !== '') {
            return in_array($dest, ['document', 'iframe', 'frame'], true);
        }
        return !$request->isXmlHttpRequest();
    }
}
