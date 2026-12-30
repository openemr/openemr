<?php

/**
 * Builds action URLs that carry a CSRF token
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2024 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\FHIR\SMART;

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\QueryString;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

class ActionUrlBuilder
{
    public function __construct(private readonly SessionInterface $session, private readonly string $actionURL, private readonly string $csrfTokenName = 'csrf_token')
    {
    }

    public function buildUrl(string|array $action, array $options = []): string
    {
        if (\is_array($action)) {
            $action = implode("/", $action);
        }
        $url = $this->actionURL . "?" . QueryString::build(['action' => $action, 'csrf_token' => $this->getCSRFToken()]);
        if (!empty($options['queryParams'])) {
            foreach ($options['queryParams'] as $key => $param) {
                $url .= "&" . urlencode((string) $key) . "=" . urlencode((string) $param);
            }
        }

        if (!empty($options['fragment'])) {
            $url .= "#" . $options['fragment'];
        }

        return $url;
    }
    private function getCSRFToken(): string
    {
        return CsrfUtils::collectCsrfToken($this->session, $this->csrfTokenName);
    }
}
