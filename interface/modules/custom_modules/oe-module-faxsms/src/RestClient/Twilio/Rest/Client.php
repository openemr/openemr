<?php

/**
 * Minimal Twilio REST client shim (Messages / SMS only).
 *
 * Self-contained replacement for the `twilio/sdk` package, reproducing only the
 * surface the faxsms SMS controller uses:
 *
 *     $client = new Client($username, $password, $accountSid);
 *     $client->messages->create($to, ['from' => ..., 'body' => ...]);
 *     $client->messages->read(['dateSentAfter' => ..., 'dateSentBefore' => ...], $limit);
 *
 * Twilio's Messages API is plain Basic-auth REST (the same family as the
 * SignalWire Compatibility shim), so this rides on the Guzzle client already in
 * core and adds no new dependency. Twilio Programmable Fax was sunset in 2021,
 * so only the SMS surface is reproduced.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\RestClient\Twilio\Rest;

use GuzzleHttp\ClientInterface;

/**
 * Drop-in replacement for Twilio\Rest\Client (Messages/SMS surface only).
 *
 * Constructor mirrors the SDK: new Client($username, $password, $accountSid).
 * With API-key auth, $username is the API Key SID and $password the secret;
 * with auth-token auth, $username is the Account SID and $password the token.
 */
class Client
{
    /** Mirrors $client->messages used by the SMS controller. */
    public MessageList $messages;

    private readonly Transport $transport;

    public function __construct(
        string $username,
        string $password,
        ?string $accountSid = null,
        ?ClientInterface $httpClient = null
    ) {
        $this->transport = new Transport($username, $password, $accountSid, $httpClient);
        $this->messages = new MessageList($this->transport);
    }
}
