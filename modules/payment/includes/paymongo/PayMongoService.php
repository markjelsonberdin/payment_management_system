<?php
require_once __DIR__ . '/../PaymentMoney.php';
/**
 * PayMongoService
 * 
 * Handles secure communication with the PayMongo API.
 * Insulates the rest of the application from direct API logic.
 */
final class PayMongoProviderException extends RuntimeException
{
    public function __construct(public readonly string $category, string $diagnostic = '', ?Throwable $previous = null)
    {
        parent::__construct($diagnostic !== '' ? $diagnostic : $category, 0, $previous);
    }
}

class PayMongoService {
    private $config;
    private $baseUrl = 'https://api.paymongo.com/v1';

    public function __construct(?string $secretKey = null) {
        $this->config = require __DIR__ . '/../../config/paymongo.php';
        if ($secretKey !== null) {
            $this->config['secret_key'] = $secretKey;
        }
        
        if (empty($this->config['secret_key'])) {
            throw new PayMongoProviderException('CONFIGURATION_ERROR', 'PayMongo secret key is not configured.');
        }
    }

    /**
     * Helper to make API requests securely
     */
    private function request($method, $endpoint, $data = [], $customHeaders = [], $usePublicKey = false) {
        $url = $this->baseUrl . $endpoint;
        
        $keyToUse = $usePublicKey ? $this->config['public_key'] : $this->config['secret_key'];
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'Authorization: Basic ' . base64_encode($keyToUse . ':')
        ];

        if (!empty($customHeaders)) {
            $headers = array_merge($headers, $customHeaders);
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }
        
        // Timeout handling
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        $errorNumber = curl_errno($ch);
        curl_close($ch);

        if ($response === false) {
            $category = $errorNumber === CURLE_OPERATION_TIMEDOUT ? 'TIMEOUT' : 'NETWORK_ERROR';
            throw new PayMongoProviderException($category, 'PayMongo transport failure: ' . $error);
        }

        $decodedResponse = json_decode($response, true);
        
        if ($httpCode >= 400) {
            $category = in_array($httpCode, [401, 403], true) ? 'AUTHENTICATION_FAILED' : 'PROVIDER_ERROR';
            throw new PayMongoProviderException($category, 'PayMongo HTTP ' . $httpCode . ' response.');
        }

