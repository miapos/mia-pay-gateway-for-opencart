<?php
// Stub of the plugins' bundled MiaPosApiClient: the public key is the harness key, payment status is
// the scenario's answer. The real bundled MiaPosSdk.php (verifySignature with openssl) runs on top.
class MiaPosApiClient
{
    public function __construct($baseUrl)
    {
    }

    public function createPayment($token, $paymentData)
    {
        $GLOBALS['H']['create_calls'] = isset($GLOBALS['H']['create_calls']) ? $GLOBALS['H']['create_calls'] + 1 : 1;
        // The request as the module sends it, and the return token of its success URL.
        $GLOBALS['H']['create_payloads'][] = $paymentData;
        if (preg_match('/[?&]salt=([0-9a-fA-F]+)/', (string)$paymentData['successUrl'], $m)) {
            $GLOBALS['H']['start_token'] = $m[1];
        }
        $mode = isset($GLOBALS['H']['create']) ? $GLOBALS['H']['create'] : 'throw';
        if ($mode === 'ok') {
            return array('paymentId' => H_P_NEW, 'checkoutPage' => 'https://checkout.invalid/' . H_P_NEW);
        }
        if ($mode === 'error_echoing_urls') {
            // A validation answer that quotes the request's URLs, with the return token in them.
            throw new Exception("HTTP Error: 400, Response: {\"errorCode\":\"VALIDATION_ERROR\",\"errorMessage\":\"Field 'successUrl' with value '"
                . $paymentData['successUrl'] . "' failed validation/nField 'failUrl' with value '" . $paymentData['failUrl'] . "' failed validation\"}");
        }
        if ($mode === 'error_with_details') {
            // What an API error looks like: the URL and the transport error or the API answer.
            throw new Exception('cURL error: HARNESS_API_DETAIL while calling https://ecomm.invalid/ecomm/api/v1/pay');
        }
        throw new Exception('createPayment is not available in the harness');
    }

    public function getPaymentStatus($token, $paymentId)
    {
        $GLOBALS['H']['api_calls'][] = $paymentId;
        $api = $GLOBALS['H']['api'];
        if ($api === 'down') {
            throw new Exception('cURL error: Could not resolve host');
        }
        if (!isset($api[$paymentId])) {
            throw new Exception('HTTP Error: 400, Response: payment not found');
        }
        return $api[$paymentId];
    }

    public function getPublicKey($token)
    {
        $GLOBALS['H']['key_calls'] = isset($GLOBALS['H']['key_calls']) ? $GLOBALS['H']['key_calls'] + 1 : 1;
        if (!empty($GLOBALS['H']['key_down'])) {
            throw new Exception('cURL error: Could not resolve host');
        }
        $k = h_keys();
        return $k['pub_b64'];
    }
}
