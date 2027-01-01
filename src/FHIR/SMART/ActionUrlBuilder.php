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
use OpenEMR\Common\Session\SessionUtil;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

class ActionUrlBuilder
{
    private const CLIENT_REFERENCES = 'smart_admin_client_references';
    private const REFERENCE_PREFIX = '~';

    public function __construct(private readonly SessionInterface $session, private readonly string $actionURL, private readonly string $csrfTokenName = 'csrf_token')
    {
    }

    public function clientReference(string $clientId): string
    {
        $references = $this->clientReferences();
        $reference = $references[$clientId] ?? null;
        if (!is_string($reference)) {
            $reference = self::REFERENCE_PREFIX . bin2hex(random_bytes(16));
            $references[$clientId] = $reference;
            SessionUtil::setSessionAttribute($this->session, self::CLIENT_REFERENCES, $references);
        }
        return $reference;
    }

    public function resolveClientReference(string $reference): ?string
    {
        // Existing bookmarks and chart links still use the original client identifier.
        if (!str_starts_with($reference, self::REFERENCE_PREFIX)) {
            return $reference;
        }
        $clientId = array_search($reference, $this->clientReferences(), true);
        return $clientId === false ? null : (string) $clientId;
    }

    /**
     * @return array<array-key, string>
     */
    private function clientReferences(): array
    {
        $references = $this->session->get(self::CLIENT_REFERENCES, []);
        return is_array($references) ? array_filter($references, is_string(...)) : [];
    }

    /**
     * @param string|array<int, mixed> $action
     * @param array{queryParams?: array<string, mixed>, fragment?: string} $options
     */
    public function buildUrl(string|array $action, array $options = []): string
    {
        if (\is_array($action)) {
            if (($action[0] ?? '') === 'edit' && is_string($action[1] ?? null)) {
                $action[1] = $this->clientReference($action[1]);
            }
            $segments = [];
            foreach ($action as $segment) {
                if (!is_string($segment) && !is_int($segment)) {
                    throw new \InvalidArgumentException('Action segments must be strings or integers.');
                }
                $segments[] = (string) $segment;
            }
            $action = implode('/', $segments);
        }
        $url = $this->actionURL . '?' . QueryString::buildUntyped([
            'action' => $action,
            'csrf_token' => $this->getCSRFToken(),
            ...($options['queryParams'] ?? []),
        ]);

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
