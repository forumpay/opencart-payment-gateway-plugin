<?php

namespace ForumPay\PaymentGateway\OpenCartExtension\Model\Payment;

use ForumPay\PaymentGateway\OpenCartExtension\Exception\ForumPayException;
use ForumPay\PaymentGateway\OpenCartExtension\Model\Configuration;
use ForumPay\PaymentGateway\OpenCartExtension\Model\Data\Payer\Payer;
use ForumPay\PaymentGateway\OpenCartExtension\Model\UrlValidator;
use ForumPay\PaymentGateway\PHPClient\Http\Exception\ApiExceptionInterface;
use ForumPay\PaymentGateway\PHPClient\PaymentGatewayApi;
use ForumPay\PaymentGateway\PHPClient\PaymentGatewayApiInterface;
use ForumPay\PaymentGateway\PHPClient\Response\CheckPaymentResponse;
use ForumPay\PaymentGateway\PHPClient\Response\GetCurrencyListResponse;
use ForumPay\PaymentGateway\PHPClient\Response\GetRateResponse;
use ForumPay\PaymentGateway\PHPClient\Response\GetTransactions\TransactionInvoice;
use ForumPay\PaymentGateway\PHPClient\Response\MeResponse;
use ForumPay\PaymentGateway\PHPClient\Response\GetWalletAppsResponse;
use ForumPay\PaymentGateway\PHPClient\Response\PingResponse;
use ForumPay\PaymentGateway\PHPClient\Response\RequestKycResponse;
use ForumPay\PaymentGateway\PHPClient\Response\StartPaymentResponse;
use Psr\Log\LoggerInterface;

/**
 * ForumPay payment method model
 */
class ForumPay
{
    /**
     * @var PaymentGatewayApiInterface|null
     */
    private ?PaymentGatewayApiInterface $apiClient = null;

    /**
     * @var Configuration
     */
    private Configuration $configuration;

    /**
     * @var OrderManager
     */
    private OrderManager $orderManager;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $psrLogger;

    /**
     * Constructor
     *
     * @param Configuration $configuration
     * @param OrderManager $orderManager
     * @param LoggerInterface $psrLogger
     */
    public function __construct(
        Configuration $configuration,
        OrderManager $orderManager,
        LoggerInterface $psrLogger
    ) {
        $this->orderManager = $orderManager;
        $this->configuration = $configuration;
        $this->psrLogger = $psrLogger;
    }

    /**
     * Return the list of all available currencies as defined on merchant account
     *
     * @param string $orderId
     * @throws ApiExceptionInterface
     * @throws \Exception
     */
    public function getCryptoCurrencyList(string $orderId): GetCurrencyListResponse
    {
        $currency = $this->orderManager->getOrderCurrency($orderId);

        if ($currency === null) {
            throw new \Exception('Store currency could not be determined');
        }

        return $this->getApiClient()->getCurrencyList($currency);
    }

    /**
     * Get rate for a requested currency
     *
     * @param string $orderId
     * @throws ApiExceptionInterface
     */
    public function getRate(string $orderId, string $currency): GetRateResponse
    {
        return $this->getApiClient()->getRate(
            $this->configuration->getPosId(),
            $this->orderManager->getOrderCurrency($orderId),
            $this->orderManager->getOrderTotal($orderId),
            $currency,
            $this->configuration->isAcceptZeroConfirmations() ? 'true' : 'false',
            null,
            null,
            null
        );
    }

    /**
     * Get rates for multiple currencies
     *
     * @param string $orderId
     * @param string $currencies Comma-separated list of currency codes (e.g., "BTC,ETH")
     * @return mixed
     * @throws ApiExceptionInterface
     */
    public function getRates(string $orderId, string $currencies)
    {
        return $this->getApiClient()->getRates(
            $this->configuration->getPosId(),
            $this->orderManager->getOrderCurrency($orderId),
            $this->orderManager->getOrderTotal($orderId),
            $currencies,
            $this->configuration->isAcceptZeroConfirmations() ? 'true' : 'false',
            null,
            null,
            null,
            null
        );
    }

    /**
     * @return RequestKycResponse
     * @throws ApiExceptionInterface
     */
    public function requestKyc(): RequestKycResponse
    {
        return $this->getApiClient()->requestKyc($this->orderManager->getOrderCustomerEmail());
    }

