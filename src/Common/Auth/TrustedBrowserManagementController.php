<?php

/**
 * Account-scoped management of remembered workforce browsers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Twig\TwigContainer;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class TrustedBrowserManagementController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];

    public static function restriction(SessionInterface $session, bool $adminReset = false): ?Response
    {
        if (!$session->get(TrustedBrowser::REMEMBERED_SESSION)) {
            return null;
        }
        $html = (new TwigContainer())->getTwig()->render('login/trusted_browser_restriction.html.twig', ['adminReset' => $adminReset]);
        return new Response($html, 403, self::HEADERS);
    }

    public function handle(Request $request, SessionInterface $session): Response
    {
        $actor = (int) $session->get('authUserID');
        $owner = $request->query->getInt('user', $actor);
        $admin = TrustedBrowser::hasFreshProof($session->get(TrustedBrowser::FACTOR_PROOF), $actor, time())
            && !$session->get(TrustedBrowser::REMEMBERED_SESSION)
            && AclMain::aclCheckCore('admin', 'super');
        if ($actor <= 0 || $owner <= 0 || ($owner !== $actor && !$admin)) {
            return new Response('', 403, self::HEADERS);
        }

        try {
            $service = TrustedBrowser::forRequest();
            if ($service === null) {
                return new Response(xlt('Trusted browser management is unavailable.'), 503, self::HEADERS);
            }
            $username = QueryUtils::fetchSingleValue('SELECT username FROM users WHERE id = ?', 'username', [$owner]);
            if (!is_string($username) || $username === '') {
                return new Response('', 404, self::HEADERS);
            }
            if ($request->isMethod('POST')) {
                if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $session)) {
                    CsrfUtils::csrfViolation(toScreen: false);
                    return new Response('', 403, self::HEADERS);
                }
                $device = $request->request->getString('device');
                if ($device !== 'all' && preg_match('/^[a-f0-9]{32}$/D', $device) !== 1) {
                    return new Response('', 400, self::HEADERS);
                }
                $service->revoke($actor, $owner, $device === 'all' ? null : $device);
                return new RedirectResponse('mfa_registrations.php?view=trusted-browsers&user=' . $owner, 303, self::HEADERS);
            }

            $html = (new TwigContainer())->getTwig()->render('login/trusted_browsers.html.twig', [
                'admin' => $admin,
                'owner' => $owner,
                'accounts' => $admin ? QueryUtils::fetchRecords("SELECT id, username FROM users WHERE username != '' ORDER BY username") : [],
                'devices' => $service->devices($owner, $username),
                'csrfToken' => CsrfUtils::collectCsrfToken($session),
            ]);
            return new Response($html, 200, self::HEADERS);
        } catch (\Throwable) {
            return new Response(xlt('Trusted browser management is unavailable.'), 503, self::HEADERS);
        }
    }
}
