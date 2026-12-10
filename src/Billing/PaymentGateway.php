<?php

/**
 * Payment Gateways for credit card transactions
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2019 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing;

use Omnipay\Common\CreditCard;
use Omnipay\Common\Http\PsrClient;
use Omnipay\Common\Message\ResponseInterface;
use Omnipay\Omnipay;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;

class PaymentGateway
{
    private $gateway;
    private $card;
    private $apiKey;
    private $transactionKey;
    private $production;

    public function __construct($name)
    {
        $this->production = !OEGlobalsBag::getInstance()->getBoolean('gateway_mode_production');

        $cryptoGen = ServiceContainer::getCrypto();
        $this->apiKey = $cryptoGen->decryptFromDatabase(OEGlobalsBag::getInstance()->getString('gateway_api_key'));
        $this->transactionKey = $cryptoGen->decryptFromDatabase(OEGlobalsBag::getInstance()->getString('gateway_transaction_key'));

        // Setup payment Gateway
        $this->setGateway($name);
    }

    public function setApiKey($key)
    {
        $this->apiKey = $key;
    }

    public function setTransactionKey($key)
    {
        $this->transactionKey = $key;
    }

    public function setProduction($tf)
    {
        $this->production = $tf;
    }

    /**
     * @param $card
     * @return bool|string
     * $card = [];
     * $card['card'] = '';
     * $card['expiremonth'] = '';
     * $card['expireyear'] = '';
     * $card['cvv'] = '';
     */
    public function setCard($card)
    {
        try {
            $ccard = new CreditCard($card);
            $ccard->validate();
            $this->card = $card;
            return true;
        } catch (\Throwable $ex) {
            return $ex->getMessage();
        }
    }

    /**
     * @param $pay
     * @return ResponseInterface|string returns the response object on success, or a string message on redirect/failure/error.
     */
    public function submitPaymentCard($pay)
    {
        try {
            // Send purchase request
            $response = $this->gateway->purchase(
                [
                    'amount' => $pay['amount'],
                    'currency' => $pay['currency'],
                    'card' => $this->card
                ]
            )->send();
            // Process response
            if ($response->isSuccessful()) {
                return $response;
            } elseif ($response->isRedirect()) {
                // Redirect to offsite payment gateway
                return $response->getMessage();
            } else {
                // Payment failed
                return $response->getMessage();
            }
        } catch (\Throwable $ex) {
            return $ex->getMessage();
        }
    }

    /**
     * @param $pay
     * @return ResponseInterface|string returns the response object on success, or a string message on redirect/failure/error.
     */
    public function submitPaymentToken($pay)
    {
        try {
            // Send purchase request with card token
            $response = $this->gateway->purchase($pay)->send();
            // Process response
            if ($response->isSuccessful()) {
                return $response;
            } elseif ($response->isRedirect()) {
                // Redirect to offsite payment gateway
                return $response->getMessage();
            } else {
                // Payment failed
                return $response->getMessage();
            }
        } catch (\Throwable $ex) {
            return $ex->getMessage();
        }
    }

    /**
     * @param $which
     * @return void
     */
    public function setGateway($which): void
    {
        if (isset($this->gateway)) {
            unset($this->gateway);
        }
        if (stripos((string) $which, "stripe") !== false) {
            $gatewayName = 'Stripe';
            $version = StripeAppInfoClient::openemrVersion();
            $this->gateway = Omnipay::create($gatewayName, new StripeAppInfoClient(new PsrClient(), $version));
            $this->gateway->setApiKey($this->apiKey);
        } else {
            $gatewayName = 'AuthorizeNetApi_Api';
            $this->gateway = Omnipay::create($gatewayName);
            $this->gateway->setAuthName($this->apiKey);
            $this->gateway->setTransactionKey($this->transactionKey);
            $this->gateway->setTestMode($this->production);
        }
    }
}
