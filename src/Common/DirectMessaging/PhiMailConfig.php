<?php

/**
 * phiMail Direct Messaging settings: the server plus the account that uses it.
 *
 * @package   OpenEMR
 * @author    EMR Direct <https://www.emrdirect.com/>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2013, 2021 EMR Direct <https://www.emrdirect.com/>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\DirectMessaging;

use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Core\OEGlobalsBag;

final readonly class PhiMailConfig
{
    private const DEFAULT_NOTIFY_USERNAME = 'admin';

    /**
     * @param string $notifyUsername OpenEMR user who receives notes about incoming messages and send failures
     */
    public function __construct(
        public PhiMailServer $server,
        public string $username,
        #[\SensitiveParameter] public string $password,
        public string $notifyUsername,
    ) {
    }

    public static function fromGlobals(OEGlobalsBag $globals, CryptoInterface $crypto): self
    {
        $notifyUsername = $globals->getString('phimail_notify');

        return new self(
            server: PhiMailServer::fromGlobals($globals),
            username: $globals->getString('phimail_username'),
            password: $crypto->decryptFromDatabase($globals->getString('phimail_password')),
            notifyUsername: $notifyUsername === '' ? self::DEFAULT_NOTIFY_USERNAME : $notifyUsername,
        );
    }
}