    /**
     * Initiate a start payment and crate order on ForumPay
     *
     * @param string $currency
     * @param ?string $kycPin
     * @param string $paymentId
     * @param Payer|null $payer
     * @return StartPaymentResponse
     * @throws ApiExceptionInterface
     */
    public function startPayment(
        string $currency,
        ?string $kycPin,
        string $paymentId = '',
        ?Payer $payer = null
    ): StartPaymentResponse {
        $orderId = $this->orderManager->getOrderId();

        $response = $this->getApiClient()->startPayment(
            $this->configuration->getPosId(),
            $this->orderManager->getOrderCurrency($orderId),
            $paymentId,
            $this->orderManager->getOrderTotal($orderId),
            $currency,
            $orderId,
            $this->configuration->isAcceptZeroConfirmations() ? 'true' : 'false',
            $this->orderManager->getOrderCustomerIpAddress(),
            $this->orderManager->getOrderCustomerEmail(),
            $this->orderManager->getOrderCustomerId() . '_' . $this->configuration->getPosId(),
            'false',
            '',
            'false',
            null,
            null,
            null,
            null,
            null,
            $kycPin,
            'false',
            $this->configuration->getWebhookUrl(),
            null,
            null,
            null,
            $payer ? $payer->toArray() : null,
            $this->configuration->getNetworkProcessingFeePaidBy()
        );

        $this->orderManager->saveOrderMetaData(
            $orderId,
            $response->getPaymentId(),
            $response->toArray()
        );

        $this->cancelAllPayments($orderId, $response->getPaymentId());
        $this->orderManager->setForumPayOrderId($orderId);
        $this->orderManager->unsetOrderId();
        return $response;
    }


    /**
     * Get detailed payment information for ForumPay
     *
     * @throws ApiExceptionInterface
     */
    public function checkPayment(string $paymentId): CheckPaymentResponse
    {
        $meta = $this->orderManager->getOrderMetaData($paymentId);
        $cryptoCurrency = $meta['currency'];
        $address = $meta['address'];

         $response = $this->getApiClient()->checkPayment(
            $this->configuration->getPosId(),
            $cryptoCurrency,
            $paymentId,
            $address
        );

        $orderId = $this->orderManager->getOrderIdByPaymentId($paymentId);

        if (strtolower($response->getStatus()) === 'cancelled') {
            if (!$this->checkAllPaymentsAreCanceled($orderId)) {
                $this->orderManager->updateOrderStatus($orderId, $response->getStatus());
                return $response;
            }
        }

        $updatedData = array_merge($meta, $response->toArray());

        $this->orderManager->saveOrderMetaData(
            $orderId,
            $paymentId,
            $updatedData,
            true
        );

        $this->orderManager->updateOrderStatus($orderId, $response->getStatus());

        return $response;
    }

    /**
     * Cancel give payment on ForumPay
     *
     * @param string $paymentId
     * @param string $reason
     * @param string $description
     * @return void
     *
     * @throws ApiExceptionInterface
     */
    public function cancelPaymentByPaymentId(
        string $paymentId,
        string $reason = '',
        string $description = ''
    ): void {
        $meta = $this->orderManager->getOrderMetaData($paymentId);
        $currency = $meta['currency'];
        $address = $meta['address'];
        $this->cancelPayment($paymentId, $currency, $address, $reason, $description);
    }

    /**
     * Cancel give payment on ForumPay
     *
     * @param string $paymentId
     * @param string $currency
     * @param string $address
     * @param string $reason
     * @param string $description
     *
     * @throws ApiExceptionInterface
     */
    public function cancelPayment(
        string $paymentId,
        string $currency,
        string $address,
        string $reason = '',
        string $description = ''
    ): void {
        $this->getApiClient()->cancelPayment(
            $this->configuration->getPosId(),
            $currency,
            $paymentId,
            $address,
            $reason,
            substr($description, 0, 255),
        );
    }

