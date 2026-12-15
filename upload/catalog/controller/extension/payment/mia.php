<?php

require_once DIR_SYSTEM . 'library/mia/sdk/MiaPosSdk.php';

class ControllerExtensionPaymentMia extends Controller
{
    private $log;
    private $miaSdk;

    protected $p_success = "SUCCESS";
    protected $p_created = "CREATED";
    protected $p_expired = "EXPIRED";
    protected $p_failed = "FAILED";
    protected $p_declined = "DECLINED";
    protected $p_pending = "PENDING";

    // Seconds a request waits for another one (a callback or the buyer's return) that is updating the same order.
    const ORDER_LOCK_SECONDS = 10;
    // Longest part of a received text that is written to the log.
    const LOG_MAX_LENGTH = 2000;
    // Seconds a cached MIA POS public key is used before it is fetched again (the shop's cache may drop it
    // sooner). The key is not secret.
    const PUBLIC_KEY_TTL = 86400;
    // A cached key younger than this is not fetched again when a signature does not match it, so callbacks
    // with a signature that does not match do not make the shop call the API on every request.
    const PUBLIC_KEY_MIN_AGE = 300;
    // Seconds after a failed key fetch before the key is fetched again, so a flood of callbacks while the key
    // is not cached does not turn into a flood of API calls.
    const PUBLIC_KEY_RETRY_SECONDS = 60;
    // Code of the errors pay() throws with a text of the module that the buyer may see as it is.
    const BUYER_ERROR = 7710301;
    // Earlier payments of the order that a return to the success page asks the MIA POS API about: a buyer opens
    // a few tabs at most, and the buyer waits for every answer.
    const EARLIER_PAYMENTS_CHECKED = 3;

