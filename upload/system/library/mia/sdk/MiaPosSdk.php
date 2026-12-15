<?php
require_once 'MiaPosApiClient.php';
require_once 'MiaPosAuthClient.php';

class MiaPosSdk
{
    private static $instance = null;
    private $apiClient;
    private $authClient;

    private function __construct($baseUrl, $merchantId, $secretKey)
    {
        $this->authClient = new MiaPosAuthClient($baseUrl, $merchantId, $secretKey);
        $this->apiClient = new MiaPosApiClient($baseUrl);
    }

    public static function getInstance($baseUrl, $merchantId, $secretKey)
    {
        if (self::$instance === null) {
            self::$instance = new MiaPosSdk($baseUrl, $merchantId, $secretKey);
        }
        return self::$instance;
    }

    public function createPayment($paymentData)
    {
        $token = $this->getAccessToken();
        return $this->apiClient->createPayment($token, $paymentData);
    }

    public function getPaymentStatus($paymentId)
    {
        $token = $this->getAccessToken();
        return $this->apiClient->getPaymentStatus($token, $paymentId);
    }

    /**
     * Fetches the public key MIA POS signs callbacks with. The key is not secret, so the shop may cache it.
     */
    public function getPublicKey()
    {
        $token = $this->getAccessToken();
        $publicKey = $this->apiClient->getPublicKey($token);

        if (!is_string($publicKey) || $publicKey === '') {
            throw new Exception('Public key is missing in the response.');
        }

        return $publicKey;
    }

    public function verifySignature($result_str, $signature)
    {
        return $this->verifySignatureWithKey($result_str, $signature, $this->getPublicKey());
    }

    /**
     * Verifies the signature with a public key the shop already has, without calling the API.
     */
    public function verifySignatureWithKey($result_str, $signature, $publicKey)
    {
        if (!is_string($publicKey) || $publicKey === '') {
            throw new Exception('Public key is missing.');
        }

        $publicKeyPem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($publicKey, 64, "\n") . "-----END PUBLIC KEY-----";
        $publicKeyResource = openssl_pkey_get_public($publicKeyPem);

        if ($publicKeyResource === false) {
            throw new Exception('Failed to parse the public key.');
        }

        // A signature that is not valid base64 is a signature that does not match, not an error:
        // the caller answers it like any other invalid signature.
        $decodedSignature = base64_decode($signature, true);
        if ($decodedSignature === false || $decodedSignature === '') {
            if (PHP_VERSION_ID < 80000) {
                openssl_free_key($publicKeyResource);
            }
            return false;
        }

        $verified = openssl_verify(
            $result_str,
            $decodedSignature,
            $publicKeyResource,
            OPENSSL_ALGO_SHA256
        );

        if (PHP_VERSION_ID < 80000) {
            openssl_free_key($publicKeyResource);
        }

        return $verified === 1;
    }

    private function getAccessToken()
    {
        return $this->authClient->getAccessToken();
    }
} 