<?php

/**
 * @author    Eric Stern <erics@opencoreemr.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 * @link      https://www.open-emr.org
 * @package   OpenEMR
 */

declare(strict_types=1);

namespace OpenEMR\PaymentProcessing\Rainforest;

use OpenEMR\BC\ServiceContainer;
use GuzzleHttp\{Client, ClientInterface};
use InvalidArgumentException;
use Money\Money;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Http\Message\ResponseInterface;
use Ramsey\Uuid\Uuid;
use SensitiveParameter;

/**
 * Wrapper to interact with the Rainforest API
 */
readonly class Api
{
    private const SANDBOX_HOST = 'https://api.sandbox.rainforestpay.com';
    private const PRODUCTION_HOST = 'https://api.rainforestpay.com';

    public function __construct(
        private ClientInterface $client,
        #[SensitiveParameter] private string $apiKey,
        private string $merchantId,
        private string $platformId,
    ) {
    }

    /**
     * Use the RainforestPay APIs to create information needed to use the
     * payment component.
     *
     * @link https://docs.rainforestpay.com/docs/process-payins-via-component
     *
     * TODO: tie this to a specific payment rather than yolo generating a uuid
     * (this isn't a problem in practice with how the components work)
     *
     * @param EncounterData[] $encounters
     *
     * @return array{
     *   payin_config_id: string,
     *   session_key: string,
     * }
     */
    public function getPaymentComponentParameters(Money $amount, string $patientId, array $encounters): array
    {
        self::ensureEncountersSumToAmount($amount, $encounters);
        // TODO: This should leverage Guzzle's abilities to make parallel
        // requests.
        $sessionPayload = [
            'ttl' => 3600,
            'statements' => [
                [
                    'permissions' => ['group#payment_component'],
                    'constraints' => [
                        'merchant' => [
                            'merchant_id' => $this->merchantId,
                        ],
                    ],
                ],
            ],
        ];
        /**
         * (plus much more)
         *
         * @var array{
         *   data: array{
         *     session_key: string,
         *   }
         * }
         */
        $sessionResponse = $this->post('/v1/sessions', $sessionPayload);
        $sessionKey = $sessionResponse['data']['session_key'];


        $payinPayload = [
            'merchant_id' => $this->merchantId,
            'idempotency_key' => Uuid::uuid4()->toString(),
            'amount' => (int) $amount->getAmount(),
            'currency_code' => $amount->getCurrency()->getCode(),
            'metadata' => new Metadata(
                patientId: $patientId,
                encounters: $encounters,
            ),
        ];
        /**
         * (plus much more)
         *
         * @var array{
         *   data: array{
         *     payin_config_id: string,
         *   }
         * }
         */
        $payinResponse = $this->post('/v1/payin_configs', $payinPayload);
        $payinConfigId = $payinResponse['data']['payin_config_id'];

        return [
            'payin_config_id' => $payinConfigId,
            'session_key' => $sessionKey,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        $response = $this->client->request('POST', $path, [
            'json' => $payload,
            'headers' => [
                'Authorization' => sprintf('Bearer %s', $this->apiKey),
            ],
        ]);
        return self::parseResponse($response);
    }

    /**
     * Creates a client configured for internal use to interact with the
     * RainforestPay APIs. This is not part of the constructor so that a mock
     * client can be passed in during testing.
     */
    private static function makeClient(bool $liveMode): ClientInterface
    {
        return new Client([
            'base_uri' => $liveMode ? self::PRODUCTION_HOST : self::SANDBOX_HOST,
            'headers' => [
                'Rainforest-Api-Version' => '2024-10-16',
                'accept' => 'application/json',
                'content-type' => 'application/json',
            ],
        ]);
    }

    /**
     * Non-preferred but easy-to-use path.
     */
    public static function makeFromGlobals(OEGlobalsBag $bag): Api
    {
        $crypto = ServiceContainer::getCrypto();
        $apiKey = $crypto->decryptFromDatabase($bag->getString('rainforest_api_key'));
        $mid = $bag->getString('rainforest_merchant_id');
        $pid = $bag->getString('rainforest_platform_id');

        $prod = $bag->getBoolean('gateway_mode_production');

        $client = self::makeClient($prod);
        return new Api(
            client: $client,
            apiKey: $apiKey,
            merchantId: $mid,
            platformId: $pid,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function parseResponse(ResponseInterface $response): array
    {
        $json = (string) $response->getBody();
        /** @var array<string, mixed> */
        $parsed = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        return $parsed;
    }

    /**
     * Reject payin configs whose per-encounter amounts do not sum to the
     * authorized payment amount. Complementary to the composite-key binding
     * check in `Apis\GetPayinComponentParameters::parseRawRequest`: the
     * binding check rejects encounters that do not belong to the patient,
     * this check rejects mismatched-total configs where the per-encounter
     * amounts would spread the authorized amount across arbitrary encounters
     * (attributing the credit however the caller chooses, provided the total
     * still matches).
     *
     * Runs before any network traffic to Rainforest so a mismatched total
     * cannot create a payin_config at all.
     *
     * @param EncounterData[] $encounters
     */
    private static function ensureEncountersSumToAmount(
        Money $amount,
        array $encounters,
    ): void {
        $sum = new Money('0', $amount->getCurrency());
        foreach ($encounters as $encounter) {
            $sum = $sum->add($encounter->amount);
        }
        if (!$sum->equals($amount)) {
            $difference = $amount->subtract($sum);
            throw new InvalidArgumentException(sprintf(
                'Encounter total (%s %s) does not match payment amount (%s %s); difference: %s %s',
                $sum->getAmount(),
                $sum->getCurrency()->getCode(),
                $amount->getAmount(),
                $amount->getCurrency()->getCode(),
                $difference->getAmount(),
                $difference->getCurrency()->getCode(),
            ));
        }
    }
}
