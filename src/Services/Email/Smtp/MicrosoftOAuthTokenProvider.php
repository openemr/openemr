<?php

/**
 * XOAUTH2 sign-in to Microsoft 365 SMTP with the OAuth 2.0 client credentials flow
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Email\Smtp;

use DateTimeImmutable;
use PHPMailer\PHPMailer\OAuthTokenProvider;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Microsoft 365 no longer accepts a mailbox password for SMTP by default.
 * This asks Microsoft Entra for an access token as a registered app and hands
 * it to PHPMailer in the SASL XOAUTH2 format.
 *
 * The app needs the Office 365 Exchange Online application permission
 * SMTP.SendAsApp with admin consent, a service principal registered in
 * Exchange Online, and access to the mailbox it sends as.
 *
 * @see https://learn.microsoft.com/exchange/client-developer/legacy-protocols/how-to-authenticate-an-imap-pop-smtp-application-by-using-oauth
 */
final class MicrosoftOAuthTokenProvider implements OAuthTokenProvider
{
    public const TOKEN_URL_FORMAT = 'https://login.microsoftonline.com/%s/oauth2/v2.0/token';

    public const SCOPE = 'https://outlook.office365.com/.default';

    /**
     * Ask for a new token this long before the cached one expires, so a
     * token is never presented in its last moments.
     */
    public const EXPIRY_MARGIN_SECONDS = 300;

    private ?string $accessToken = null;

    private ?DateTimeImmutable $refreshAfter = null;

    public function __construct(
        private readonly MicrosoftOAuthSettings $settings,
        private readonly ClientInterface $httpClient,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws SmtpOAuthException when Microsoft does not issue a token
     */
    public function getOauth64(): string
    {
        return base64_encode(sprintf(
            "user=%s\x01auth=Bearer %s\x01\x01",
            $this->settings->mailbox,
            $this->accessToken(),
        ));
    }

    /**
     * @throws SmtpOAuthException
     */
    private function accessToken(): string
    {
        if (
            $this->accessToken !== null
            && $this->refreshAfter !== null
            && $this->clock->now() < $this->refreshAfter
        ) {
            return $this->accessToken;
        }

        $requestedAt = $this->clock->now();
        $token = $this->requestToken();
        $lifetime = max(0, $token['expires_in'] - self::EXPIRY_MARGIN_SECONDS);

        $this->accessToken = $token['access_token'];
        $this->refreshAfter = $requestedAt->modify(sprintf('+%d seconds', $lifetime));

        return $this->accessToken;
    }

    /**
     * @return array{access_token: non-empty-string, expires_in: int}
     *
     * @throws SmtpOAuthException
     */
    private function requestToken(): array
    {
        $body = http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => $this->settings->clientId,
            'client_secret' => $this->settings->clientSecret,
            'scope' => self::SCOPE,
        ]);
        $request = $this->requestFactory
            ->createRequest('POST', sprintf(self::TOKEN_URL_FORMAT, rawurlencode($this->settings->tenantId)))
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withHeader('Accept', 'application/json')
            ->withBody($this->streamFactory->createStream($body));

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            $this->logger->error('Microsoft token request for SMTP could not be sent', ['exception' => $e]);
            throw new SmtpOAuthException('Could not reach Microsoft to get an SMTP access token', 0, $e);
        }

        $status = $response->getStatusCode();
        $payload = json_decode((string) $response->getBody(), true);
        if (!is_array($payload)) {
            $payload = [];
        }

        $accessToken = $payload['access_token'] ?? null;
        $expiresIn = $payload['expires_in'] ?? null;
        if (is_string($expiresIn) && ctype_digit($expiresIn)) {
            $expiresIn = intval($expiresIn);
        }
        if ($status === 200 && is_string($accessToken) && $accessToken !== '' && is_int($expiresIn)) {
            return ['access_token' => $accessToken, 'expires_in' => $expiresIn];
        }

        // Microsoft's error code and description say what to fix (an expired
        // client secret, a missing permission, an unknown tenant) and hold
        // no credential, so they go to the log. The exception text stays
        // generic because PHPMailer callers may show it to the user.
        $error = $payload['error'] ?? null;
        $description = $payload['error_description'] ?? null;
        $this->logger->error('Microsoft did not issue an SMTP access token', [
            'http_status' => $status,
            'error' => is_string($error) ? $error : null,
            'error_description' => is_string($description) ? $description : null,
            'tenant' => $this->settings->tenantId,
            'client_id' => $this->settings->clientId,
        ]);

        throw new SmtpOAuthException('Microsoft did not issue an SMTP access token; see the log for the reason');
    }
}
