<?php

/**
 * Portal Registration Wizard
 * twig loader for registration
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2024 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// script is brought in as require_once in index.php when applicable

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\HttpFoundation\Response;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;

// Opened directly (not through portal/index.php) nothing has been loaded yet: no autoloader,
// no translation functions. Answer with a plain 401 instead of a fatal error on the first class use.
if (($portalRegistrationAuthorization ?? false) !== true) {
    require_once __DIR__ . '/../../vendor/autoload.php';
    (new Response('Not Authorized', Response::HTTP_UNAUTHORIZED))->send();
    exit;
}

$globalsBag = OEGlobalsBag::getInstance();

$session = SessionWrapperFactory::getInstance()->getPortalSession();

if (!$globalsBag->getBoolean('portal_onsite_two_register') || empty($globalsBag->getString('google_recaptcha_site_key')) || empty($globalsBag->getString('google_recaptcha_secret_key'))) {
    ServiceContainer::getLogger()->debug("Attempted to use register.php despite register feature being turned off, so failed");
    SessionUtil::portalSessionCookieDestroy();
    echo xlt("Not Authorized");
    header('HTTP/1.1 401 Unauthorized');
    die();
}

// The emailed verify link can open in a fresh session; the patient API iframe needs a CSRF key.
// Keep an existing key so the patient's other open portal tabs still validate.
$csrfKey = $session->get('csrf_private_key');
if ($csrfKey === null || $csrfKey === '') {
    CsrfUtils::setupCsrfKey($session);
}

SessionUtil::unsetSession('itsme');
SessionUtil::setSession('authUser', 'portal-user');
SessionUtil::setSession('pid', true);
SessionUtil::setSession('register', true);
SessionUtil::setSession('register_silo_ajax', true);

$landingpage = "index.php?site=" . urlencode((string) $session->get('site_id'));

// Prepare data for the template
$data = [
'global' => $globalsBag->all(),
'session' => $session->all(),
'languageRegistration' => $languageRegistration ?? '',
'fnameRegistration' => $fnameRegistration ?? '',
'mnameRegistration' => $mnameRegistration ?? '',
'lnameRegistration' => $lnameRegistration ?? '',
'dobRegistration' => $dobRegistration ?? '',
'emailRegistration' => $emailRegistration ?? '',
];

// Render Register Twig template
$twig = ServiceContainer::getTwig();
try {
    echo $twig->render('portal/registration/portal_register.html.twig', $data);
} catch (LoaderError | SyntaxError | RuntimeError $e) {
    ServiceContainer::getLogger()->error($e->getMessage());
    echo text($e->getMessage());
    header('HTTP/1.1 500 Internal Server Error');
    die();
}

exit();
