<?php

/**
 * Portal Registration Wizard
 * twig loader for registration
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @copyright Copyright (c) 2024 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// script is brought in as require_once in index.php when applicable

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;

$globalsBag = OEGlobalsBag::getInstance();

if ($portalRegistrationAuthorization !== true) {
    ServiceContainer::getLogger()->debug("Attempted to use register.php directly, so failed");
    SessionUtil::portalSessionCookieDestroy();
    echo xlt("Not Authorized");
    header('HTTP/1.1 401 Unauthorized');
    die();
}

$session = SessionWrapperFactory::getInstance()->getPortalSession();

if (!$globalsBag->getBoolean('portal_onsite_two_register') || $globalsBag->getString('google_recaptcha_site_key') === '' || $globalsBag->getString('google_recaptcha_secret_key') === '') {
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

// Prepare data for the template. Pass only what the template reads: the globals
// snapshot ($globalsBag->all()) also carries superglobals and $sqlconf with the
// database credentials, and the template needs a single string from it.
$data = [
'webRoot' => $globalsBag->getString('web_root'),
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
}

exit();
