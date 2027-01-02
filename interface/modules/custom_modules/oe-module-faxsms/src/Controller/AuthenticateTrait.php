<?php

/**
 * Fax SMS Authentication Module Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\FaxSMS\Controller;

use Exception;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoGenException;
use RingCentral\SDK\Http\ApiException;
use RingCentral\SDK\SDK;

trait AuthenticateTrait
{
    private static int $authAttemptCount = 0;
    private static int $lastAuthAttempt = 0;

    public function authenticate($acl = []): bool|int|string
    {
        if (empty($this->credentials['appKey'])) {
            $this->credentials = $this->getCredentials();
            if (empty($this->credentials['appKey'])) {
                return xl('Missing or Invalid RingCentral Credentials. Please contact your administrator.');
            }
        }
        // Only authenticate if token is invalid or expired
        if ($this->isTokenValid()) {
            return 1;
        }

        return $this->authenticateRingCentral();
    }

    private function isTokenValid(): bool
    {
        if (!$this->platform->loggedIn()) {
            return false;
        }

        $authData = $this->platform->auth()->data();

        // Check if we have expire_time (absolute timestamp)
        if (isset($authData['expire_time'])) {
            // If expire_time is not set or is in the past, return false
            return (time() + 300) < $authData['expire_time'];
        }

        return false;
    }

    private function authenticateRingCentral(): int|string
    {
        self::$authAttemptCount++;
        self::$lastAuthAttempt = time();

        try {
            $authBack = $this->cacheDir . DIRECTORY_SEPARATOR . 'platform.json';
            $cachedAuth = $this->getCachedAuth($authBack);
            if (!empty($cachedAuth['refresh_token'])) {
                $this->platform->auth()->setData($cachedAuth);
            }

            if ($this->platform->loggedIn()) {
                return 1;
            }

            return $this->loginWithJWT();
        } catch (\Throwable $e) {
            if ($this->isSignInFailure($e)) {
                return $this->signInFailure($e);
            }
            throw $e;
        }
    }

    /**
     * Whether a sign-in exception is a failure to report to the user. The
     * SDK throws a plain \Exception for a non-JSON response, so the callers
     * catch \Throwable and rethrow what this rejects: an \Error,
     * \ErrorException or \LogicException is a defect, not a failed sign-in.
     */
    private function isSignInFailure(\Throwable $e): bool
    {
        return !($e instanceof \Error || $e instanceof \ErrorException || $e instanceof \LogicException);
    }

    /**
     * Log a failed sign-in and return a message that is safe to show the user.
     *
     * The message keeps the untranslated "Error: " prefix: the appointment
     * reminder runner and the contact dialog look for it to tell a failed
     * send from a sent one.
     */
    private function signInFailure(\Throwable $e): string
    {
        ServiceContainer::getLogger()->error('RingCentral sign-in failed', ['exception' => $e]);
        return 'Error: ' . xl('Could not sign in to the fax service. See the system log for details.');
    }

    private function getCachedAuth(string $file): array
    {
        if (!file_exists($file)) {
            return [];
        }
        try {
            $error = false;

            $contents = file_get_contents($file);
            if ($contents === false) {
                // exists but not readable
                $error = true;
                return [];
            }

            $json = $this->crypto->decryptFromFilesystem($contents);
            $data = json_decode((string) $json, true, flags: JSON_THROW_ON_ERROR);

            if (!$this->isValidCachedAuth($data)) {
                $error = true;
                return [];
            }
            return $data;
        } catch (CryptoGenException) {
            $error = true;
            return [];
        } finally {
            // If the cache file was invalid in any way, remove the temp file
            if ($error) {
                unlink($file);
            }
        }
    }

    private function isValidCachedAuth(array $authData): bool
    {
        if (empty($authData['access_token']) || empty($authData['expires_in'])) {
            return false;
        }

        // Check if token expires within next 5 minutes
        return (time() + 300) < $authData['expire_time'];
    }

    private function loginWithJWT(): int|string
    {
        $jwt = trim($this->credentials['jwt'] ?? '');
        $maxRetries = 3;
        $baseDelay = 1; // seconds

        for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
            try {
                $this->platform->login(['jwt' => $jwt]);
                if ($this->platform->loggedIn()) {
                    $this->setSession('sessionAccessToken', $this->platform->auth()->data());
                    $this->cacheAuthData($this->platform);
                    return 1;
                }
            } catch (ApiException $e) {
                if ($e->getCode() === 429) {
                    $delay = $baseDelay * 2 ** $attempt; // Exponential backoff
                    sleep($delay);
                    continue;
                }
                return $this->signInFailure($e);
            } catch (\Throwable $e) {
                if ($this->isSignInFailure($e)) {
                    return $this->signInFailure($e);
                }
                throw $e;
            }
        }

        ServiceContainer::getLogger()->error('RingCentral sign-in was rate limited', ['attempts' => $maxRetries]);
        return 'Error: ' . xl('The fax service is busy. Try again in a few minutes.');
    }

    private function cacheAuthData($platform): void
    {
        $data = $platform->auth()->data();
        $jsonData = json_encode($data, flags: JSON_THROW_ON_ERROR);
        $encryptedData = $this->crypto->encryptForFilesystem($jsonData);
        file_put_contents($this->cacheDir . DIRECTORY_SEPARATOR . 'platform.json', $encryptedData);
    }

    /**
     * @throws Exception
     */
    private function initializeSDK(): void
    {
        if (isset($this->credentials['appKey'], $this->credentials['appSecret'])) {
            $this->rcsdk = new SDK($this->credentials['appKey'], $this->credentials['appSecret'], $this->serverUrl, 'OpenEMR', '1.0.0');
            $this->platform = $this->rcsdk->platform();
        } else {
            throw new Exception("App Key and App Secret are required to initialize SDK.");
        }
    }
}
