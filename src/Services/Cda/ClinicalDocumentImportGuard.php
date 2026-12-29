<?php

/**
 * Decides whether a request may use the C-CDA import page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Cda;

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class ClinicalDocumentImportGuard
{
    public function __construct(private SessionInterface $session)
    {
    }

    /**
     * The page is for administrators, and a POST must also carry the page's form token. Logs a refusal.
     *
     * @param mixed $formToken the posted token, as the client sent it
     * @return ?string the escaped message to answer with, or null if the request may go on
     */
    public function refusal(bool $isPost, mixed $formToken): ?string
    {
        if (!AclMain::aclCheckCore('admin', 'super')) {
            AccessDeniedHelper::logDenial('C-CDA import page: requires admin/super');
            return xlt('Not Authorized');
        }
        if ($isPost && (!is_string($formToken) || !CsrfUtils::verifyCsrfToken($formToken, $this->session))) {
            AccessDeniedHelper::logDenial('C-CDA import page: missing or stale form token');
            return xlt('Authentication Error');
        }
        return null;
    }
}
