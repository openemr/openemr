<?php

/**
 * Puts the upgrade sign-in in front of an upgrade page: renders the form, or
 * the command line to use instead, until the session is signed in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\UpgradeSignIn;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Services\SoftwareVersion;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Twig\Environment;

final readonly class UpgradeSignInPage
{
    /**
     * What a command-line run prints to stderr, in place of the busy page,
     * before it exits 1.
     */
    public const BUSY_ON_COMMAND_LINE = 'An upgrade is already running for this site. Try again when it finishes.';

    public function __construct(
        private UpgradeSignIn $signIn,
        private Environment $twig,
        private string $siteId,
        private bool $onCommandLine = PHP_SAPI === 'cli',
    ) {
    }

    /**
     * @throws \UnexpectedValueException when globals.php has not chosen a site
     */
    public static function forSession(SessionInterface $session, SoftwareVersion $software): self
    {
        $siteId = $session->get('site_id');
        if (!is_string($siteId) || $siteId === '') {
            throw new \UnexpectedValueException('The session has no site');
        }
        return self::forSite($siteId, $software);
    }

    public static function forSite(string $siteId, SoftwareVersion $software): self
    {
        return new self(
            new UpgradeSignIn(
                new DatabaseSignInChecks(),
                $siteId,
                $software->full . '/' . $software->database . '/' . $software->acl,
            ),
            ServiceContainer::getTwig(),
            $siteId,
        );
    }

    public function isSignedIn(SessionInterface $session): bool
    {
        return $this->signIn->isSignedIn($session);
    }

    /**
     * @param string $page        the upgrade page's file name, which the form posts back to
     * @param string $fromVersion the release the command line upgrade starts from
     * @return ?Response null when the upgrade may run: on the command line, or
     *                   once the session is signed in
     */
    public function respond(Request $request, SessionInterface $session, string $page, string $fromVersion): ?Response
    {
        if ($this->onCommandLine) {
            return null;
        }
        $result = $this->signIn->attempt($request->request, $session);
        if ($result === SignInResult::SignedIn) {
            return null;
        }

        $showsForm = $result !== SignInResult::DatabaseTooOld && $result !== SignInResult::SecondFactorUnsupported;
        return new Response($this->twig->render('core/upgrade-sign-in.html.twig', [
            'page' => $page,
            'siteId' => $this->siteId,
            'result' => $result->name,
            'csrfToken' => $showsForm ? $this->signIn->formToken($session) : '',
            'command' => $this->commandLine($fromVersion),
        ]));
    }

    /**
     * Shows a signed-in administrator a button that starts the page's work, so
     * the work runs only from that button's post.
     *
     * @param string $page  the upgrade page's file name, which the button posts back to
     * @param string $title the translated name of the page's work
     * @return ?Response null when the work may run: on the command line, or
     *                   from the button's post
     */
    public function confirmRun(Request $request, SessionInterface $session, string $page, string $title): ?Response
    {
        if ($this->onCommandLine || ($request->isMethod('POST') && $this->signIn->runAccepted($request->request, $session))) {
            return null;
        }
        return new Response($this->twig->render('core/upgrade-run.html.twig', [
            'page' => $page,
            'siteId' => $this->siteId,
            'title' => $title,
            'expired' => InputString::of($request->request, 'upgrade_run') !== null,
            'csrfToken' => $this->signIn->runToken($session),
        ]));
    }

    /**
     * What a signed-in administrator sees while another run holds the upgrade
     * lock, in place of the form or button that would start one.
     */
    public function busy(): Response
    {
        return new Response(
            $this->twig->render('core/upgrade-busy.html.twig', ['siteId' => $this->siteId]),
            Response::HTTP_CONFLICT,
        );
    }

    private function commandLine(string $fromVersion): string
    {
        $command = 'php sql_upgrade.php --from=' . $fromVersion;
        return $this->siteId === 'default' ? $command : $command . ' --site=' . $this->siteId;
    }
}
