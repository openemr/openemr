<?php

/**
 * Settings for signing in to Microsoft 365 SMTP as a Microsoft Entra app
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Email\Smtp;

use DomainException;
use OpenEMR\Common\Crypto\CryptoInterface;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\ParameterBag;

final readonly class MicrosoftOAuthSettings
{
    public const GLOBAL_TENANT_ID = 'SMTP_OAUTH_TENANT_ID';
    public const GLOBAL_CLIENT_ID = 'SMTP_OAUTH_CLIENT_ID';
    public const GLOBAL_CLIENT_SECRET = 'SMTP_OAUTH_CLIENT_SECRET';
    public const GLOBAL_MAILBOX = 'SMTP_USER';

    /**
     * The globals that must be filled in for this sign-in method.
     */
    public const REQUIRED_GLOBALS = [
        self::GLOBAL_MAILBOX,
        self::GLOBAL_TENANT_ID,
        self::GLOBAL_CLIENT_ID,
        self::GLOBAL_CLIENT_SECRET,
    ];

    /**
     * A tenant is named by its directory ID (a GUID) or by one of its domain
     * names. The value becomes a path segment of the token URL, so anything
     * else is refused.
     */
    private const TENANT_PATTERN = '/\A[A-Za-z0-9](?:[A-Za-z0-9.-]{0,253}[A-Za-z0-9])?\z/';

    /**
     * @param string $tenantId     Directory (tenant) ID or tenant domain name
     * @param string $clientId     Application (client) ID of the app registration
     * @param string $clientSecret Client secret value
     * @param string $mailbox      Address of the mailbox the app sends as
     *
     * @throws DomainException when a value is missing or malformed
     */
    public function __construct(
        public string $tenantId,
        public string $clientId,
        #[SensitiveParameter] public string $clientSecret,
        public string $mailbox,
    ) {
        if (preg_match(self::TENANT_PATTERN, $tenantId) !== 1) {
            throw new DomainException('The Microsoft tenant ID must be a directory ID or a domain name');
        }
        if ($clientId === '' || $clientSecret === '' || $mailbox === '') {
            throw new DomainException('The Microsoft client ID, client secret and mailbox are all required');
        }
        // The XOAUTH2 string separates its fields with Ctrl-A.
        if (preg_match('/[\x00-\x1F\x7F]/', $mailbox) === 1) {
            throw new DomainException('The mailbox address must not contain control characters');
        }
    }

    /**
     * @throws DomainException when a setting is missing or malformed
     */
    public static function fromGlobals(ParameterBag $globals, CryptoInterface $crypto): self
    {
        $storedSecret = $globals->getString(self::GLOBAL_CLIENT_SECRET);

        return new self(
            trim($globals->getString(self::GLOBAL_TENANT_ID)),
            trim($globals->getString(self::GLOBAL_CLIENT_ID)),
            $storedSecret === '' ? '' : $crypto->decryptFromDatabase($storedSecret),
            trim($globals->getString(self::GLOBAL_MAILBOX)),
        );
    }

    /**
     * Identifies this configuration without exposing the secret, so one
     * token provider (and its cached token) can be shared by every mailer
     * built in the same process.
     */
    public function fingerprint(): string
    {
        return hash('sha256', implode("\0", [$this->tenantId, $this->clientId, $this->clientSecret, $this->mailbox]));
    }
}