        return $decodedResponse;
    }

    /**
     * Connection Test
     * Makes a lightweight request (e.g., fetching webhooks) just to verify auth.
     */
    public function testConnection() {
        return $this->request('GET', '/webhooks');
    }

    /**
     * Creates a PayMongo Checkout Session
     * 
     * @param float $amount The amount in PHP (e.g. 150.00)
     * @param string $description The description of the payment
     * @param string $referenceNumber Our internal pending payment ID
     * @param string $successUrl Where to redirect on success
     * @param string $cancelUrl Where to redirect if cancelled
     * @param array $channels Payment channels to enable for this checkout (default: ['card', 'gcash', 'paymaya'])
     * @param string|null $idempotencyKey Optional key to prevent duplicate requests
     * @return array The PayMongo API response
     */
    public function createCheckoutSession($amount, $description, $referenceNumber, $successUrl, $cancelUrl, $channels = ['card', 'gcash', 'paymaya'], $idempotencyKey = null) {
        // PayMongo requires amount in cents (e.g. 150.00 PHP = 15000 cents)
        $amountInCents = self::toCentavos($amount);

        $payload = [
            'data' => [
                'attributes' => [
                    'send_email_receipt' => false,
                    'show_description' => true,
                    'show_line_items' => true,
                    'line_items' => [
                        [
                            'currency' => 'PHP',
                            'amount' => $amountInCents,
                            'description' => $description,
                            'name' => 'School Fee Payment',
                            'quantity' => 1
                        ]
                    ],
                    'payment_method_types' => $channels,
                    'reference_number' => (string) $referenceNumber,
                    'success_url' => $successUrl,
                    'cancel_url' => $cancelUrl
                ]
            ]
        ];

        $customHeaders = [];
        if ($idempotencyKey) {
            $customHeaders[] = 'Idempotency-Key: ' . $idempotencyKey;
        }

        return $this->request('POST', '/checkout_sessions', $payload, $customHeaders);
    }

    /**
     * Retrieves an existing PayMongo Checkout Session
     * 
     * @param string $sessionId The PayMongo checkout session ID (cs_...)
     * @return array The PayMongo API response
     */
    public function getCheckoutSession($sessionId) {
        $sessionId = (string) $sessionId;
        if (!preg_match('/^cs_[A-Za-z0-9]+$/', $sessionId)) {
            throw new InvalidArgumentException('Invalid Checkout Session ID.');
        }
        return $this->request('GET', '/checkout_sessions/' . rawurlencode($sessionId));
    }

    /** Explicitly expires a hosted Checkout Session. */
    public function expireCheckoutSession(string $sessionId): array
    {
        if (!preg_match('/^cs_[A-Za-z0-9]+$/', $sessionId)) {
            throw new InvalidArgumentException('Invalid Checkout Session ID.');
        }
        return $this->request('POST', '/checkout_sessions/' . rawurlencode($sessionId) . '/expire', (object) []);
    }

    /**
     * Retrieves an existing Payment Intent (Uses Secret Key)
     */
    public function getPaymentIntent($paymentIntentId) {
        return $this->request('GET', '/payment_intents/' . $paymentIntentId);
    }

    /**
     * Creates a Payment Intent (Server-side, uses Secret Key)
     */
    public function createPaymentIntent($amount, $description, $metadata = [], $idempotencyKey = null) {
        $amountInCents = self::toCentavos($amount);
        
        $payload = [
            'data' => [
                'attributes' => [
                    'amount' => $amountInCents,
                    'payment_method_allowed' => ['qrph'],
                    'currency' => 'PHP',
                    'description' => $description,
                    'metadata' => $metadata
                ]
            ]
        ];

        $headers = $idempotencyKey ? ['Idempotency-Key: ' . $idempotencyKey] : [];
        return $this->request('POST', '/payment_intents', $payload, $headers);
    }

    /**
     * Creates a QR Ph Payment Method (Uses Public Key)
     */
    public function createQrPaymentMethod(int $expirySeconds = 1800) {
        $payload = [
            'data' => [
                'attributes' => [
                    'type' => 'qrph',
                    'expiry_seconds' => $expirySeconds
                ]
            ]
        ];

        return $this->request('POST', '/payment_methods', $payload, [], true); // true = use public key
    }

    /**
     * Attaches a Payment Method to a Payment Intent (Uses Public Key and Client Key)
     */
    public function attachPaymentIntent($paymentIntentId, $paymentMethodId, $clientKey) {
        $payload = [
            'data' => [
                'attributes' => [
                    'payment_method' => $paymentMethodId,
                    'client_key' => $clientKey
                ]
            ]
        ];

        return $this->request('POST', '/payment_intents/' . $paymentIntentId . '/attach', $payload, [], true); // true = use public key
    }

    /**
     * Checks the PayMongo Merchant Capabilities for active payment methods
     */
    public function getMerchantCapabilities(): array
    {
        try {
            $response = $this->request('GET', '/merchants/capabilities/payment_methods');
            
            $capabilities = [];
            if (is_array($response)) {
                // The API seems to return a flat array of payment method codes: ['qrph', 'gcash', 'paymaya', 'card']
                foreach ($response as $method) {
                    if (is_string($method)) {
                        $capabilities[$method] = 'active';
                        // Alias paymaya to maya for internal consistency
                        if ($method === 'paymaya') {
                            $capabilities['maya'] = 'active';
                        }
                    }
                }
                if (!empty($capabilities)) {
                    return $capabilities;
                }
            }
            return [];
        } catch (Exception $e) {
            // Callers must distinguish a failed capability request from a
            // successful response that simply omitted a channel.
            throw $e;
        }
    }

    /** Convert exact DECIMAL strings (or integer/PaymentMoney inputs) to integer centavos without float drift. */
    private static function toCentavos($amount): int {
        $max = PaymentMoney::maxCentavosForDecimal(10, 2);
        if ($amount instanceof PaymentMoney) {
            return PaymentMoney::fromCentavos($amount->toCentavos(), $max)->toCentavos();
        }
        if (is_string($amount)) {
            return PaymentMoney::fromDecimalString(trim($amount), $max)->toCentavos();
        }
        if (is_int($amount)) {
            return PaymentMoney::fromDecimalString($amount . '.00', $max)->toCentavos();
        }
        if (is_float($amount) && is_finite($amount)) {
            return PaymentMoney::fromDecimalString(sprintf('%.2F', $amount), $max)->toCentavos();
        }
        throw new InvalidArgumentException('PayMongo amount must be a valid decimal string or integer.');
    }
}