    public function __construct($registry)
    {
        parent::__construct($registry);

        // Initialize logging
        $this->log = new Log('mia_pos_pay.log');

        // Get configuration settings for SDK initialization
        $baseUrl = $this->config->get('payment_mia_base_url');
        $merchantId = $this->config->get('payment_mia_merchant_id');
        $secretKey = $this->config->get('payment_mia_secret_key');

        // Initialize MiaPosSdk if configuration parameters are valid
        if ($baseUrl && $merchantId && $secretKey) {
            $this->miaSdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);
        } else {
            $this->logIfDebug('MIA SDK initialization failed. Missing configuration parameters.', 'error');
        }
    }

    /**
     * Renders the payment method on the checkout page
     *
     * @return string Rendered HTML or error message
     */
    public function index()
    {
        $this->load->language('extension/payment/mia');
        $this->load->model('checkout/order');

        $data['button_confirm'] = $this->language->get('button_confirm');
        $data['action'] = $this->url->link('extension/payment/mia/pay', '', true);

        // Check if the order currency is supported
        $supportedCurrencies = ['MDL'];
        $order_id = $this->session->data['order_id'];
        $order_info = $this->model_checkout_order->getOrder($order_id);

        if (!in_array($order_info['currency_code'], $supportedCurrencies)) {
            $error_message = $this->language->get('error_currency_not_supported');
            $this->logIfDebug("Unsupported currency: {$order_info['currency_code']}. Order ID: $order_id", 'error');
            return '<div class="alert alert-danger">' . $error_message . '</div>';
        }

        // Render the payment method template
        return $this->load->view('extension/payment/mia', $data);
    }


    public function pay()
    {
        $this->load->model('checkout/order');
        $this->load->language('extension/payment/mia');

        $order_id = isset($this->session->data['order_id']) ? (int)$this->session->data['order_id'] : 0;
        $orderBusy = false;
        // The order's return token, left out of every text logged here.
        $salt = '';
        try {
            $this->logIfDebug("Processing payment for order ID: $order_id", 'info');

            $order_info = $this->model_checkout_order->getOrder($order_id);
            if (!$order_info) {
                throw $this->buyerError('error_no_order');
            }

            // A new payment only for an order placed with this payment method that is new or still waits for
            // payment. A paid, shipped or cancelled order would be set back to pending.
            if (!$this->isMiaOrder($order_info) || !$this->isPayable($order_info)) {
                throw $this->buyerError('error_invalid_session');
            }

            // Validate configuration
            if (empty($this->config->get('payment_mia_merchant_id')) ||
                empty($this->config->get('payment_mia_terminal_id'))) {
                throw $this->buyerError('error_configuration');
            }

            // The order must be in MDL with a usable exchange rate: the amount is sent in MDL
            $amount = $this->orderAmountMdl($order_info);
            if ($amount === null) {
                $this->logError("Payment for order ID $order_id not started: the order has no usable MDL amount (currency code or exchange rate)");
                throw $this->buyerError('error_currency_not_supported');
            }

            // Prepare MIA POS SDK
            $sdk = $this->miaSdk;
            if (!$sdk) {
                throw $this->buyerError('error_sdk_initialization');
            }

            // The order's one token for the success and fail URLs, which the buyer's return must carry: every
            // payment start of the order sends MIA POS the same request
            $salt = $this->returnToken(
                $this->config->get('payment_mia_terminal_id'),
                $order_id,
                $this->config->get('payment_mia_secret_key')
            );

            // Build payment request data
            $payment_data = [
                'terminalId' => $this->config->get('payment_mia_terminal_id'),
                'orderId' => (string)$order_id,
                'amount' => (float)$amount,
                'currency' => 'MDL',
                'language' => $this->config->get('payment_mia_language'),
                'payDescription' => sprintf($this->language->get('text_order_description'), $order_id),
                'paymentType' => $this->config->get('payment_mia_payment_type'),
                'directRedirect' => $this->config->get('payment_mia_payment_type') === 'qr'
                    && (bool)$this->config->get('payment_mia_direct_redirect'),
                'clientName' => substr(trim($order_info['payment_firstname'] . ' ' . $order_info['payment_lastname']), 0, 128),
                'clientPhone' => substr($order_info['telephone'], 0, 40),
                'clientEmail' => $order_info['email'],
                'callbackUrl' => $this->url->link('extension/payment/mia/callback', '', true),
                'successUrl' => $this->url->link("extension/payment/mia/success&orderId=$order_id&salt=$salt", '', true),
                'failUrl' => $this->url->link("extension/payment/mia/fail&orderId=$order_id&salt=$salt", '', true),
            ];

            // Without the buyer's personal data and the return token
            $this->logIfDebug("Payment request data: " . json_encode(
                array_diff_key($payment_data, array_flip(['clientName', 'clientPhone', 'clientEmail', 'successUrl', 'failUrl'])),
                JSON_PRETTY_PRINT
            ), 'info');

            // Create payment via SDK. Its error text can hold the API URL or answer: it goes to the log only, the
            // buyer and the order history get a fixed text.
            try {
                $response = $sdk->createPayment($payment_data);
            } catch (Exception $e) {
                $this->logError("Payment for order ID $order_id could not be created: " . $this->logText($this->hideToken($this->stripStatement($e->getMessage()), $salt)));
                throw $this->buyerError('error_invalid_response');
            }
            $this->logIfDebug("MIA POS response: " . $this->hideToken(json_encode($response, JSON_PRETTY_PRINT), $salt), 'info');

            if (!isset($response['paymentId']) || !isset($response['checkoutPage'])) {
                throw $this->buyerError('error_invalid_response');
            }

            // A callback of an earlier payment may have paid the order meanwhile: the order is read again under
            // its lock, and the new payment is saved and the order set to pending only while it is still payable.
            if (!$this->lockOrder($order_id)) {
                // Another request (a callback, the buyer's return) is updating the order: the buyer may retry.
                $orderBusy = true;
                throw $this->buyerError('error_order_busy');
            }
            try {
                $order_info = $this->model_checkout_order->getOrder($order_id);
                if (!$order_info || !$this->isPayable($order_info)) {
                    $this->logIfDebug("Order ID $order_id no longer waits for payment, new payment {$response['paymentId']} not used", 'error');
                    throw $this->buyerError('error_invalid_session');
                }
                // Save payment details in order history
                $this->model_checkout_order->addOrderHistory(
                    $order_id,
                    $this->config->get('payment_mia_order_pending_status_id'),
                    sprintf("mia_payment_id: %s, redirect_salt: %s", $response['paymentId'], $salt),
                    false
                );
            } finally {
                $this->unlockOrder($order_id);
            }
            $this->session->data['mia_order_id'] = $order_id;

            $this->logIfDebug($this->hideToken("Payment initiated successfully for order ID: $order_id. Redirecting to: {$response['checkoutPage']}", $salt), 'info');

            // Redirect to payment page
            $this->response->redirect($response['checkoutPage']);
        } catch (Throwable $e) {
            // The buyer and the order history get only texts of the module. Any other error (of the database or
            // the mail, for one) can hold SQL or server details: it goes to the log only, and a log that fails
            // too does not stop the answer.
            if ($e instanceof Exception && $e->getCode() === self::BUYER_ERROR) {
                $error_message = $e->getMessage();
                $this->logSafely("Payment error for order ID: $order_id - " . $this->hideToken($this->stripStatement($error_message), $salt), false);
            } else {
                $error_message = $this->language->get('error_payment_start');
                $this->logSafely("Payment for order ID $order_id could not be started: " . $this->logText($this->hideToken($this->stripStatement($e->getMessage()), $salt)));
            }
            if (!$orderBusy) {
                // Not while another request holds the order: the note would wait for the lock once more.
                try {
                    $this->recordPaymentStartFailure($order_id, $error_message);
                } catch (Throwable $noteError) {
                    // Nothing stops the buyer's failure page.
                    $this->logSafely("Order ID $order_id: the failed payment start could not be recorded: " . $this->logText($this->hideToken($this->stripStatement($noteError->getMessage()), $salt)));
                }
            }

            // Redirect to failure page with error message
            $this->session->data['error'] = $error_message;
            $this->response->redirect($this->url->link('checkout/failure', '', true));
        }
    }

    /** An error of pay() whose message is a text of the module, shown to the buyer as it is. */
    private function buyerError($messageKey)
    {
        return new Exception($this->language->get($messageKey), self::BUYER_ERROR);
    }

    /**
     * The return token of the order's success and fail URLs: one per order, computed from the shop's secret key,
     * the terminal and the order, so that every payment start of the order sends MIA POS the same request. It
     * cannot be computed without the secret key.
     *
     * @param string $terminalId The terminal of the module's settings
     * @param int    $orderId    The order
     * @param string $secretKey  The merchant's secret key
     * @return string 32 hexadecimal characters
     */
    private function returnToken($terminalId, $orderId, $secretKey)
    {
        return substr(hash_hmac('sha256', 'mia-pos-return-token|' . $terminalId . '|' . $orderId, (string)$secretKey), 0, 32);
    }

    /**
     * A note in the order history (not sent to the customer) that a payment could not be started, written
     * under the order lock with the order read again, so a status another request has just set is kept. An
     * error here, taking the lock included (the database may be down), is logged and does not hide the first
     * one.
     */
    private function recordPaymentStartFailure($orderId, $message)
    {
        if (!$orderId) {
            return;
        }
        try {
            if (!$this->lockOrder($orderId)) {
                return;
            }
            try {
                $current = $this->model_checkout_order->getOrder($orderId);
                if ($current) {
                    $this->model_checkout_order->addOrderHistory(
                        $orderId,
                        $current['order_status_id'],
                        sprintf($this->language->get('text_payment_failed'), $message),
                        false
                    );
                }
            } finally {
                $this->unlockOrder($orderId);
            }
        } catch (Throwable $e) {
            $this->logSafely("Order ID $orderId: the note on the failed payment start could not be added: " . $this->logText($this->stripStatement($e->getMessage())));
        }
    }

    public function callback()
    {
        $sdk = $this->miaSdk;
        $this->load->model('checkout/order');
        $this->load->language('extension/payment/mia');

        try {
            $rawPost = (string)file_get_contents('php://input');
            // Nothing of the body is logged before the signature is verified: only its length and a short hash.
            $this->logIfDebug("MIA POS callback received: " . strlen($rawPost) . " bytes, sha256 " . substr(hash('sha256', $rawPost), 0, 12));

            $callbackData = json_decode($rawPost, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->refuseCallback('JSON decode error: ' . json_last_error_msg());
                return;
            }

            if (!is_array($callbackData) || !isset(
                $callbackData['result'],
                $callbackData['signature'],
                $callbackData['result']['orderId'],
                $callbackData['result']['status'],
                $callbackData['result']['paymentId']) || !is_array($callbackData['result'])
            ) {
                $this->refuseCallback('invalid callback data structure');
                return;
            }

            $result = $callbackData['result'];

            if (!$sdk) {
                // Logged whatever the log settings: every callback fails until the module is configured.
                $this->logError('MIA POS callback: SDK is not configured');
                http_response_code(500);
                echo 'Configuration error';
                return;
            }

            // The payment must be of this shop's terminal. This is checked before the order is looked up.
            $terminalId = (string)$this->config->get('payment_mia_terminal_id');
            if (!isset($result['terminalId']) || !is_string($result['terminalId']) || $result['terminalId'] !== $terminalId) {
                $this->refuseCallback("the payment is not from this shop's terminal");
                return;
            }

            try {
                $resultStr = $this->formSignStringByResult($result);
            } catch (InvalidArgumentException $e) {
                // The message names fields of the request: not logged before the signature is verified. Logged
                // even with debug off: a field MIA POS starts sending makes every callback fail here.
                $this->refuseCallback('result fields missing, not signed by MIA POS or not signable', true);
                return;
            }
            if (!is_string($callbackData['signature']) || $callbackData['signature'] === '') {
                $this->refuseCallback('signature missing or not a string');
                return;
            }
            try {
                $isSignatureValid = $this->verifySignature($sdk, $resultStr, $callbackData['signature']);
            } catch (Exception $e) {
                $this->logError("MIA POS callback: the signature could not be checked, MIA POS will retry: " . $this->logText($this->stripStatement($e->getMessage())));
                http_response_code(503);
                echo 'Signature check failed, retry later';
                return;
            }
            if (!$isSignatureValid) {
                $this->refuseCallback('invalid signature');
                return;
            }

            $orderId = (int)$result['orderId'];
            $payId = (string)$result['paymentId'];
            $this->logIfDebug("MIA POS callback signature is valid for order ID: $orderId, payId: $payId. Data: " . $this->logText($this->paymentSummary($result)));

            $orderInfo = $this->model_checkout_order->getOrder($orderId);
            if (!$orderInfo) {
                $this->logError("MIA POS callback refused: order ID $orderId not found, payment ID $payId");
                http_response_code(404);
                echo 'Order not found';
                return;
            }
            if (!$this->isMiaOrder($orderInfo)) {
                list($code, $body) = $this->refuseSignedCallback($orderId, $payId, (string)$result['status'], 'order is not paid with MIA POS', 400, 'Payment does not belong to this order');
                http_response_code($code);
                echo $body;
                return;
            }

            $paymentDetails = $this->getPaymentDetails($orderId);
            $currentPayId = (string)$paymentDetails['paymentId'];
            if ($currentPayId === '') {
                list($code, $body) = $this->refuseSignedCallback($orderId, $payId, (string)$result['status'], 'order has no MIA POS payment', 400, 'Order has no MIA POS payment');
                http_response_code($code);
                echo $body;
                return;
            }

            // A callback for an earlier payment of this order (the buyer started paying again, so the order
            // now holds a newer payment) is handled on its own: a paid earlier QR must still pay the order.
            if (strtolower($payId) !== strtolower($currentPayId)) {
                list($code, $body) = $this->handleEarlierPayment($orderId, $payId, $currentPayId, $result, $sdk);
                http_response_code($code);
                echo $body;
                return;
            }

            // The order read above only routes the callback. Whether the order is paid, closed or waiting, and by
            // which payment it was paid, is decided under the order lock from the order as it is then: another
            // request may be completing it right now.
            $resultStatus = (string)$result['status'];
            $type = 'callback';
            switch ($resultStatus) {
                case $this->p_success:
                    list($code, $body) = $this->confirmAndCompletePayment($orderId, $currentPayId, $sdk, $type);
                    if ($code !== 200) {
                        http_response_code($code);
                        echo $body;
                        return;
                    }
                    break;

                case $this->p_pending:
                case $this->p_created:
                case $this->p_declined:
                case $this->p_failed:
                case $this->p_expired:
                    $target = $this->isFailedStatus($resultStatus) ? 'failed' : 'pending';
                    $outcome = $this->setOrderStatusByPayment($orderId, $target, $payId, $result, $type);
                    if ($outcome === 'busy') {
                        $this->logIfDebug("MIA POS callback: order ID $orderId is being updated by another request, MIA POS will retry", 'error');
                        http_response_code(503);
                        echo 'Order is busy, retry later';
                        return;
                    }
                    if ($outcome === 'not_awaiting') {
                        $this->logIfDebug("MIA POS callback: order ID $orderId does not wait for payment, callback for status $resultStatus ignored");
                    }
                    break;

                default:
                    $this->logError("MIA POS callback refused: unknown payment status for order ID $orderId, payment ID $payId, status " . $this->logText($resultStatus));
                    http_response_code(400);
                    echo 'Unknown payment status';
                    return;
            }

            $this->logIfDebug("MIA POS callback successfully processed for order ID: $orderId, payId: $payId");
            echo 'OK';
        } catch (Throwable $e) {
            // A log that fails too does not stop the answer: MIA POS retries a 500.
            $this->logSafely("MIA POS callback processing error, MIA POS will retry: " . $this->logText($this->stripStatement($e->getMessage())));
            http_response_code(500);
            echo 'Internal server error';
        }
    }

    /**
     * Refuses a callback before its signature is verified. Every such refusal gets the same answer; the
     * reason goes to the log only.
     */
    private function refuseCallback($reason, $alwaysLog = false)
    {
        if ($alwaysLog) {
            $this->logError('MIA POS callback refused: ' . $reason);
        } else {
            $this->logIfDebug('MIA POS callback refused: ' . $reason, 'error');
        }
        http_response_code(400);
        echo 'Invalid callback';
    }

    /**
     * Refuses a callback whose signature is valid, logged even with debug off. For a successful payment, the
     * staff also get a note on the order (503 while another request holds the order, so MIA POS retries).
     *
     * @return array [HTTP code, body]
     */
    private function refuseSignedCallback($orderId, $payId, $status, $reason, $code, $body)
    {
        $this->logError("MIA POS callback refused: $reason, order ID $orderId, payment ID $payId, status " . $this->logText($status));
        if ($status === $this->p_success && !$this->recordUnappliedPayment($orderId, $payId, $reason)) {
            return [503, 'Order is busy, retry later'];
        }
        return [$code, $body];
    }

    public function success()
    {
        $this->processRouteUrl('Success');
    }

    public function fail()
    {
        $this->processRouteUrl('Fail');
    }

    /**
     * The buyer's return to the success or fail URL. The token in the URL is the order's one token
     * (returnToken()), saved with each payment started for the order: the links of the order's earlier payments
     * carry it too, and the return checks the latest payment saved with it, the order's current one unless the
     * terminal or the secret key changed since. A buyer who paid an earlier QR gets the order completed by that
     * payment's callback. The token is checked before anything about the order is read.
     * Only an order paid with MIA POS that still waits for payment is changed, and only by
     * what the MIA POS API answers for the payment of that token: paid when the API shows a successful payment of
     * this shop's terminal for this order, its total and MDL; failed or pending by the order's current payment,
     * on the fail URL only. On the success URL, when that payment is not successful, the newest
     * EARLIER_PAYMENTS_CHECKED earlier payments of the order saved with the same token are asked about, newest
     * first, until an API error: the first successful one completes the order as on a return from it (a buyer
     * with two tabs open paid the other QR). An API error, an answer without a known status or an answer for
     * another order, terminal or amount change nothing. A token that does not match, an API error, a payment
     * that is not successful on the success URL and a successful payment that did not complete the order
     * otherwise than by not matching it show the neutral "being processed" message: a buyer who has paid does
     * not pay again; so does an earlier payment that does not match the order. The other answers show the
     * verification error, a successful payment that does not match the order with a line for the shop whatever
     * the debug setting.
     */
    private function processRouteUrl($type)
    {
        $this->load->model('checkout/order');
        $this->load->language('extension/payment/mia');

        $orderId = isset($this->request->get['orderId']) ? (int)$this->request->get['orderId'] : 0;
        $receivedSalt = isset($this->request->get['salt']) && is_string($this->request->get['salt'])
            ? $this->request->get['salt']
            : '';

        $startedPayments = [];
        if ($orderId && $receivedSalt !== '') {
            try {
                $startedPayments = $this->getStartedPayments($orderId);
            } catch (Throwable $e) {
                // The token cannot be checked, which only a database fault causes: nothing about the order is
                // read, and the buyer, who may have paid, gets the neutral "being processed" message, the answer
                // of a token that does not match. The callback completes the order.
                $this->logSafely("{$type} URL: the token for order ID $orderId could not be checked: " . $this->logText($this->stripStatement($e->getMessage())));
                $this->redirectWithError('checkout/checkout', 'text_payment_processing');
                return;
            }
        }
        // The latest payment saved with the token: the order's current payment while the terminal and the secret
        // key stay the same, as every payment of the order then has the order's one token. The payments started
        // before one of them changed share another token, and the latest of them is matched; a payment that a
        // version before 1.0.2 started with a random token matches only its own link. $isCurrentPayment tells
        // whether the payment matched is the current one.
        $payId = null;
        $sameToken = [];
        foreach ($startedPayments as $payment) {
            if (hash_equals($payment['salt'], $receivedSalt)) {
                $payId = $payment['paymentId'];
                // A payment saved again (a repeated request) counts once, at its latest place.
                unset($sameToken[strtolower($payId)]);
                $sameToken[strtolower($payId)] = $payId;
            }
        }
        if ($payId === null) {
            $this->logIfDebug("{$type} URL: missing or wrong token for order ID $orderId", 'error');
            // One answer for every token that does not match. Not "invalid session, try again": a buyer who paid
            // and returns with a link the order no longer matches would start a second payment.
            $this->redirectWithError('checkout/checkout', 'text_payment_processing');
            return;
        }
        $current = end($startedPayments);
        $isCurrentPayment = strtolower($payId) === strtolower($current['paymentId']);
        // The order's earlier payments saved with the same token, newest first.
        $earlierPayIds = array_reverse(array_slice(array_values($sameToken), 0, -1));

        try {
            $this->processVerifiedReturn($type, $orderId, $payId, $isCurrentPayment, $earlierPayIds);
        } catch (Throwable $e) {
            $this->returnFailed($type, $orderId, $e);
        }
    }

    /**
     * The buyer's return with a token that matches payment $payId of the order, the order's current payment
     * when $isCurrentPayment, and its earlier payments $earlierPayIds, newest first: see processRouteUrl().
     */
    private function processVerifiedReturn($type, $orderId, $payId, $isCurrentPayment, $earlierPayIds)
    {
        $orderInfo = $this->model_checkout_order->getOrder($orderId);
        if (!$orderInfo || !$this->isMiaOrder($orderInfo)) {
            $this->logIfDebug("{$type} URL: order ID $orderId is not paid with MIA POS", 'error');
            $this->redirectWithError('checkout/checkout', 'error_no_order');
            return;
        }

        if (!$this->isAwaitingPayment($orderInfo)) {
            // Usually the callback has completed the order already: show the result, change nothing.
            if ((string)$orderInfo['order_status_id'] === (string)$this->config->get('payment_mia_order_success_status_id')) {
                $this->response->redirect($this->url->link('checkout/success', '', true));
                return;
            }
            $this->logIfDebug("{$type} URL: order ID $orderId does not wait for payment (status {$orderInfo['order_status_id']}), not changed", 'error');
            $this->redirectWithError('checkout/checkout', 'error_payment_verification');
            return;
        }

        $this->logIfDebug("{$type} URL - Mia Payment ID: $payId by orderId: $orderId start check", 'info');
        try {
            if (!$this->miaSdk) {
                throw new Exception('MIA POS SDK is not configured');
            }
            $paymentStatus = $this->miaSdk->getPaymentStatus($payId);
        } catch (Exception $e) {
            $this->logError("{$type} URL: status of payment $payId for order ID $orderId could not be checked, order not changed: " . $this->logText($this->stripStatement($e->getMessage())));
            // Not an error: a buyer who has paid may pay again; the callback, retried by MIA POS, completes the order.
            $this->redirectWithError('checkout/checkout', 'text_payment_processing');
            return;
        }
        $this->logIfDebug("Payment status response: " . $this->logText($this->paymentSummary($paymentStatus)), 'info');

        $status = $this->paymentStatus($paymentStatus);
        $isEarlierPayment = false;
        if ($type === 'Success' && ($this->isInProgressStatus($status) || $this->isFailedStatus($status))
            && $this->paymentIsOfOrder($paymentStatus, $payId, $orderInfo)) {
            // Back from the success page while the payment is not successful: the buyer may have paid an earlier
            // payment of the order with the same link, which then completes the order as below.
            $paid = $this->findPaidEarlierPayment($type, $orderId, $earlierPayIds);
            if ($paid) {
                list($payId, $paymentStatus) = $paid;
                $status = $this->p_success;
                $isEarlierPayment = true;
            }
        }
        if ($status === $this->p_success) {
            $outcome = $this->completeOrderByPayment($orderId, $payId, $paymentStatus, $type);
            if ($outcome === 'paid' || $outcome === 'already_paid') {
                $this->response->redirect($this->url->link('checkout/success', '', true));
                return;
            }
            $paidOtherwise = $outcome === 'paid_by_other' || $outcome === 'paid_unmarked';
            if ($paidOtherwise) {
                // The order was paid meanwhile, by another payment or otherwise: a note for the staff, a neutral
                // message for the buyer.
                $this->recordUnappliedPayment($orderId, $payId, $this->doublePaymentReason($this->getPayingPaymentIds($orderId)));
            }
            if ($outcome === 'busy' || $paidOtherwise) {
                // Not an error for the buyer: the callback is updating the order right now, or has paid it.
                $this->logIfDebug("{$type} URL: order ID $orderId is being updated by another request ($outcome)", 'info');
                $this->redirectWithError('checkout/checkout', 'text_payment_processing');
                return;
            }
            if ($outcome === 'mismatch') {
                // A successful payment for another amount, terminal, order or currency: the callback refuses it too,
                // so the order does not complete by itself. The buyer gets the verification error, or for an earlier
                // payment the neutral message, the answer to the current payment that is not successful; the shop,
                // from the log whatever the debug setting, reconciles the payment by hand.
                $differ = $this->paymentDifferences($paymentStatus, $payId, $orderInfo);
                $this->logError("{$type} URL: payment $payId of order ID $orderId is successful in MIA POS but does not match the order (differing: " . ($differ ? implode(', ', $differ) : 'unknown') . "), order not changed; the shop must check the payment");
                $this->redirectWithError('checkout/checkout', $isEarlierPayment ? 'text_payment_processing' : 'error_payment_verification');
                return;
            }
            $this->logIfDebug("{$type} URL: payment $payId of order ID $orderId not applied ($outcome), order not changed", 'error');
            // The API shows the payment as successful: the buyer has paid. Not an error, also when the status could
            // not be changed (an event handler blocked it, for one), so the buyer does not pay again.
            $this->redirectWithError('checkout/checkout', 'text_payment_processing');
            return;
        }

        if (!$this->isInProgressStatus($status) && !$this->isFailedStatus($status)) {
            $this->logIfDebug("{$type} URL: unknown status of payment $payId for order ID $orderId, order not changed", 'error');
            $this->redirectWithError('checkout/checkout', 'error_payment_verification');
            return;
        }
        if (!$this->paymentIsOfOrder($paymentStatus, $payId, $orderInfo)) {
            $this->logIfDebug("{$type} URL: the API answer for payment $payId is not for order ID $orderId, order not changed", 'error');
            $this->redirectWithError('checkout/checkout', 'error_payment_verification');
            return;
        }
        if ($type === 'Success') {
            // Back from the success page, but neither the payment nor an earlier one asked about is successful:
            // another payment of the order may have paid it, or the payment is not confirmed yet. The order is left
            // to the callback, and the buyer, who may have paid, gets the neutral message.
            $this->logIfDebug("{$type} URL: payment $payId of order ID $orderId is $status, order not changed, left to the callback", 'info');
            $this->redirectWithError('checkout/checkout', 'text_payment_processing');
            return;
        }
        if (!$isCurrentPayment) {
            // An earlier payment of the order that did not succeed: the order waits for its newer payment.
            $this->logIfDebug("{$type} URL: earlier payment $payId of order ID $orderId is $status; order not changed", 'info');
            $this->response->redirect($this->url->link('checkout/checkout', '', true));
            return;
        }

        if ($this->isFailedStatus($status)) {
            $this->setOrderStatusByPayment($orderId, 'failed', $payId, $paymentStatus, $type);
            $this->redirectWithError('checkout/failure', 'error_payment_failed');
            return;
        }
        $this->setOrderStatusByPayment($orderId, 'pending', $payId, $paymentStatus, $type);
        $this->response->redirect($this->url->link('checkout/checkout', '', true));
    }

    /**
     * The newest of the earlier payments $payIds (newest first) that the MIA POS API shows as successful, of the
     * first EARLIER_PAYMENTS_CHECKED: [payment id, API answer], or null. An API error ends the search: the API is
     * likely down, every further call would add to the buyer's wait, and the callback completes the order.
     *
     * @return array|null
     */
    private function findPaidEarlierPayment($type, $orderId, $payIds)
    {
        foreach (array_slice($payIds, 0, self::EARLIER_PAYMENTS_CHECKED) as $payId) {
            try {
                $payment = $this->miaSdk->getPaymentStatus($payId);
            } catch (Exception $e) {
                $this->logError("{$type} URL: status of earlier payment $payId for order ID $orderId could not be checked, order not changed: " . $this->logText($this->stripStatement($e->getMessage())));
                return null;
            }
            $this->logIfDebug("Earlier payment status response: " . $this->logText($this->paymentSummary($payment)), 'info');
            if ($this->paymentStatus($payment) === $this->p_success) {
                return [$payId, $payment];
            }
        }
        return null;
    }

    /**
     * The buyer's return, with a valid token, stopped on an error: of the database (its text holds the SQL
     * query), of a mail or of an extension. The detail goes to the log only, and the order is read again: paid,
     * the buyer sees the success page; otherwise, or when the order cannot be read, the neutral "being
     * processed" message, on the checkout page like the answer of a token that does not match. Not an error: a
     * buyer who has paid and reads "payment verification failed" may pay again, while the callback, retried by
     * MIA POS, completes the order once the database is back.
     */
    private function returnFailed($type, $orderId, $e)
    {
        $this->logSafely("{$type} URL: the return for order ID $orderId failed, order left to the callback: " . $this->logText($this->stripStatement($e->getMessage())));
        $isPaid = false;
        try {
            $orderInfo = $this->model_checkout_order->getOrder($orderId);
            $isPaid = $orderInfo && $this->isPaidStatus($orderInfo);
        } catch (Throwable $readError) {
            $this->logSafely("{$type} URL: order ID $orderId could not be read again: " . $this->logText($this->stripStatement($readError->getMessage())));
        }
        if ($isPaid) {
            $this->response->redirect($this->url->link('checkout/success', '', true));
            return;
        }
        $this->redirectWithError('checkout/checkout', 'text_payment_processing');
    }

    /** Sends the buyer to the page with a message in the error box of the page. */
    private function redirectWithError($route, $messageKey)
    {
        $this->session->data['error'] = $this->language->get($messageKey);
        $this->response->redirect($this->url->link($route, '', true));
    }


    /**
     * Marks the order paid. The status changes with the order history entry that records the payment as the one
     * that paid the order (a note the customer does not see), so the order is never paid without naming its
     * payment, also when an error (a mail that cannot be sent, for one) stops the request after the status
     * change. The customer is then notified with a plain text.
     *
     * @return bool True when the order took the success status.
     */
    private function processPaymentSuccess($orderId, $payId, $payment, $source)
    {
        $state = $payment['status'];

        $this->logIfDebug("Payment succeeded for Order ID: $orderId, Payment ID: $payId, status: $state, source: $source", 'info');

        $orderStatusId = (string)$this->config->get('payment_mia_order_success_status_id');

        $this->model_checkout_order->addOrderHistory(
            $orderId,
            $orderStatusId,
            $this->paymentNote('Success', $payment, $source),
            false
        );
        $orderInfo = $this->model_checkout_order->getOrder($orderId);
        if (!$orderInfo || (string)$orderInfo['order_status_id'] !== $orderStatusId) {
            return false;
        }
        $this->model_checkout_order->addOrderHistory(
            $orderId,
            $orderStatusId,
            $this->language->get('text_history_paid'),
            true
        );

        $this->logIfDebug("Order updated to success status: $orderStatusId, Order ID: $orderId", 'info');
        return true;
    }

    private function processPaymentFailure($orderId, $payId, $payment, $source)
    {
        $state = $payment['status'];

        $this->logIfDebug("Payment failed for Order ID: $orderId, Payment ID: $payId, status: $state, source: $source", 'error');

        $orderStatusId = $this->config->get('payment_mia_order_fail_status_id');

        // The customer is notified with a plain text; the payment details stay in a note for the staff.
        $this->model_checkout_order->addOrderHistory(
            $orderId,
            $orderStatusId,
            $this->language->get('text_history_not_paid'),
            true
        );
        $this->model_checkout_order->addOrderHistory(
            $orderId,
            $orderStatusId,
            $this->paymentNote('Fail', $payment, $source),
            false
        );

        $this->logIfDebug("Order updated to fail status: $orderStatusId, Order ID: $orderId", 'info');
    }

    private function processPaymentPending($orderId, $payId, $payment, $source)
    {
        $state = $payment['status'];

        $this->logIfDebug("Payment pending for Order ID: $orderId, Payment ID: $payId, status: $state, source: $source", 'info');

        $orderNote = sprintf($this->language->get('text_payment_pending'), $payId, $state);

        $orderStatusId = $this->config->get('payment_mia_order_pending_status_id');
        $this->model_checkout_order->addOrderHistory(
            $orderId,
            $orderStatusId,
            $orderNote,
            false
        );

        $this->logIfDebug("Order updated to pending status: $orderStatusId, Order ID: $orderId", 'info');
    }

    /**
     * A SUCCESS callback for the order's current payment. The status comes from the MIA POS API, asked
     * under this shop's credentials (it finds only this merchant's payments), not from the callback.
     *
     * @return array [HTTP code, body]: 200 when the order was completed or no longer waits for payment, and
     *               when the API shows the payment as failed or not matching the order (order unchanged);
     *               503 when the API cannot be reached or does not show the payment as finished yet, or the
     *               order is busy (MIA POS retries); 500 when the order could not be updated.
     */
    private function confirmAndCompletePayment($orderId, $payId, $sdk, $source)
    {
        try {
            $payment = $sdk->getPaymentStatus($payId);
        } catch (Exception $e) {
            $this->logError("MIA POS callback: status of payment $payId for order ID $orderId could not be checked, MIA POS will retry: " . $this->logText($this->stripStatement($e->getMessage())));
            return [503, 'Payment status check failed, retry later'];
        }

        $status = $this->paymentStatus($payment);
        if ($status !== $this->p_success && !$this->isFailedStatus($status)) {
            $this->logError("MIA POS callback: payment $payId for order ID $orderId is not finished in MIA POS yet (status '" . $this->logText($status) . "'), MIA POS will retry");
            return [503, 'Payment not confirmed yet, retry later'];
        }
        if ($status !== $this->p_success) {
            $this->logError("MIA POS callback refused: MIA POS shows payment $payId of order ID $orderId as $status, order not changed");
            return [200, 'OK'];
        }

        return $this->completionResponse($this->completeOrderByPayment($orderId, $payId, $payment, $source), $orderId, $payId, $payment);
    }

    /**
     * Callback for a payment of the order other than the current one. The signature is verified and the
     * terminal is this shop's. A payment this shop did not start for the order is 400 and changes nothing.
     * Otherwise:
     *  - not SUCCESS (expired, declined...): 200, nothing changes;
     *  - SUCCESS: confirmed with the MIA POS API like the current payment. Confirmed and the order still
     *    waits for payment: the earlier payment pays the order (the buyer paid the earlier QR). Confirmed
     *    and the order is paid by another payment or closed: an order history note for the merchant to
     *    check, 200 (503 while another request holds the order); no note when this payment paid the order.
     *    Shown as failed or not matching the order: 200, order unchanged. API not answering or not showing
     *    the payment as finished yet: 503.
     *
     * @return array [HTTP code, body]
     */
    private function handleEarlierPayment($orderId, $payId, $currentPayId, $result, $sdk)
    {
        $status = (string)$result['status'];
        $this->logIfDebug("MIA POS callback for earlier payment $payId (status $status) of order ID $orderId; current payment is $currentPayId");

        $startedPayIds = $this->getStartedPaymentIds($orderId);
        $index = array_search(strtolower($payId), array_map('strtolower', $startedPayIds), true);
        if ($index === false) {
            return $this->refuseSignedCallback($orderId, $payId, $status, 'payment not started for this order', 400, 'Payment does not belong to this order');
        }
        // From here on the id saved in the order history is used, not the one from the callback.
        $payId = $startedPayIds[$index];

        if ($status !== $this->p_success) {
            $this->logIfDebug("MIA POS callback for earlier payment $payId (status $status) of order ID $orderId ignored");
            return [200, 'OK'];
        }

        try {
            $payment = $sdk->getPaymentStatus($payId);
        } catch (Exception $e) {
            $this->logError("MIA POS callback: status of earlier payment $payId for order ID $orderId could not be checked, MIA POS will retry: " . $this->logText($this->stripStatement($e->getMessage())));
            return [503, 'Payment status check failed, retry later'];
        }

        $apiStatus = $this->paymentStatus($payment);
        if ($apiStatus !== $this->p_success && !$this->isFailedStatus($apiStatus)) {
            $this->logError("MIA POS callback: earlier payment $payId for order ID $orderId is not finished in MIA POS yet (status '" . $this->logText($apiStatus) . "'), MIA POS will retry");
            return [503, 'Payment not confirmed yet, retry later'];
        }
        if ($apiStatus !== $this->p_success) {
            $this->logError("MIA POS callback refused: MIA POS shows earlier payment $payId of order ID $orderId as $apiStatus, order not changed");
            return [200, 'OK'];
        }

        return $this->completionResponse($this->completeOrderByPayment($orderId, $payId, $payment, 'callback, earlier payment'), $orderId, $payId, $payment);
    }

    /**
     * The callback answer for an outcome of completeOrderByPayment().
     *
     * @return array [HTTP code, body]
     */
    private function completionResponse($outcome, $orderId, $payId, $payment)
    {
        switch ($outcome) {
            case 'paid':
            case 'already_paid':
                return [200, 'OK'];
            case 'paid_by_other':
            case 'paid_unmarked':
                return $this->unappliedResponse($this->recordUnappliedPayment($orderId, $payId, $this->doublePaymentReason($this->getPayingPaymentIds($orderId))));
            case 'not_awaiting':
                return $this->unappliedResponse($this->recordUnappliedPayment($orderId, $payId, 'order does not wait for payment'));
            case 'mismatch':
                $this->logError("MIA POS callback: payment $payId is not confirmed by MIA POS as a successful payment of order ID $orderId (terminal, order, amount or currency differ), order not changed. API answer: " . $this->logText($this->paymentSummary($payment)));
                if ($this->paymentStatus($payment) === $this->p_success) {
                    return $this->unappliedResponse($this->recordUnappliedPayment($orderId, $payId, 'terminal, order, amount or currency differ'));
                }
                return [200, 'OK'];
            case 'busy':
                $this->logIfDebug("MIA POS callback: order ID $orderId is being updated by another request, MIA POS will retry", 'error');
                return [503, 'Order is busy, retry later'];
            default:
                return [500, 'Order could not be updated'];
        }
    }

    /**
     * Marks the order paid by a payment as the MIA POS API returned it. The order is read again under a lock
     * on the order, so two requests (two callbacks, or a callback and the buyer's return) cannot complete it
     * twice, and every decision about a paid order is taken from that read.
     *
     * @return string 'paid' when this request completed the order; 'mismatch' when the API answer is not a
     *                successful payment of this shop's terminal for this order, its total and MDL; for an
     *                order that is paid (isPaidStatus()): 'already_paid' when this payment paid it,
     *                'paid_by_other' when another payment did and 'paid_unmarked' when no payment is recorded
     *                as paying it (paid by hand, by another method or before this version); 'not_awaiting'
     *                when the order is otherwise closed; 'busy' when the lock was not obtained;
     *                'update_failed'. Only 'paid' changes the order.
     */
    private function completeOrderByPayment($orderId, $payId, $payment, $source)
    {
        if (!$this->lockOrder($orderId)) {
            return 'busy';
        }
        try {
            $orderInfo = $this->model_checkout_order->getOrder($orderId);
            if (!$orderInfo) {
                return 'not_awaiting';
            }
            if (!$this->paymentMatchesOrder($payment, $payId, $orderInfo)) {
                return 'mismatch';
            }
            if ($this->isPaidStatus($orderInfo)) {
                $payingIds = $this->getPayingPaymentIds($orderId);
                if (!$payingIds) {
                    return 'paid_unmarked';
                }
                return $this->isLastPayingPayment($payingIds, $payId) ? 'already_paid' : 'paid_by_other';
            }
            if (!$this->isAwaitingPayment($orderInfo)) {
                return 'not_awaiting';
            }
            return $this->completeOrder($orderId, $payId, $payment, $source) ? 'paid' : 'update_failed';
        } finally {
            $this->unlockOrder($orderId);
        }
    }

    /**
     * Sets the order to the failed or the pending status under the order lock, only while it waits for
     * payment. An order already in that status is left alone: a repeated callback or a reloaded fail page adds
     * no second history entry and sends the customer no second mail.
     *
     * @param string $target 'failed' or 'pending'.
     * @return string 'done', 'unchanged', 'not_awaiting' or 'busy' (the lock was not obtained).
     */
    private function setOrderStatusByPayment($orderId, $target, $payId, $payment, $source)
    {
        if (!$this->lockOrder($orderId)) {
            return 'busy';
        }
        try {
            $orderInfo = $this->model_checkout_order->getOrder($orderId);
            if (!$orderInfo || !$this->isAwaitingPayment($orderInfo)) {
                return 'not_awaiting';
            }
            $targetStatusId = $this->config->get($target === 'failed' ? 'payment_mia_order_fail_status_id' : 'payment_mia_order_pending_status_id');
            if ((string)$orderInfo['order_status_id'] === (string)$targetStatusId) {
                return 'unchanged';
            }
            if ($target === 'failed') {
                $this->processPaymentFailure($orderId, $payId, $payment, $source);
            } else {
                $this->processPaymentPending($orderId, $payId, $payment, $source);
            }
            return 'done';
        } finally {
            $this->unlockOrder($orderId);
        }
    }

    /**
     * Marks the order paid and checks that it took the success status.
     *
     * @return bool
     */
    private function completeOrder($orderId, $payId, $payment, $source)
    {
        if (!$this->processPaymentSuccess($orderId, $payId, $payment, $source)) {
            $this->logError("MIA POS: order ID $orderId could not be completed by payment $payId");
            return false;
        }
        return true;
    }

    /**
     * The amount to pay for the order in MDL with two decimals (the total is kept in the shop's default currency,
     * so it is converted with the rate saved in the order), or null when the order is not in MDL, has no usable rate
     * or MDL is not in the store's currency list.
     * The payment request and the check of the payment both take the amount from here.
     */
    private function orderAmountMdl($orderInfo)
    {
        if (!isset($orderInfo['currency_code'], $orderInfo['currency_value'], $orderInfo['total'])
            || $orderInfo['currency_code'] !== 'MDL'
            || !$this->currency->has('MDL')
            || !is_numeric($orderInfo['currency_value'])
            || (float)$orderInfo['currency_value'] <= 0
            || !is_numeric($orderInfo['total'])) {
            return null;
        }
        return number_format((float)$this->currency->format($orderInfo['total'], 'MDL', (float)$orderInfo['currency_value'], false), 2, '.', '');
    }

    /**
     * The MIA POS API answer shows a successful payment of this shop's terminal for the order, to the cent
     * of its amount in MDL (the only currency the payment is created in).
     */
    private function paymentMatchesOrder($payment, $payId, $orderInfo)
    {
        return $this->paymentIsOfOrder($payment, $payId, $orderInfo)
            && isset($payment['amount'], $payment['currency'])
            && $payment['status'] === $this->p_success
            && is_numeric($payment['amount'])
            && $this->amountMatchesOrder($payment['amount'], $orderInfo)
            && strtoupper((string)$payment['currency']) === 'MDL';
    }

    /** The paid amount equals the order's amount in MDL to the cent; an order without one matches nothing. */
    private function amountMatchesOrder($amount, $orderInfo)
    {
        $expected = $this->orderAmountMdl($orderInfo);
        return $expected !== null && number_format((float)$amount, 2, '.', '') === $expected;
    }

    /**
     * The fields of a MIA POS API answer that paymentMatchesOrder() finds different from the order (a missing
     * field is different): names only, no values.
     *
     * @return string[] Of paymentId, orderId, terminalId, amount and currency.
     */
    private function paymentDifferences($payment, $payId, $orderInfo)
    {
        $payment = is_array($payment) ? $payment : [];
        $differ = [];
        if (!isset($payment['paymentId']) || strtolower((string)$payment['paymentId']) !== strtolower((string)$payId)) {
            $differ[] = 'paymentId';
        }
        if (!isset($payment['orderId']) || (string)$payment['orderId'] !== (string)$orderInfo['order_id']) {
            $differ[] = 'orderId';
        }
        if (!isset($payment['terminalId']) || (string)$payment['terminalId'] !== (string)$this->config->get('payment_mia_terminal_id')) {
            $differ[] = 'terminalId';
        }
        if (!isset($payment['amount']) || !is_numeric($payment['amount']) || !$this->amountMatchesOrder($payment['amount'], $orderInfo)) {
            $differ[] = 'amount';
        }
        if (!isset($payment['currency']) || strtoupper((string)$payment['currency']) !== 'MDL') {
            $differ[] = 'currency';
        }
        return $differ;
    }

    /** The MIA POS API answer shows the payment as a payment of this shop's terminal for the order. */
    private function paymentIsOfOrder($payment, $payId, $orderInfo)
    {
        return is_array($payment)
            && isset($payment['paymentId'], $payment['status'], $payment['terminalId'], $payment['orderId'])
            && strtolower((string)$payment['paymentId']) === strtolower((string)$payId)
            && (string)$payment['terminalId'] === (string)$this->config->get('payment_mia_terminal_id')
            && (string)$payment['orderId'] === (string)$orderInfo['order_id'];
    }

    /** The status in a MIA POS API answer, or '' when there is none. */
    private function paymentStatus($payment)
    {
        return is_array($payment) && isset($payment['status']) && is_string($payment['status']) ? $payment['status'] : '';
    }

    /** The payment is not finished yet: the buyer may still pay. */
    private function isInProgressStatus($status)
    {
        return in_array($status, [$this->p_created, $this->p_pending], true);
    }

    /** The payment ended without success. */
    private function isFailedStatus($status)
    {
        return in_array($status, [$this->p_declined, $this->p_failed, $this->p_expired], true);
    }

    /** The order was placed with this payment method. */
    private function isMiaOrder($orderInfo)
    {
        return isset($orderInfo['payment_code']) && $orderInfo['payment_code'] === 'mia';
    }

    /** The order still waits for a MIA POS payment: its status is the pending or the failed one. */
    private function isAwaitingPayment($orderInfo)
    {
        return in_array((string)$orderInfo['order_status_id'], [
            (string)$this->config->get('payment_mia_order_pending_status_id'),
            (string)$this->config->get('payment_mia_order_fail_status_id')
        ], true);
    }

    /**
     * The order is paid: the success status of this module, or a processing or complete status of the shop
     * other than the statuses in which the order waits for a MIA POS payment (OpenCart counts Pending as a
     * processing status by default).
     */
    private function isPaidStatus($orderInfo)
    {
        if ($this->isAwaitingPayment($orderInfo)) {
            return false;
        }
        $paidStatuses = array_merge(
            [$this->config->get('payment_mia_order_success_status_id')],
            (array)$this->config->get('config_processing_status'),
            (array)$this->config->get('config_complete_status')
        );
        return in_array((string)$orderInfo['order_status_id'], array_map('strval', $paidStatuses), true);
    }

    /**
     * A new MIA POS payment may be started for the order: it is new (no status yet) or still waits for
     * payment. Any other status (paid, shipped, cancelled and so on) is refused.
     */
    private function isPayable($orderInfo)
    {
        return (int)$orderInfo['order_status_id'] === 0 || $this->isAwaitingPayment($orderInfo);
    }

    /**
     * A successful payment that MIA POS confirmed but that was not applied to the order: a note in the order
     * history that the customer does not see (added once) and an error in the log, written even with debug
     * off, once with the note. The order status is not changed. The note is added under the order lock with
     * the order read again, so it never writes back a status another request has just changed, and parallel
     * callbacks add it once. It is added even if the order has become paid meanwhile: a note too many is safer
     * than a double payment nobody sees.
     *
     * @return bool False when the order lock was not obtained: the note is not added yet, MIA POS should retry.
     */
    private function recordUnappliedPayment($orderId, $payId, $reason)
    {
        $note = sprintf('MIA POS: payment %s received but not applied (%s) - check manually', $this->noteValue($payId), $reason);
        if (!$this->lockOrder($orderId)) {
            $this->logError("order $orderId: $note (order busy, note not added yet, MIA POS will retry)");
            return false;
        }
        try {
            $orderInfo = $this->model_checkout_order->getOrder($orderId);
            if ($orderInfo) {
                $query = $this->db->query("SELECT COUNT(*) AS total FROM " . DB_PREFIX . "order_history WHERE order_id = '" . (int)$orderId . "' AND comment = '" . $this->db->escape($note) . "'");
                if (empty($query->row['total'])) {
                    $this->model_checkout_order->addOrderHistory($orderId, $orderInfo['order_status_id'], $note, false);
                    $this->logError("order $orderId: $note");
                }
            }
        } finally {
            $this->unlockOrder($orderId);
        }
        return true;
    }

    /** The reason of a double payment note: the payment that paid the order, when one is recorded. */
    private function doublePaymentReason(array $payingIds)
    {
        return $payingIds
            ? 'order already paid by payment ' . $this->noteValue(end($payingIds)) . ', possible double payment'
            : 'order already marked paid, no MIA POS payment recorded as paying it, possible double payment';
    }

    /**
     * The payment is the last one recorded as paying the order, letter case aside: the one that paid it. An
     * earlier record can be left by a completion whose status change did not hold: a payment recorded only
     * there did not pay the order.
     */
    private function isLastPayingPayment(array $ids, $payId)
    {
        return $ids && strtolower((string)end($ids)) === strtolower((string)$payId);
    }

    /**
     * Ids of the MIA POS payments that completed the order, oldest first, read from the history entries the
     * module writes when a payment completes the order: a note for the staff in the current form, and the
     * entry sent to the customer in the form of versions before 1.0.1. Only entries with the exact start and
     * the customer notification flag the module writes them with count. Empty when no MIA POS payment
     * completed it (paid by other means).
     *
     * @return string[]
     */
    private function getPayingPaymentIds($orderId)
    {
        $query = $this->db->query("SELECT comment FROM " . DB_PREFIX . "order_history WHERE order_id = '" . (int)$orderId . "' AND ((comment LIKE 'MIA POS Success, source %' AND notify = '0') OR (comment LIKE 'Source %Success mia_payment_info: %' AND notify = '1')) ORDER BY order_history_id ASC");
        $ids = [];
        foreach ($query->rows as $row) {
            $id = $this->paidPaymentIdOfNote((string)$row['comment']);
            if ($id !== null) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /** The payment id in a history entry written when a payment completed the order, or null. */
    private function paidPaymentIdOfNote($comment)
    {
        if (preg_match('/^MIA POS Success, source [^:]*: paymentId ([A-Za-z0-9._+-]+)(,|$)/', $comment, $matches)) {
            return $matches[1];
        }
        $marker = ', Success mia_payment_info: ';
        $position = strpos($comment, $marker);
        if (strpos($comment, 'Source ') === 0 && $position !== false) {
            $data = json_decode(substr($comment, $position + strlen($marker)), true);
            if (is_array($data) && isset($data['paymentId']) && is_string($data['paymentId']) && $data['paymentId'] !== '') {
                return $data['paymentId'];
            }
        }
        return null;
    }

    /** The callback answer after recordUnappliedPayment(): 200, or 503 when the note could not be added yet. */
    private function unappliedResponse($recorded)
    {
        return $recorded ? [200, 'OK'] : [503, 'Order is busy, retry later'];
    }

    /** Payment details for a history note the customer does not see; no raw API answer. */
    private function paymentNote($outcome, $payment, $source)
    {
        $fields = ['paymentId', 'status', 'amount', 'currency', 'terminalId', 'paymentType', 'paymentDate', 'swiftMessageId', 'swiftPayerBank'];
        $parts = [];
        foreach ($fields as $field) {
            if (isset($payment[$field]) && is_scalar($payment[$field])) {
                $parts[] = $field . ' ' . $this->noteValue($payment[$field]);
            }
        }
        return sprintf('MIA POS %s, source %s: %s', $outcome, $source, implode(', ', $parts));
    }

    /** A value from MIA POS as it may go into an order note: letters, digits and a few signs, at most 64. */
    private function noteValue($value)
    {
        return substr(preg_replace('/[^A-Za-z0-9 ._:+-]/', '', (string)$value), 0, 64);
    }

    /**
     * Verifies the callback signature with the MIA POS public key kept in the shop's cache. The key is
     * fetched when there is none or it is older than PUBLIC_KEY_TTL, and once more when the signature does not
     * match a key older than PUBLIC_KEY_MIN_AGE (MIA POS may have changed the key). The shop's cache may drop
     * the key sooner (OpenCart 3 keeps cache entries for an hour by default); it is then fetched again. After a
     * failed fetch, the key is not fetched again for PUBLIC_KEY_RETRY_SECONDS.
     *
     * @throws Exception When the key cannot be fetched or parsed, or a fetch failed a moment ago.
     */
    private function verifySignature($sdk, $resultStr, $signature)
    {
        $cacheKey = 'mia_pos_public_key.' . md5((string)$this->config->get('payment_mia_base_url'));
        $now = time();
        $cached = $this->cache->get($cacheKey);
        if (is_array($cached) && isset($cached['key'], $cached['fetched_at']) && is_string($cached['key'])
            && $now - (int)$cached['fetched_at'] < self::PUBLIC_KEY_TTL
        ) {
            try {
                $verified = $sdk->verifySignatureWithKey($resultStr, $signature, $cached['key']);
            } catch (Exception $e) {
                $verified = false;
            }
            if ($verified) {
                return true;
            }
            if ($now - (int)$cached['fetched_at'] < self::PUBLIC_KEY_MIN_AGE) {
                return false;
            }
        }

        // Its own name: OpenCart's file cache finds an entry by its name followed by a dot, so a name that
        // starts with the key's name and a dot would be taken for the key.
        $failedKey = 'mia_pos_public_key_failed.' . md5((string)$this->config->get('payment_mia_base_url'));
        $failedAt = $this->cache->get($failedKey);
        if (is_numeric($failedAt) && $now - (int)$failedAt < self::PUBLIC_KEY_RETRY_SECONDS) {
            throw new Exception('the MIA POS public key could not be fetched a moment ago, not fetched again yet');
        }
        try {
            $publicKey = $sdk->getPublicKey();
            // Throws when the key cannot be parsed, so a broken key is never kept.
            $verified = $sdk->verifySignatureWithKey($resultStr, $signature, $publicKey);
        } catch (Exception $e) {
            $this->cache->set($failedKey, $now);
            throw $e;
        }
        $this->cache->set($cacheKey, ['key' => $publicKey, 'fetched_at' => $now]);
        return $verified;
    }

    /**
     * Every MIA POS payment this shop started for the order, oldest first, as written to the order history
     * by pay(). Only a whole comment in that exact form, in an entry not sent to the customer (as pay() writes
     * it), counts, so text quoted inside another comment (an error message, for one) or a customer-visible
     * entry another extension writes is never taken for a payment.
     *
     * @return array[] [['paymentId' => string, 'salt' => string], ...]
     */
    private function getStartedPayments($orderId)
    {
        $query = $this->db->query("SELECT comment FROM " . DB_PREFIX . "order_history WHERE order_id = '" . (int)$orderId . "' AND comment LIKE 'mia_payment_id: %' AND notify = '0' ORDER BY order_history_id ASC");
        $payments = [];
        foreach ($query->rows as $row) {
            if (preg_match('/^mia_payment_id: (\S+), redirect_salt: (\S+)$/', $row['comment'], $matches)) {
                $payments[] = ['paymentId' => $matches[1], 'salt' => $matches[2]];
            }
        }
        return $payments;
    }

    /** @return string[] Ids of the payments started for the order, oldest first. */
    private function getStartedPaymentIds($orderId)
    {
        return array_values(array_unique(array_column($this->getStartedPayments($orderId), 'paymentId')));
    }

    /** The latest payment started for the order is the current one. */
    private function getPaymentDetails($orderId)
    {
        $payments = $this->getStartedPayments($orderId);
        return $payments ? end($payments) : ['paymentId' => null, 'salt' => null];
    }

    /** Takes the database lock of the order, waiting for another request that holds it. */
    private function lockOrder($orderId)
    {
        $query = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($this->lockName($orderId)) . "', " . (int)self::ORDER_LOCK_SECONDS . ") AS locked");
        return isset($query->row['locked']) && (int)$query->row['locked'] === 1;
    }

    private function unlockOrder($orderId)
    {
        $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($this->lockName($orderId)) . "') AS released");
    }

    /**
     * The name of the order lock. GET_LOCK names are shared by the whole MySQL server, so the database name and
     * the table prefix keep shops on one server apart. At most 64 characters, the MySQL limit.
     */
    private function lockName($orderId)
    {
        $shop = substr(sha1((defined('DB_DATABASE') ? DB_DATABASE : '') . '|' . DB_PREFIX), 0, 16);
        return 'mia_pos_' . $shop . '_' . (int)$orderId;
    }

    /** A received text as it may go to the log: control characters replaced, cut to a bounded length. */
    private function logText($text)
    {
        $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)$text);
        return strlen($text) > self::LOG_MAX_LENGTH ? substr($text, 0, self::LOG_MAX_LENGTH) . '...' : $text;
    }

    /**
     * What a log keeps of a payment as MIA POS sends it (an API answer or a callback): the identifiers and the
     * fields compared with the order, as JSON. Any data of the payer stays out.
     */
    private function paymentSummary($payment)
    {
        $summary = [];
        foreach (['paymentId', 'orderId', 'status', 'amount', 'currency', 'terminalId'] as $field) {
            if (is_array($payment) && array_key_exists($field, $payment)) {
                $summary[$field] = $payment[$field];
            }
        }
        return json_encode($summary);
    }

    /**
     * A text with the return token of an order replaced by "[token]" before it is logged: an API error can
     * echo the success and fail URLs, which carry the token.
     */
    private function hideToken($text, $token)
    {
        return $token === '' ? (string)$text : str_ireplace($token, '[token]', (string)$text);
    }

    /**
     * Builds the string MIA POS signs: the values of the result fields sorted by name, joined with ';'.
     * Field names and the separator are not signed, so only the fields MIA POS signs are accepted and no
     * value may contain ';'. The fields every result carries must be present and not empty.
     *
     * @throws InvalidArgumentException For a field MIA POS does not sign, a value that cannot be signed or a
     *                                  missing required field.
     */
    private function formSignStringByResult($result_data)
    {
        $signedFields = [
            'amount', 'currency', 'orderId', 'paymentDate', 'paymentId',
            'paymentType', 'status', 'swiftMessageId', 'swiftPayerBank', 'terminalId'
        ];

        $invalidFields = [];
        foreach ($result_data as $key => $value) {
            $signable = $value === null
                || ((is_string($value) || is_int($value) || is_float($value))
                    && ($key !== 'amount' || is_numeric($value))
                    && strpos((string)$value, ';') === false);
            if (!in_array((string)$key, $signedFields, true) || !$signable) {
                $invalidFields[] = (string)$key;
            }
        }
        if (!empty($invalidFields)) {
            throw new InvalidArgumentException('Result fields not signed by MIA POS or not signable: ' . implode(', ', $invalidFields));
        }
        foreach (['terminalId', 'orderId', 'paymentId', 'status', 'amount', 'currency'] as $requiredField) {
            if (!isset($result_data[$requiredField]) || (string)$result_data[$requiredField] === '') {
                throw new InvalidArgumentException('Required result field missing or empty: ' . $requiredField);
            }
        }

        // A null field is left out, as MIA POS does when it signs.
        $result_data = array_filter($result_data, function ($value) {
            return $value !== null;
        });
        ksort($result_data);

        $result_str = implode(
            ';',
            array_map(function ($key, $value) {
                if ($key === 'amount') {
                    return number_format((float)$value, 2, '.', '');
                }
                return (string)$value;
            }, array_keys($result_data), $result_data)
        );

        return $result_str;
    }

    /**
     * Logs an error even with debug off. The message can hold values from a callback (a payment id, for one):
     * control characters are replaced, so each entry stays on one line. The SQL statement of a
     * database error is left out (cutStatement()).
     */
    private function logError($message)
    {
        $this->log->write('mia error: ' . $this->logLine($this->cutStatement($message)));
    }

    /**
     * Logs a message in a catch block that must still answer: always (logError()), or as an error with debug
     * logging on only. When the log fails as well (its file cannot be written, for one), the failure and the
     * message go to the PHP error log, without the SQL statement of a database error, and the failure does not
     * escape.
     */
    private function logSafely($message, $always = true)
    {
        try {
            if ($always) {
                $this->logError($message);
            } else {
                $this->logIfDebug($message, 'error');
            }
        } catch (Throwable $e) {
            error_log('mia error: a log entry could not be written: ' . $this->logText($this->stripStatement($e->getMessage())) . '; entry: ' . $this->logLine($this->cutStatement($message)));
        }
    }

    /**
     * A whole log line without the SQL statement of a database error, which can hold the buyer's data and the
     * return token: OpenCart's database errors carry the statement after the line break that follows "Error
     * No", and the line is cut there. Only this cut: the line's own text may hold words such as "update", at
     * which stripStatement() cuts exception texts where they are logged.
     */
    private function cutStatement($text)
    {
        $text = (string)$text;
        $errorNo = strpos($text, 'Error No:');
        $pos = $errorNo === false ? false : stripos($text, '<br', $errorNo);
        if ($pos !== false) {
            $text = substr($text, 0, $pos);
        }
        $text = str_ireplace(['<br />', '<br/>', '<br>'], ' ', $text);
        return $pos !== false ? rtrim($text) . ' (SQL statement not logged)' : $text;
    }

    /**
     * An exception text as it may go to the log: without the SQL statement of a database error, cut after
     * "Error No" (cutStatement()) and then at its first SQL keyword, for errors in another form and for the
     * part of a syntax error that quotes the statement; and without e-mail addresses, as a mail error names
     * the buyer's.
     */
    private function stripStatement($text)
    {
        $text = $this->cutStatement($text);
        if (preg_match('/\b(?:INSERT|UPDATE|SELECT|DELETE|REPLACE)\b/i', $text, $match, PREG_OFFSET_CAPTURE)) {
            $text = rtrim(substr($text, 0, $match[0][1])) . ' (SQL statement not logged)';
        }
        return preg_replace('/[^\s<>\'"]+@[^\s<>\'"]+/', '[e-mail]', $text);
    }

    /** A log message on one line: control characters replaced. */
    private function logLine($message)
    {
        return preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)$message);
    }

    /**
     * Logs messages if debug mode is enabled
     *
     * @param string $message Message to log
     * @param string $type Type of message (info, error, debug)
     */
    private function logIfDebug($message, $type = 'info')
    {
        if ($this->config->get('payment_mia_debug')) {
            $this->log->write("mia $type: " . $this->logLine($message));
        }
    }
}