    /**
     * Cancel all except existingPayment on ForumPay
     *
     * @throws ApiExceptionInterface
     * @throws \Exception
     */
    private function cancelAllPayments(string $orderId, string $existingPaymentId): void
    {
        $existingPayments = $this->getApiClient()->getTransactions(null, null, $orderId);

        $posId = $this->configuration->getPosId();

        /** @var TransactionInvoice $existingPayment */
        foreach ($existingPayments->getInvoices() as $existingPayment) {
            if (
                $existingPayment->getPaymentId() === $existingPaymentId
                || $existingPayment->getPosId() !== $posId
                || strtolower($existingPayment->getStatus()) !== 'waiting'
                || $existingPayment->getPosId() !== $this->configuration->getPosId()
            ) {
                continue;
            }

            try {
                $this->cancelPayment(
                    $existingPayment->getPaymentId(),
                    $existingPayment->getCurrency(),
                    $existingPayment->getAddress()
                );
            } catch (ApiExceptionInterface $e) {
                if (stripos($e->getMessage(), 'Payment not found') === false) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Check if all payments for a given order are canceled on ForumPay
     *
     * @param string $orderId
     * @return bool
     * @throws ApiExceptionInterface
     * @throws \Exception
     */
    private function checkAllPaymentsAreCanceled(string $orderId): bool
    {
        $existingPayments = $this->getApiClient()->getTransactions(null, null, $orderId);

        /** @var TransactionInvoice $existingPayment */
        foreach ($existingPayments->getInvoices() as $existingPayment) {
            if (
                strtolower($existingPayment->getStatus()) !== 'cancelled'
                && $existingPayment->getPosId() === $this->configuration->getPosId()
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get list of available wallet apps
     *
     * @return GetWalletAppsResponse
     * @throws ApiExceptionInterface
     */
    public function getWalletApps(): GetWalletAppsResponse
    {
        return $this->getApiClient()->getWalletApps();
    }

    /**
     * Get instance identifier for webhook probe validation.
     *
     * @return string
     */
    public function getInstanceIdentifier(): string
    {
        return sprintf(
            '%s-%s-%s',
            'forumpay-opencart',
            $this->configuration->getPluginVersion(),
            $this->configuration->getOpenCartVersion()
        );
    }

    /**
     * Ping api to check configuration
     *
     * @param string $apiEnv
     * @param string $apiKey
     * @param string $apiSecret
     * @param string $apiUrlOverride
     * @param string $webhookUrl
     *
     * @return PingResponse
     * @throws ApiExceptionInterface
     */
    public function ping(
        string $apiEnv,
        string $apiKey,
        string $apiSecret,
        string $apiUrlOverride,
        string $webhookUrl = ''
    ): PingResponse {
        $apiUrlOverride = trim($apiUrlOverride);
        if ($apiUrlOverride !== '' && ($error = UrlValidator::apiUrlError($apiUrlOverride)) !== null) {
            throw new ForumPayException(
                $error,
                UrlValidator::INVALID_URL_ERROR_CODE
            );
        }

        $webhookUrl = trim($webhookUrl);
        if ($webhookUrl !== '' && ($error = UrlValidator::webhookUrlError($webhookUrl)) !== null) {
            throw new ForumPayException(
                $error,
                UrlValidator::INVALID_URL_ERROR_CODE
            );
        }

        $apiUrl = $apiUrlOverride !== '' ? $apiUrlOverride : trim($apiEnv);
        if (!UrlValidator::isAllowedApiUrl($apiUrl)) {
            throw new ForumPayException('Invalid API environment URL.');
        }

        $credentials = $this->configuration->resolveCredentials($apiEnv, $apiUrlOverride, $apiKey, $apiSecret);

        return $this->initApiClient(
            $apiUrl,
            $credentials['apiUser'],
            $credentials['apiSecret']
        )->ping($webhookUrl !== '' ? $webhookUrl : null);
    }

    /**
     * Fetch the authenticated API key profile, including permissions.
     *
     * @param string $apiEnv
     * @param string $apiKey
     * @param string $apiSecret
     * @param string $apiUrlOverride
     *
     * @return MeResponse
     * @throws ApiExceptionInterface
     */
    public function getMe(string $apiEnv, string $apiKey, string $apiSecret, string $apiUrlOverride): MeResponse
    {
        $apiUrlOverride = trim($apiUrlOverride);
        if ($apiUrlOverride !== '' && ($error = UrlValidator::apiUrlError($apiUrlOverride)) !== null) {
            throw new ForumPayException(
                $error,
                UrlValidator::INVALID_URL_ERROR_CODE
            );
        }

        $apiUrl = $apiUrlOverride !== '' ? $apiUrlOverride : trim($apiEnv);
        if (!UrlValidator::isAllowedApiUrl($apiUrl)) {
            throw new ForumPayException('Invalid API environment URL.');
        }

        $credentials = $this->configuration->resolveCredentials($apiEnv, $apiUrlOverride, $apiKey, $apiSecret);

        return $this->initApiClient(
            $apiUrl,
            $credentials['apiUser'],
            $credentials['apiSecret']
        )->getMe();
    }

    /**
     * Create the API client from the saved settings on first use, so a saved custom environment URL that
     * is no longer allowed (e.g. http:// saved before HTTPS was required) fails the request with a clear
     * error instead of a fatal error on every plugin request.
     *
     * @return PaymentGatewayApiInterface
     * @throws ForumPayException
     */
    private function getApiClient(): PaymentGatewayApiInterface
    {
        if ($this->apiClient !== null) {
            return $this->apiClient;
        }

        $apiUrlOverride = trim((string) $this->configuration->getApiUrlOverride());
        if ($apiUrlOverride !== '' && ($error = UrlValidator::apiUrlError($apiUrlOverride)) !== null) {
            throw new ForumPayException(
                $error,
                UrlValidator::INVALID_URL_ERROR_CODE
            );
        }

        $this->apiClient = $this->initApiClient(
            trim((string) $this->configuration->getApiUrl()),
            (string) $this->configuration->getMerchantApiUser(),
            (string) $this->configuration->getMerchantApiSecret()
        );

        return $this->apiClient;
    }

    /**
     * Initialize Api Client
     *
     * @param string $apiUrl
     * @param string $apiUser
     * @param string $apiSecret
     *
     * @return PaymentGatewayApiInterface
     */
    private function initApiClient(string $apiUrl, string $apiUser, string $apiSecret): PaymentGatewayApiInterface
    {
        return new PaymentGatewayApi(
            $apiUrl,
            $apiUser,
            $apiSecret,
            sprintf(
                'fp-pgw[%s] OC %s on PHP %s',
                $this->configuration->getPluginVersion(),
                $this->configuration->getOpenCartVersion(),
                phpversion()
            ),
            $this->configuration->getStoreLocale(),
            null,
            $this->psrLogger
        );
    }
}
