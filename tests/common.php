<?php
// Scenarios and helpers of the MIA POS plugin tests, the same file in the CS-Cart and the OpenCart module.
// PHP 7.2 or newer. Synthetic keys and data only: the RSA keys are generated for each run (run.sh) in the
// directory H_KEYS_DIR names, and nothing reaches a network.

define('H_T_VIC', 'TVIC0001');
define('H_T_ATT', 'TATT0002');
// The merchant secret key of the harness shop's payment settings.
define('H_SECRET', 's1');
define('H_P_VIC', '11111111-1111-4111-8111-111111111111');
define('H_P_ATT', '22222222-2222-4222-8222-222222222222');
define('H_P_OLD', '33333333-3333-4333-8333-333333333333');
define('H_P_UNK', '44444444-4444-4444-8444-444444444444');
define('H_P_NEW', '55555555-5555-4555-8555-555555555555');
// A transaction id the buyer posted with the order: no MIA POS payment has it.
define('H_P_PLANTED', '77777777-7777-4777-8777-777777777777');
// A payment id with a word the plugins cut exception texts at: a log line that names it keeps its tail.
define('H_P_WORD', 'harness-update-6666');
define('H_DATE', '2026-11-30T10:00:00');
// Data of the payer the MIA POS API may send with a payment: no error log may hold it.
define('H_PAYER', 'HARNESS_PAYER_NAME');
// A buyer's e-mail and a return token in the statement of a database error: no log may hold them.
define('H_SQL_EMAIL', 'harness.buyer@example.invalid');
define('H_SQL_TOKEN', 'HARNESSTOKEN5f1c2e9a7b3d4c6e8f0a');
// A mail error that names the buyer's address: no log may hold it either.
define('H_MAIL_ERROR', 'RCPT TO not accepted from <' . H_SQL_EMAIL . '>');

/**
 * The statement of a database error, with the buyer's data and the return token in it: an UPDATE, or ($set) a
 * statement without the words the plugins cut at, so only the shop's mark before the statement removes it.
 */
function h_db_statement($set = false)
{
    $values = "email = '" . H_SQL_EMAIL . "', details = 'redirect_salt: " . H_SQL_TOKEN . "'";
    return $set ? 'SET @harness_order = 5, @' . str_replace(', ', ', @', $values) : "UPDATE hx_orders SET $values WHERE order_id = 5";
}

/**
 * A database error as the shop's driver words it: CS-Cart (error, code, statement in <p>), OpenCart mysqli, or
 * 'plain' (a driver that adds the statement after the text).
 */
function h_db_error_text($form, $error, $code, $set = false)
{
    if ($form === 'cscart') {
        return "$error <b>($code)</b><p>" . h_db_statement($set) . '</p>';
    }
    if ($form === 'opencart') {
        return "Error: $error<br />Error No: $code<br />" . h_db_statement($set);
    }
    // This driver's statement is written in lower case.
    return "SQLSTATE[HY000]: $error: " . str_replace(array('UPDATE', ' SET ', 'WHERE'), array('update', ' set ', 'where'), h_db_statement($set));
}

function h_keys($which = '')
{
    static $keys = array();
    if (isset($keys[$which])) {
        return $keys[$which];
    }
    $dir = (string)getenv('H_KEYS_DIR');
    if ($dir === '' || !is_file($dir . '/' . $which . 'private.pem')) {
        fwrite(STDERR, "No test keys: run the tests with tests/run.sh, which generates them\n");
        exit(2);
    }
    $priv = file_get_contents($dir . '/' . $which . 'private.pem');
    $pub = file_get_contents($dir . '/' . $which . 'public.pem');
    $b64 = preg_replace('/-----[A-Z ]+-----|\s+/', '', $pub);
    $keys[$which] = array('priv' => $priv, 'pub' => $pub, 'pub_b64' => $b64);
    return $keys[$which];
}

/** Public key cache entry as the plugins keep it: 'right' (MIA POS key) or 'other' (a key MIA POS no longer uses). */
function h_cache_entry($spec)
{
    $k = h_keys($spec['which'] === 'other' ? 'other_' : '');
    return array('key' => $k['pub_b64'], 'fetched_at' => time() - $spec['age']);
}

/** String ecomm-svc signs: non-null fields sorted by name (TreeMap), values only, joined with ';'. */
function h_ecomm_sign_string(array $result)
{
    $r = array();
    foreach ($result as $k => $v) {
        if ($v !== null) {
            $r[$k] = $v;
        }
    }
    ksort($r, SORT_STRING);
    $parts = array();
    foreach ($r as $k => $v) {
        $parts[] = $k === 'amount' ? number_format((float)$v, 2, '.', '') : (string)$v;
    }
    return implode(';', $parts);
}

function h_sign(array $result)
{
    $k = h_keys();
    $pkey = openssl_pkey_get_private($k['priv']);
    openssl_sign(h_ecomm_sign_string($result), $sig, $pkey, OPENSSL_ALGO_SHA256);
    return base64_encode($sig);
}

function h_result($payId, $status, $amount, $terminal, $orderId)
{
    return array(
        'terminalId' => $terminal,
        'orderId' => (string)$orderId,
        'paymentId' => $payId,
        'status' => $status,
        'amount' => $amount,
        'currency' => 'MDL',
        'paymentType' => 'qr',
        'paymentDate' => H_DATE,
    );
}

/** What GET /ecomm/api/v1/payment/{id} answers. */
function h_api($payId, $status, $amount, $terminal, $orderId)
{
    $r = h_result($payId, $status, $amount, $terminal, $orderId);
    $r['checkoutPage'] = 'https://checkout.invalid/' . $payId;
    return $r;
}

/** Two bodies for the refusal cases below. */
function h_forgery($kind)
{
    $crafted = '5;2026-11-30T09:00:00;' . H_P_VIC . ';qr;SUCCESS';
    $g = h_result(H_P_ATT, 'SUCCESS', 1.00, H_T_ATT, $crafted);
    $f = array(
        'amount' => 1.00,
        'currency' => 'MDL',
        'orderId' => '5',
        'paymentDate' => '2026-11-30T09:00:00',
        'paymentId' => H_P_VIC,
        'paymentType' => 'qr',
        'status' => 'SUCCESS',
    );
    if ($kind === 'semicolon') {
        $f['swiftMessageId'] = H_DATE . ';' . H_P_ATT . ';qr;SUCCESS;' . H_T_ATT;
    } else {
        $f['sx1'] = H_DATE;
        $f['sx2'] = H_P_ATT;
        $f['sx3'] = 'qr';
        $f['sx4'] = 'SUCCESS';
        $f['sx5'] = H_T_ATT;
    }
    return array($g, $f);
}

/** Return token saved with the i-th payment started for order 5 (oldest first). */
function h_token($i)
{
    return md5('harness-token-' . $i);
}

/**
 * The return token the module puts in the success and fail URLs of every payment of an order, computed here
 * independently of the module: HMAC-SHA256 with the shop's secret key over the terminal and the order, the
 * first 32 hex characters.
 */
function h_return_token($terminal, $orderId, $secret)
{
    return substr(hash_hmac('sha256', 'mia-pos-return-token|' . $terminal . '|' . $orderId, $secret), 0, 32);
}

/**
 * The token the order keeps for the i-th payment started for order 5: h_token(i), or, for a state with
 * 'one_token' (one token per order, as the module computes it), the order's token for every payment but those
 * 'own_token' lists, computed with the secret key 'token_secret' when the state has one (the shop's key when
 * the payments were started), otherwise with H_SECRET.
 */
function h_saved_token(array $state, $i)
{
    if (empty($state['one_token']) || in_array($i, isset($state['own_token']) ? $state['own_token'] : array(), true)) {
        return h_token($i);
    }
    return h_return_token(H_T_VIC, 5, isset($state['token_secret']) ? $state['token_secret'] : H_SECRET);
}

/**
 * Plugin callback scenarios. State uses neutral statuses (pending, paid, failed, cancelled); each runner maps
 * them. 'payments' lists the payments started for order 5, oldest first (the last one is the stored/current
 * one). 'lock': ok | busy (GET_LOCK returns 0) | concurrent_paid (another request completes the order while
 * this one waits for the lock) | busy_after_first | paid_on_second (the same for the second lock only) |
 * concurrent_cancelled (the order is cancelled while this one waits for the lock);
 * 'concurrent_payer': the payment that request paid the order with (recorded as the plugin records the
 * paying payment: CS-Cart the transaction id of the order, OpenCart a staff note in the order history).
 * 'paid_by': the payment recorded as the one that paid the order before the scenario starts; a paid order
 * without it was marked paid by hand, by another payment method or before the plugin recorded its payer.
 * 'mia_order': false when order 5 was placed with another payment method. 'throw_after_status': the shop
 * changes the status and then fails (a mail that cannot be sent). 'mail_error': the same with this text, when
 * the customer is notified of the paid status (CS-Cart: the status change; OpenCart: the second order history
 * entry, the one sent to the customer). 'debug': the plugin's debug log (default
 * on). 'method': CS-Cart, the order was placed with a second payment method of the same terminal, with
 * other_settings or same_settings for the API. 'guest': the buyer has no account. 'buyer_comments': order
 * history entries sent to the customer that another extension or the staff wrote (OpenCart). 'stale_payer':
 * OpenCart, a success note of this payment from a completion whose status change did not hold, before the
 * 'paid_by' one. 'throw_before_status': the shop fails while it changes the order to the paid status, before
 * anything is saved. 'params_unreadable': CS-Cart, the stored settings of the payment methods cannot be read
 * without loading the method. 'sdk_missing': OpenCart, the module has no API settings. 'restore_fails':
 * CS-Cart, putting back the order's earlier paying payment record fails (the second write of the record).
 * 'db_error': exception, the database fails (its text, in the shop's form, holds the statement with the buyer's
 * data and a token); plain, the same in the form of a driver without a mark before the statement; error, a PHP
 * TypeError. CS-Cart: from the write of the paying payment record (callback, return) or from saving the
 * started payment (payment start), the TypeError from the status change; OpenCart: all from the first order
 * history entry. token_read, the database fails reading the return token. down, persistent: from that same
 * point on the database stays down and every later call fails ('down': the connection is lost, and MySQL drops
 * the named locks with it; 'persistent': the tables fail, the named locks still work). down_at_token: down
 * from the return's token read on. 'log_fails': the shop's
 * log (CS-Cart its database log, OpenCart its log file) fails for every entry, or, a number, for every entry
 * after that many. 'order_total', 'currency_value' (OpenCart): the order's total in the shop's default
 * currency and the rate saved with the order, instead of '150.7500' and '1.00000000'. 'order_currency' (OpenCart):
 * the order's currency code, instead of 'MDL'; 'no_mdl_in_table' (OpenCart): the shop's currency table has no MDL.
 * Expectation: (code, status, api calls, optional note substring, optional stored id, optional no status change,
 * optional extras, see h_extras_ok()); per plugin where they differ, null for a plugin the case does not apply to.
 */
function h_cases()
{
    $vic = h_result(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 5);
    // P_UNK is a real payment of this shop's terminal, but for another order (6).
    $okApi = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 5), H_P_UNK => h_api(H_P_UNK, 'SUCCESS', 150.75, H_T_VIC, 6));
    $base = array('status' => 'pending', 'payments' => array(H_P_VIC), 'api' => $okApi, 'fail_update' => false, 'lock' => 'ok', 'mia_order' => true);

    $c = array();
    // The paying payment is recorded before (CS-Cart) or with (OpenCart) the status change.
    $c['genuine_success'] = array($base, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, false, array('marker' => H_P_VIC, 'marker_first' => true, 'method_loads' => 1)));
    $att = h_result(H_P_ATT, 'SUCCESS', 1.00, H_T_ATT, 5);
    // CS-Cart: the buyer can post payment_info[transaction_id] with the order at checkout and on a repeated
    // payment (CS-Cart 4.x stores the posted payment_info with the order). The paying payment is recorded
    // over it under the order lock before the order is marked paid.
    $s = $base; $s['paid_by'] = H_P_PLANTED;
    $c['buyer_posted_transaction_id_overwritten'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, false, array('marker' => H_P_VIC, 'marker_first' => true)));
    // CS-Cart: a terminal of no payment method of the shop loads no payment method.
    $c['other_merchant_genuine_callback'] = array($base, $att, null, array(400, 'pending', array(), null, null, false, array('method_loads' => 0)));
    // The bundled SDK decodes the signature in strict base64: a character outside the alphabet is not skipped.
    $c['signature_with_junk_character'] = array($base, $vic, 'junk', array(400, 'pending', array()));
    // CS-Cart: stored settings that cannot be read without loading the method are loaded and checked.
    $s = $base; $s['params_unreadable'] = true;
    $c['stored_settings_unreadable_method_loaded'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, false, array('method_loads' => 1)));
    $unk = h_result(H_P_UNK, 'SUCCESS', 150.75, H_T_VIC, 5);
    $c['own_terminal_payment_of_other_order'] = array($base, $unk, null, array('opencart' => array(400, 'pending', array()), 'cscart' => array(200, 'pending', array(H_P_UNK))));
    list($g, $f) = h_forgery('semicolon');
    $c['forgery_semicolon_resplit'] = array($base, $f, $g, array(400, 'pending', array()));
    list($g, $f) = h_forgery('extra');
    $c['forgery_extra_fields'] = array($base, $f, $g, array(400, 'pending', array()));
    // forgery_semicolon_resplit is refused before the ';' check is reached (F has no terminalId).
    // These cases differ from a genuine callback only by one ';' in one value and are signed over the values
    // joined with ';' as they come; each must be refused with 400, the order pending and no API call, with the
    // same answer as the other refusals before the signature. The terminal case runs in
    // a shop whose terminal is the changed value, so it is not refused as a foreign terminal. The amount case is
    // also refused by the number check. The control case is the same genuine callback with the optional SWIFT fields.
    $swift = $vic + array('swiftMessageId' => 'MSG-0001', 'swiftPayerBank' => 'MICBMD2X');
    $c['genuine_success_with_swift'] = array($base, $swift, null, array(200, 'paid', array(H_P_VIC)));
    foreach (h_semicolon_cases($swift) as $name => $result) {
        $s = $base;
        if ($result['terminalId'] !== H_T_VIC) {
            $s['terminal'] = $result['terminalId'];
            $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 150.75, $result['terminalId'], 5));
        }
        $c[$name] = array($s, $result, null, array(400, 'pending', array()));
    }
    // Control of the terminal case: a shop whose terminal is the same value with '-' instead of ';' pays the callback.
    $t = str_replace(';', '-', $c['semicolon_in_terminalId'][1]['terminalId']);
    $s = $base; $s['terminal'] = $t; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 150.75, $t, 5));
    $c['genuine_success_shop_terminal_with_dash'] = array($s, array('terminalId' => $t) + $swift, null, array(200, 'paid', array(H_P_VIC)));
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'PENDING', 150.75, H_T_VIC, 5));
    $c['api_not_finished_yet'] = array($s, $vic, null, array(503, 'pending', array(H_P_VIC)));
    $s = $base; $a = h_api(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 5); unset($a['status']); $s['api'] = array(H_P_VIC => $a);
    $c['api_answer_without_status'] = array($s, $vic, null, array(503, 'pending', array(H_P_VIC)));
    $s = $base; $s['api'] = array();
    $c['api_payment_not_found'] = array($s, $vic, null, array(503, 'pending', array(H_P_VIC)));
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'FAILED', 150.75, H_T_VIC, 5));
    $c['api_final_failed'] = array($s, $vic, null, array(200, 'pending', array(H_P_VIC)));
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 1.00, H_T_VIC, 5));
    $c['api_other_amount'] = array($s, $vic, null, array(200, 'pending', array(H_P_VIC)));
    $s = $base; $a = h_api(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 5); $a['currency'] = 'EUR'; $s['api'] = array(H_P_VIC => $a);
    $c['api_other_currency'] = array($s, $vic, null, array(200, 'pending', array(H_P_VIC)));
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 150.75, H_T_ATT, 5));
    $c['api_other_terminal'] = array($s, $vic, null, array(200, 'pending', array(H_P_VIC)));
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 6));
    $c['api_other_order'] = array($s, $vic, null, array(200, 'pending', array(H_P_VIC)));
    // OpenCart: the order total is kept in the shop's default currency, the payment is in MDL at the rate saved
    // with the order: 10.00 at 19.5 is 195.00 MDL. Only that amount pays the order, not the 10.00 of the total.
    $unapplied = 'received but not applied (terminal, order, amount or currency differ)';
    $conv = $base; $conv['order_total'] = '10.0000'; $conv['currency_value'] = '19.50000000';
    $s = $conv; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 195.00, H_T_VIC, 5));
    $c['converted_order_paid_in_mdl'] = array($s, h_result(H_P_VIC, 'SUCCESS', 195.00, H_T_VIC, 5), null, array(
        'opencart' => array(200, 'paid', array(H_P_VIC), null, null, false, array('marker' => H_P_VIC)), 'cscart' => null));
    $s = $conv; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 10.00, H_T_VIC, 5));
    $c['converted_order_total_in_default_currency_not_paid'] = array($s, h_result(H_P_VIC, 'SUCCESS', 10.00, H_T_VIC, 5), null, array(
        'opencart' => array(200, 'pending', array(H_P_VIC), $unapplied, null, true, array('log' => 'amount or currency differ')), 'cscart' => null));
    // An order without a usable rate (zero, empty, not a number) is paid by no amount.
    foreach (array('zero' => '0', 'empty' => '', 'text' => 'abc') as $kind => $rate) {
        $s = $base; $s['currency_value'] = $rate;
        $c['order_without_rate_' . $kind . '_not_paid'] = array($s, $vic, null, array(
            'opencart' => array(200, 'pending', array(H_P_VIC), $unapplied, null, true), 'cscart' => null));
    }
    // A shop whose currency table has no MDL (the decimal places of MDL are unknown) pays no order by any amount.
    $s = $conv; $s['no_mdl_in_table'] = true; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 195.00, H_T_VIC, 5));
    $c['no_mdl_in_currency_table_not_paid'] = array($s, h_result(H_P_VIC, 'SUCCESS', 195.00, H_T_VIC, 5), null, array(
        'opencart' => array(200, 'pending', array(H_P_VIC), $unapplied, null, true), 'cscart' => null));
    // An order in another currency than MDL (here EUR at rate 1) is paid by no amount either, even 10.00 in MDL.
    $s = $base; $s['order_total'] = '10.0000'; $s['currency_value'] = '1.00000000'; $s['order_currency'] = 'EUR';
    $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 10.00, H_T_VIC, 5));
    $c['order_in_other_currency_not_paid'] = array($s, h_result(H_P_VIC, 'SUCCESS', 10.00, H_T_VIC, 5), null, array(
        'opencart' => array(200, 'pending', array(H_P_VIC), $unapplied, null, true), 'cscart' => null));
    $s = $base; $s['api'] = 'down';
    $c['api_unreachable'] = array($s, $vic, null, array(503, 'pending', array(H_P_VIC)));
    // The status call fails (a revoked key, for one): the log has it whatever the log settings, CS-Cart's PHP
    // error log too, as MIA POS retries for about two days and the order stays unpaid meanwhile.
    $s = $base; $s['api'] = 'down'; $s['debug'] = false;
    $c['api_unreachable_logged_always'] = array($s, $vic, null, array(503, 'pending', array(H_P_VIC), null, null, true,
        array('log' => 'could not be checked, MIA POS will retry: cURL error', 'errlog' => 'could not be checked, MIA POS will retry: cURL error')));
    // The status cannot be changed. CS-Cart: the order keeps the record of its paying payment it had (none).
    $s = $base; $s['fail_update'] = true;
    $c['order_update_fails'] = array($s, $vic, null, array(
        'cscart' => array(500, 'pending', array(H_P_VIC), null, null, false, array('marker' => '')),
        'opencart' => array(500, 'pending', array(H_P_VIC)),
    ));
    $s = $base; $s['lock'] = 'busy';
    $c['order_lock_busy'] = array($s, $vic, null, array(503, 'pending', array(H_P_VIC)));
    // Another request marked the order paid while this one waited for the lock, recording no MIA POS payment
    // (by hand, for one): this confirmed payment is a possible double payment.
    $s = $base; $s['lock'] = 'concurrent_paid';
    $c['concurrent_request_paid_it'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), 'order already marked paid, no MIA POS payment recorded as paying it, possible double payment', null, true));
    $exp = h_result(H_P_VIC, 'EXPIRED', 150.75, H_T_VIC, 5);
    $c['current_payment_expired'] = array($base, $exp, null, array(200, 'failed', array()));
    $s = $base; $s['lock'] = 'busy';
    $c['current_payment_expired_lock_busy'] = array($s, $exp, null, array(503, 'pending', array()));
    $s = $base; $s['lock'] = 'concurrent_paid';
    $c['current_payment_expired_after_concurrent_paid'] = array($s, $exp, null, array(200, 'paid', array(), null, null, true));
    $attExp = h_result(H_P_ATT, 'EXPIRED', 1.00, H_T_ATT, 5);
    $c['other_merchant_expired'] = array($base, $attExp, null, array(400, 'pending', array()));
    $s = $base; $s['payments'] = array();
    $c['order_without_mia_payment'] = array($s, $vic, null, array(400, 'pending', array()));
    $s = $base; $s['mia_order'] = false;
    $c['order_of_other_payment_method'] = array($s, $vic, null, array(400, 'pending', array()));
    // An order marked paid by the staff (or by another method, or before this version) with no MIA POS
    // payment recorded: a SUCCESS the API confirms is a possible double payment, one note, an error in the log.
    $s = $base; $s['status'] = 'paid'; $s['debug'] = false;
    $c['order_marked_paid_by_hand_success'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC),
        'payment ' . H_P_VIC . ' received but not applied (order already marked paid, no MIA POS payment recorded as paying it, possible double payment)', null, true,
        array('notes_count' => 1, 'log' => 'possible double payment', 'errlog' => 'possible double payment')));
    $c['bad_signature'] = array($base, $vic, $exp, array(400, 'pending', array(), null, null, false, array('log' => 'invalid signature')));
    // Unknown order: a foreign terminal or an unverified body is refused before the order is looked up (no 404).
    $c['unknown_order_foreign_terminal'] = array($base, h_result(H_P_ATT, 'SUCCESS', 1.00, H_T_ATT, 999), null, array(400, 'pending', array()));
    $c['unknown_order_own_terminal_bad_signature'] = array($base, h_result(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 999), $exp, array(400, 'pending', array()));

    // Earlier payment of the same order (the buyer started paying again).
    $old = h_result(H_P_OLD, 'SUCCESS', 150.75, H_T_VIC, 5);
    $twoApi = array(
        H_P_OLD => h_api(H_P_OLD, 'SUCCESS', 150.75, H_T_VIC, 5),
        H_P_VIC => h_api(H_P_VIC, 'PENDING', 150.75, H_T_VIC, 5),
    );
    $two = array('status' => 'pending', 'payments' => array(H_P_OLD, H_P_VIC), 'api' => $twoApi, 'fail_update' => false, 'lock' => 'ok', 'mia_order' => true);
    // The earlier payment pays the order and is recorded as its payer; CS-Cart keeps the latest started payment.
    $c['earlier_payment_success'] = array($two, $old, null, array(
        'opencart' => array(200, 'paid', array(H_P_OLD), null, null, false, array('marker' => H_P_OLD, 'marker_first' => true)),
        'cscart' => array(200, 'paid', array(H_P_OLD), null, H_P_VIC, false, array('marker' => H_P_OLD, 'marker_first' => true)),
    ));
    $oldExp = h_result(H_P_OLD, 'EXPIRED', 150.75, H_T_VIC, 5);
    $s = $two; $s['api'][H_P_OLD] = h_api(H_P_OLD, 'EXPIRED', 150.75, H_T_VIC, 5);
    $c['earlier_payment_expired'] = array($s, $oldExp, null, array('opencart' => array(200, 'pending', array()), 'cscart' => array(200, 'pending', array(H_P_OLD), null, H_P_VIC)));
    $s = $two; $s['status'] = 'paid'; $s['debug'] = false;
    $c['earlier_payment_success_order_paid'] = array($s, $old, null, array(
        'opencart' => array(200, 'paid', array(H_P_OLD), 'order already marked paid, no MIA POS payment recorded as paying it, possible double payment', null, true, array('errlog' => 'possible double payment')),
        'cscart' => array(200, 'paid', array(H_P_OLD), 'order already marked paid, no MIA POS payment recorded as paying it, possible double payment', H_P_VIC, true, array('errlog' => 'possible double payment')),
    ));
    $s = $two; $s['status'] = 'paid'; $s['lock'] = 'busy_after_first';
    $c['earlier_payment_order_paid_note_lock_busy'] = array($s, $old, null, array(503, 'paid', array(H_P_OLD), null, null, true, array('no_note' => true, 'log' => 'note not added yet')));
    $s = $two; $s['api'] = 'down';
    $c['earlier_payment_api_unreachable'] = array($s, $old, null, array(503, 'pending', array(H_P_OLD)));
    $s = $two; $s['api'] = 'down'; $s['debug'] = false;
    $c['earlier_payment_api_unreachable_logged_always'] = array($s, $old, null, array(503, 'pending', array(H_P_OLD), null, null, true,
        array('log' => 'could not be checked, MIA POS will retry: cURL error', 'errlog' => 'could not be checked, MIA POS will retry: cURL error')));
    $s = $two; $s['api'][H_P_OLD] = h_api(H_P_OLD, 'PENDING', 150.75, H_T_VIC, 5);
    $c['earlier_payment_api_not_finished_yet'] = array($s, $old, null, array(503, 'pending', array(H_P_OLD)));
    $s = $two; $s['api'][H_P_OLD] = h_api(H_P_OLD, 'SUCCESS', 1.00, H_T_VIC, 5);
    $c['earlier_payment_api_other_amount'] = array($s, $old, null, array(200, 'pending', array(H_P_OLD)));
    $s = $two; $s['lock'] = 'busy';
    $c['earlier_payment_lock_busy'] = array($s, $old, null, array(503, 'pending', array(H_P_OLD)));
    $c['signature_not_a_string'] = array($base, $vic, 'array', array(400, 'pending', array()));
    $s = $base; $s['key_down'] = true;
    $c['public_key_unavailable'] = array($s, $vic, null, array(503, 'pending', array()));
    // An order history note that quotes a payment id (e.g. an API error message) is not a started payment.
    $s = $base; $s['junk_history'] = 'Payment attempt failed: mia_payment_id: ' . H_P_UNK . ', redirect_salt: ' . h_token(9);
    $c['history_note_quotes_payment_id'] = array($s, $unk, null, array('opencart' => array(400, 'pending', array()), 'cscart' => array(200, 'pending', array(H_P_UNK))));
    $c['genuine_success_after_error_note'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC)));
    // The raw body is logged before it is checked: control characters replaced, length bounded.
    $s = $base; $s['raw_body'] = '{"result":{"orderId":"5","note":"' . str_repeat('A', 5000) . "\n\r\x1b[31m\x00" . '"}}';
    $c['log_of_long_body_with_control_chars'] = array($s, $vic, null, array(400, 'pending', array()));

    // Extras (index 6): key_calls = getPublicKey calls, no_log = text no log line may contain,
    // log = text a log line must contain, cache = key the cache holds afterwards.
    // 1. The six fields every result carries must be present and not empty (genuinely signed without them).
    $r = $vic; unset($r['currency']);
    $c['missing_currency_signed'] = array($base, $r, null, array(400, 'pending', array()));
    $r = $vic; $r['currency'] = '';
    $c['empty_currency_signed'] = array($base, $r, null, array(400, 'pending', array()));
    $r = $vic; $r['amount'] = null;
    $c['null_amount_signed'] = array($base, $r, null, array(400, 'pending', array()));
    // 3. A confirmed payment that cannot be applied: staff note, order status unchanged, 200.
    $s = $base; $s['status'] = 'cancelled';
    $c['cancelled_order_paid'] = array($s, $vic, null, array(200, 'cancelled', array(H_P_VIC), 'received but not applied (order does not wait for payment)', null, true, array('log' => 'received but not applied')));
    $s = $base; $s['status'] = 'cancelled'; $s['debug'] = false;
    $c['cancelled_order_paid_debug_off'] = array($s, $vic, null, array(200, 'cancelled', array(H_P_VIC), 'received but not applied', null, true, array('log' => 'received but not applied', 'errlog' => 'received but not applied')));
    $s = $base; $s['status'] = 'cancelled'; $s['notes'] = array('MIA POS: payment ' . H_P_VIC . ' received but not applied (order does not wait for payment) - check manually');
    $c['cancelled_order_paid_note_once'] = array($s, $vic, null, array(200, 'cancelled', array(H_P_VIC), null, null, true, array('notes_count' => 1, 'no_log' => 'received but not applied')));
    // The order becomes paid between the completion attempt and the note: the stored payment id cannot tell
    // whether this payment paid it, so the note is still added (a note too many, not a silent double payment).
    $s = $base; $s['status'] = 'cancelled'; $s['lock'] = 'paid_on_second';
    $c['cancelled_order_paid_concurrently_before_note'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), 'received but not applied (order does not wait for payment)', null, true, array('log' => 'received but not applied')));
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 1.00, H_T_VIC, 5)); $s['lock'] = 'paid_on_second';
    $c['amount_mismatch_order_paid_meanwhile'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), 'received but not applied (terminal, order, amount or currency differ)', null, true, array('log' => 'received but not applied')));
    $s = $base; $s['status'] = 'cancelled'; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'PENDING', 150.75, H_T_VIC, 5));
    $c['cancelled_order_api_not_finished'] = array($s, $vic, null, array(503, 'cancelled', array(H_P_VIC), null, null, true));
    $s = $base; $s['status'] = 'cancelled'; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'EXPIRED', 150.75, H_T_VIC, 5));
    $c['cancelled_order_api_expired'] = array($s, $vic, null, array(200, 'cancelled', array(H_P_VIC), null, null, true, array('no_note' => true)));
    $s = $base; $s['status'] = 'cancelled';
    $c['cancelled_order_expired_callback'] = array($s, $exp, null, array(200, 'cancelled', array(), null, null, true, array('no_note' => true)));
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 1.00, H_T_VIC, 5));
    $c['amount_mismatch_note'] = array($s, $vic, null, array(200, 'pending', array(H_P_VIC), 'received but not applied (terminal, order, amount or currency differ)', null, true));
    // A shipped order is paid (OpenCart: the shop's processing statuses; CS-Cart: fn_get_order_paid_statuses()).
    // No MIA POS payment is recorded as paying it: once the API confirms this payment, a possible double payment.
    $s = $base; $s['status'] = 'shipped';
    $c['shipped_order_success_callback'] = array($s, $vic, null, array(200, 'shipped', array(H_P_VIC), 'order already marked paid, no MIA POS payment recorded as paying it, possible double payment', null, true, array('notes_count' => 1)));
    // The note is added under the order lock: when another request holds it, no note yet and 503 (MIA POS retries).
    $s = $base; $s['status'] = 'cancelled'; $s['lock'] = 'busy_after_first';
    $c['cancelled_order_note_lock_busy'] = array($s, $vic, null, array(503, 'cancelled', array(H_P_VIC), null, null, true, array('no_note' => true, 'log' => 'note not added yet')));
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 1.00, H_T_VIC, 5)); $s['lock'] = 'busy_after_first';
    $c['amount_mismatch_note_lock_busy'] = array($s, $vic, null, array(503, 'pending', array(H_P_VIC), null, null, true, array('no_note' => true, 'log' => 'note not added yet')));
    // A SUCCESS of another payment of an order that a MIA POS payment has paid: once the API
    // confirms it, one staff note on a possible double payment; the order is not changed.
    $twoPaid = $two; $twoPaid['status'] = 'paid'; $twoPaid['api'][H_P_VIC] = h_api(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 5);
    $s = $twoPaid; $s['paid_by'] = H_P_OLD;
    $c['current_payment_success_order_paid_by_earlier'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), 'payment ' . H_P_VIC . ' received but not applied (order already paid by payment ' . H_P_OLD . ', possible double payment)', null, true, array('log' => 'received but not applied')));
    $s = $twoPaid; $s['paid_by'] = H_P_OLD; $s['paid_note_legacy'] = true;
    $c['current_payment_success_order_paid_by_earlier_old_note'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), 'order already paid by payment ' . H_P_OLD . ', possible double payment', null, true));
    $s = $twoPaid; $s['paid_by'] = H_P_OLD; $s['notes'] = array('MIA POS: payment ' . H_P_VIC . ' received but not applied (order already paid by payment ' . H_P_OLD . ', possible double payment) - check manually');
    $c['double_payment_note_once'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, true, array('notes_count' => 1, 'no_log' => 'received but not applied')));
    $s = $twoPaid; $s['paid_by'] = H_P_OLD; $s['api'] = 'down';
    $c['double_payment_api_unreachable'] = array($s, $vic, null, array(503, 'paid', array(H_P_VIC), null, null, true, array('no_note' => true)));
    $s = $twoPaid; $s['paid_by'] = H_P_OLD; $s['api'][H_P_VIC] = h_api(H_P_VIC, 'PENDING', 150.75, H_T_VIC, 5);
    $c['double_payment_api_not_finished'] = array($s, $vic, null, array(503, 'paid', array(H_P_VIC), null, null, true, array('no_note' => true)));
    $s = $twoPaid; $s['paid_by'] = H_P_OLD; $s['api'][H_P_VIC] = h_api(H_P_VIC, 'EXPIRED', 150.75, H_T_VIC, 5);
    $c['double_payment_api_expired'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, true, array('no_note' => true)));
    $s = $twoPaid; $s['paid_by'] = H_P_OLD; $s['lock'] = 'busy';
    // Both plugins take the order lock to complete the order first: the double payment is found there.
    $c['double_payment_note_lock_busy'] = array($s, $vic, null, array(503, 'paid', array(H_P_VIC), null, null, true, array('no_note' => true, 'log' => 'being updated by another request')));
    // The current payment paid the order: a repeated SUCCESS is confirmed with the API (no decision from a
    // read outside the order lock) and changes nothing.
    $s = $twoPaid; $s['paid_by'] = H_P_VIC;
    $c['current_payment_success_repeat_after_it_paid'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, true, array('no_note' => true)));
    // The earlier payment paid the order; its own callback is no double payment.
    $s = $twoPaid; $s['paid_by'] = H_P_OLD;
    $c['earlier_payment_callback_after_it_paid'] = array($s, $old, null, array(200, 'paid', array(H_P_OLD), null, null, true, array('no_note' => true)));
    // The reverse: the current payment paid the order, which is shipped by now, and the earlier one pays too.
    $s = $two; $s['status'] = 'shipped'; $s['paid_by'] = H_P_VIC;
    $c['earlier_payment_success_order_shipped'] = array($s, $old, null, array(200, 'shipped', array(H_P_OLD), 'order already paid by payment ' . H_P_VIC . ', possible double payment', null, true));
    // OpenCart keeps a success note of the earlier payment from a completion whose status change did not
    // hold; the current payment paid the order after it. A retry of the earlier payment is a possible double
    // payment, named after the payment that paid the order (CS-Cart keeps one record: the same outcome).
    $s = $twoPaid; $s['paid_by'] = H_P_VIC; $s['stale_payer'] = H_P_OLD;
    $c['earlier_payment_retry_after_stale_record'] = array($s, $old, null, array(200, 'paid', array(H_P_OLD),
        'payment ' . H_P_OLD . ' received but not applied (order already paid by payment ' . H_P_VIC . ', possible double payment)', null, true, array('notes_count' => 1)));
    // 2. Every refusal before the signature is verified has the same answer (see h_presignature_cases()).
    $s = $base; $s['raw_body'] = 'not json';
    $c['invalid_json_refused'] = array($s, $vic, null, array(400, 'pending', array()));
    $s = $base; $s['raw_body'] = '{"result":{"orderId":"5","status":"SUCCESS"},"signature":"x"}';
    $c['bad_structure_refused'] = array($s, $vic, null, array(400, 'pending', array()));

    // 6. Public key cache.
    $c['key_fetched_and_cached'] = array($base, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, false, array('key_calls' => 1, 'cache' => 'right')));
    $s = $base; $s['key_cache'] = array('which' => 'right', 'age' => 60);
    $c['key_from_cache'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, false, array('key_calls' => 0, 'cache' => 'right')));
    $s = $base; $s['key_cache'] = array('which' => 'right', 'age' => 90000);
    $c['key_cache_expired'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, false, array('key_calls' => 1, 'cache' => 'right')));
    $s = $base; $s['key_cache'] = array('which' => 'other', 'age' => 3600);
    $c['key_changed_refetched_once'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, false, array('key_calls' => 1, 'cache' => 'right')));
    $s = $base; $s['key_cache'] = array('which' => 'other', 'age' => 60);
    $c['key_young_not_refetched'] = array($s, $vic, null, array(400, 'pending', array(), null, null, false, array('key_calls' => 0, 'cache' => 'other')));
    $s = $base; $s['key_cache'] = array('which' => 'right', 'age' => 3600);
    $c['bad_signature_refetches_once'] = array($s, $vic, $exp, array(400, 'pending', array(), null, null, false, array('key_calls' => 1, 'cache' => 'right')));
    $s = $base; $s['key_cache'] = array('which' => 'right', 'age' => 60);
    $c['bad_signature_young_key_no_fetch'] = array($s, $vic, $exp, array(400, 'pending', array(), null, null, false, array('key_calls' => 0)));
    // 7. Nothing of an unverified body reaches the log.
    $r = $vic; $r['paymentDate'] = 'HARNESS_MARK_DATE';
    $c['unverified_value_not_logged'] = array($base, $r, $vic, array(400, 'pending', array(), null, null, false, array('no_log' => 'HARNESS_MARK', 'log' => 'bytes, sha256')));
    $r = $vic; $r['HARNESS_MARK_FIELD'] = 'HARNESS_MARK_VALUE';
    $c['unsigned_field_name_not_logged'] = array($base, $r, null, array(400, 'pending', array(), null, null, false, array('no_log' => 'HARNESS_MARK')));
    // 9. An order already in the target status is not changed again: no second history entry, no second mail.
    $s = $base; $s['status'] = 'failed';
    $c['expired_callback_order_already_failed'] = array($s, $exp, null, array(200, 'failed', array(), null, null, true, array('new_rows' => 0)));
    $s = $base;
    $c['pending_callback_order_already_pending'] = array($s, h_result(H_P_VIC, 'PENDING', 150.75, H_T_VIC, 5), null, array(200, 'pending', array(), null, null, true, array('new_rows' => 0)));

    // Extras: errlog = text the PHP error log must hold (CS-Cart, written whatever the log settings).
    // 1. Two genuine SUCCESS callbacks of one order arrive in parallel (the buyer paid two QRs). The one that
    // takes the order lock first pays the order (genuine_success, earlier_payment_success); the other one waited
    // on the lock meanwhile and finds the order paid by the other payment: the order is not changed again, one
    // staff note on a possible double payment, an error in the log.
    $twoOk = $two; $twoOk['api'][H_P_VIC] = h_api(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 5);
    $s = $twoOk; $s['lock'] = 'concurrent_paid'; $s['concurrent_payer'] = H_P_OLD; $s['debug'] = false;
    $c['parallel_success_current_after_earlier_paid'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC),
        'payment ' . H_P_VIC . ' received but not applied (order already paid by payment ' . H_P_OLD . ', possible double payment)', null, true,
        array('notes_count' => 1, 'log' => 'possible double payment', 'errlog' => 'possible double payment')));
    $s = $twoOk; $s['lock'] = 'concurrent_paid'; $s['concurrent_payer'] = H_P_VIC; $s['debug'] = false;
    $c['parallel_success_earlier_after_current_paid'] = array($s, $old, null, array(
        'opencart' => array(200, 'paid', array(H_P_OLD), 'payment ' . H_P_OLD . ' received but not applied (order already paid by payment ' . H_P_VIC . ', possible double payment)', null, true,
            array('notes_count' => 1, 'log' => 'possible double payment')),
        'cscart' => array(200, 'paid', array(H_P_OLD), 'payment ' . H_P_OLD . ' received but not applied (order already paid by payment ' . H_P_VIC . ', possible double payment)', H_P_VIC, true,
            array('notes_count' => 1, 'log' => 'possible double payment', 'errlog' => 'possible double payment')),
    ));
    // The same payment twice in parallel (MIA POS sent the callback again): the second request finds the order
    // paid by this payment and changes nothing, no note.
    $s = $base; $s['lock'] = 'concurrent_paid'; $s['concurrent_payer'] = H_P_VIC;
    $c['parallel_success_same_payment'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, true, array('no_note' => true)));
    $s = $twoOk; $s['lock'] = 'concurrent_paid'; $s['concurrent_payer'] = H_P_OLD;
    $c['parallel_success_same_earlier_payment'] = array($s, $old, null, array(200, 'paid', array(H_P_OLD), null, null, true, array('no_note' => true)));
    // The note itself waits for the order lock: busy there, no note yet and 503 (MIA POS retries).
    $s = $twoOk; $s['lock'] = 'concurrent_paid'; $s['concurrent_payer'] = H_P_OLD; $s['note_lock_busy'] = true;
    $c['parallel_success_note_lock_busy'] = array($s, $vic, null, array(503, 'paid', array(H_P_VIC), null, null, true, array('no_note' => true, 'log' => 'note not added yet')));
    // 4. Refusals of callbacks with a valid signature are logged as errors whatever the log settings (OpenCart:
    // debug off); a SUCCESS for an existing order also gets the staff note.
    $s = $base; $s['payments'] = array(); $s['debug'] = false;
    $c['signed_refusal_no_mia_payment_logged'] = array($s, $vic, null, array(400, 'pending', array(), 'received but not applied (order has no MIA POS payment)', null, true,
        array('notes_count' => 1, 'log' => 'order has no MIA POS payment', 'errlog' => 'order has no MIA POS payment')));
    $s = $base; $s['mia_order'] = false; $s['debug'] = false;
    $c['signed_refusal_other_method_logged'] = array($s, $vic, null, array(400, 'pending', array(), 'received but not applied (order is not paid with MIA POS)', null, true,
        array('notes_count' => 1, 'log' => 'order is not paid with MIA POS', 'errlog' => 'order is not paid with MIA POS')));
    $s = $base; $s['payments'] = array(); $s['debug'] = false; $s['lock'] = 'busy';
    $c['signed_refusal_note_lock_busy'] = array($s, $vic, null, array(503, 'pending', array(), null, null, true, array('no_note' => true, 'log' => 'note not added yet')));
    $s = $base; $s['payments'] = array(); $s['debug'] = false;
    $c['signed_refusal_expired_no_note'] = array($s, $exp, null, array(400, 'pending', array(), null, null, true, array('no_note' => true, 'log' => 'order has no MIA POS payment')));
    $s = $base; $s['debug'] = false;
    $c['signed_refusal_unknown_order_logged'] = array($s, h_result(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 999), null, array(404, 'pending', array(), null, null, true,
        array('no_note' => true, 'log' => 'order ID 999 not found', 'errlog' => 'order ID 999 not found')));
    $s = $base; $s['debug'] = false;
    $c['signed_unknown_status_logged'] = array($s, h_result(H_P_VIC, 'REFUNDED_HARNESS', 150.75, H_T_VIC, 5), null, array(400, 'pending', array(), null, null, true,
        array('log' => 'unknown payment status', 'errlog' => 'unknown payment status')));
    $s = $base; $s['debug'] = false; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 1.00, H_T_VIC, 5));
    $c['amount_mismatch_logged_debug_off'] = array($s, $vic, null, array(200, 'pending', array(H_P_VIC), 'received but not applied (terminal, order, amount or currency differ)', null, true,
        array('log' => 'amount or currency differ', 'errlog' => 'amount or currency differ')));
    // Of the API answer, the error log keeps the identifiers and the fields compared with the order only, not
    // the data of the payer the API may send.
    $s = $base; $s['debug'] = false; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 1.00, H_T_VIC, 5) + array('payerName' => H_PAYER, 'payerIban' => H_PAYER . '_IBAN'));
    $c['api_answer_logged_without_payer'] = array($s, $vic, null, array(200, 'pending', array(H_P_VIC), 'received but not applied (terminal, order, amount or currency differ)', null, true,
        array('log' => array('API answer: {"paymentId":"' . H_P_VIC . '","orderId":"5","status":"SUCCESS","amount":', '"currency":"MDL","terminalId":"' . H_T_VIC . '"}'),
            'errlog' => '"currency":"MDL","terminalId":"' . H_T_VIC . '"}', 'nowhere' => H_PAYER)));
    // The same for the callback that pays the order (CS-Cart writes its note on the payment to its event log).
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 5) + array('payerName' => H_PAYER, 'payerIban' => H_PAYER . '_IBAN'));
    $c['paid_api_answer_logged_without_payer'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, false, array('marker' => H_P_VIC, 'nowhere' => H_PAYER)));
    // The signed callback can carry the payer's bank and the SWIFT message id: the log keeps the identifiers
    // and the compared fields of the callback only, with debug logging on too.
    $r = $vic; $r['swiftMessageId'] = 'HARNESS_SWIFT_MSG'; $r['swiftPayerBank'] = 'HARNESS_SWIFT_BANK';
    $c['callback_body_logged_without_swift_fields'] = array($base, $r, null, array(200, 'paid', array(H_P_VIC), null, null, false,
        array('marker' => H_P_VIC, 'no_log' => 'HARNESS_SWIFT', 'log' => 'Data: {"paymentId":"' . H_P_VIC . '","orderId":"5","status":"SUCCESS"')));
    // The same for a payment of this shop's terminal for another order (CS-Cart asks the API about it).
    $s = $base; $s['debug'] = false; $s['api'] = array(H_P_UNK => h_api(H_P_UNK, 'SUCCESS', 150.75, H_T_VIC, 6) + array('payerName' => H_PAYER));
    $c['other_order_api_answer_logged_without_payer'] = array($s, h_result(H_P_UNK, 'SUCCESS', 150.75, H_T_VIC, 5), null, array(
        'opencart' => array(400, 'pending', array(), null, null, true, array('nowhere' => H_PAYER)),
        'cscart' => array(200, 'pending', array(H_P_UNK), null, null, true, array('log' => 'API answer: {"paymentId":"' . H_P_UNK . '","orderId":"6","status":"SUCCESS"',
            'errlog' => '"currency":"MDL","terminalId":"' . H_T_VIC . '"}', 'nowhere' => H_PAYER)),
    ));
    // A log line whose own text holds a word exception texts are cut at (here in the payment id) keeps its
    // tail, the order ID with it: only exception texts are cut at such words.
    $s = $base; $s['debug'] = false; $s['payments'] = array(H_P_WORD); $s['api'] = array(H_P_WORD => h_api(H_P_WORD, 'SUCCESS', 1.00, H_T_VIC, 5));
    $c['log_line_with_sql_word_keeps_order_id'] = array($s, h_result(H_P_WORD, 'SUCCESS', 150.75, H_T_VIC, 5), null, array(200, 'pending', array(H_P_WORD),
        'received but not applied (terminal, order, amount or currency differ)', null, true,
        array('log' => 'payment ' . H_P_WORD . ' is not confirmed by MIA POS as a successful payment of order ID 5', 'errlog' => 'payment ' . H_P_WORD . ' is not confirmed')));
    $s = $base; $s['debug'] = false; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'FAILED', 150.75, H_T_VIC, 5));
    $c['api_failed_logged_debug_off'] = array($s, $vic, null, array(200, 'pending', array(H_P_VIC), null, null, true,
        array('no_note' => true, 'log' => 'as FAILED', 'errlog' => 'as FAILED')));
    // A field MIA POS does not sign (it may have added one): logged with debug off, the field name is not.
    // CS-Cart writes it to the PHP error log: the request is not authenticated, so no row in the shop's
    // database log.
    $r = $vic; $r['HARNESS_MARK_FIELD'] = 'HARNESS_MARK_VALUE'; $s = $base; $s['debug'] = false;
    $c['unsigned_field_logged_debug_off'] = array($s, $r, null, array(
        'cscart' => array(400, 'pending', array(), null, null, false, array('errlog' => 'not signed by MIA POS', 'no_log' => array('not signed by MIA POS', 'HARNESS_MARK'))),
        'opencart' => array(400, 'pending', array(), null, null, false, array('log' => 'not signed by MIA POS', 'no_log' => 'HARNESS_MARK')),
    ));
    // 5. A failed public key fetch is not repeated for 60 s, so a flood without a cached key does not become a
    // flood of API calls.
    $s = $base; $s['key_failed_ago'] = 10;
    $c['key_fetch_failed_recently_not_repeated'] = array($s, $vic, null, array(503, 'pending', array(), null, null, true, array('key_calls' => 0)));
    $s = $base; $s['key_failed_ago'] = 120;
    $c['key_fetch_failed_long_ago_fetched'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, false, array('key_calls' => 1, 'cache' => 'right')));
    $s = $base; $s['key_down'] = true;
    $c['key_fetch_failure_recorded'] = array($s, $vic, null, array(503, 'pending', array(), null, null, true, array('key_calls' => 1, 'key_failed' => true)));

    // Two payments of the order succeed. Request A (the earlier payment) is completing the order:
    // the order is already in the paid status when request B (the current payment) reads it to route the
    // callback, but A still holds the order lock. B must not answer from that read: it asks the API, waits
    // for the lock, finds the order paid by A and leaves one staff note and an error in the log.
    $s = $twoOk; $s['status'] = 'paid'; $s['lock'] = 'concurrent_paid'; $s['concurrent_payer'] = H_P_OLD; $s['debug'] = false;
    $c['interleave_current_payment_while_earlier_completes'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC),
        'payment ' . H_P_VIC . ' received but not applied (order already paid by payment ' . H_P_OLD . ', possible double payment)', null, true,
        array('notes_count' => 1, 'log' => 'possible double payment', 'errlog' => 'possible double payment')));
    $s = $twoOk; $s['status'] = 'paid'; $s['lock'] = 'concurrent_paid'; $s['concurrent_payer'] = H_P_VIC; $s['debug'] = false;
    $c['interleave_earlier_payment_while_current_completes'] = array($s, $old, null, array(200, 'paid', array(H_P_OLD),
        'payment ' . H_P_OLD . ' received but not applied (order already paid by payment ' . H_P_VIC . ', possible double payment)', null, true,
        array('notes_count' => 1, 'log' => 'possible double payment', 'errlog' => 'possible double payment')));
    // The shop fails after the status change (a mail that cannot be sent): the order is paid and names its
    // paying payment, the error is logged, 500 so MIA POS retries (the retry is current_payment_success_repeat_after_it_paid).
    $s = $base; $s['throw_after_status'] = true; $s['debug'] = false;
    $c['exception_after_status_change'] = array($s, $vic, null, array(500, 'paid', array(H_P_VIC), null, null, false,
        array('marker' => H_P_VIC, 'marker_first' => true, 'no_note' => true, 'log' => 'processing error', 'errlog' => 'processing error')));
    // The same with a mail error that names the buyer's address: the address reaches no log (checked for
    // every case), the rest of the error text does.
    $s = $base; $s['mail_error'] = H_MAIL_ERROR; $s['debug'] = false;
    $c['mail_error_address_not_logged'] = array($s, $vic, null, array(500, 'paid', array(H_P_VIC), null, null, false,
        array('marker' => H_P_VIC, 'no_note' => true, 'log' => 'MIA POS will retry: RCPT TO not accepted from <[e-mail]>')));
    // The shop fails while it sets the paid status, before anything is saved: the order still waits for
    // payment and keeps the record of its paying payment it had (none), 500 so MIA POS retries.
    $s = $base; $s['throw_before_status'] = true; $s['debug'] = false;
    $c['exception_before_status_change'] = array($s, $vic, null, array(500, 'pending', array(H_P_VIC), null, null, true,
        array('marker' => '', 'no_note' => true, 'log' => 'processing error')));
    $s = $twoOk; $s['throw_before_status'] = true; $s['paid_by'] = H_P_VIC; $s['status'] = 'pending'; $s['debug'] = false;
    $c['exception_before_status_change_keeps_old_record'] = array($s, $old, null, array(500, 'pending', array(H_P_OLD), null, null, true,
        array('marker' => H_P_VIC, 'no_note' => true, 'log' => 'processing error')));
    // CS-Cart: putting the earlier record back fails as well: that failure is logged, and the error that
    // stopped the status change is the one the callback answers and logs. The record of this payment stays.
    $s = $base; $s['throw_before_status'] = true; $s['restore_fails'] = true; $s['debug'] = false;
    $c['exception_before_status_change_restore_fails'] = array($s, $vic, null, array(
        'cscart' => array(500, 'pending', array(H_P_VIC), null, null, true, array('marker' => H_P_VIC, 'no_note' => true,
            'log' => 'processing error, MIA POS will retry: HARNESS: a hook failed before the status change',
            'errlog' => 'could not be put back: HARNESS_RESTORE_DETAIL')),
        'opencart' => null,
    ));
    // A database exception while the callback completes the order (its text holds the statement, in the
    // shop's form or in a driver's plain one): a 500, so MIA POS retries, and the log gets the error without
    // the statement.
    foreach (array('exception', 'plain') as $kind) {
        $s = $base; $s['db_error'] = $kind; $s['debug'] = false;
        $c['callback_database_' . $kind . '_statement_not_logged'] = array($s, $vic, null, array(500, 'pending', array(H_P_VIC), null, null, true,
            array('no_note' => true, 'log' => 'HARNESS_SQL_DETAIL')));
    }
    // The log fails for every entry, and the callback fails: still a 500, so MIA POS retries; the entry and the
    // log failure go to the PHP error log. CS-Cart fails at its first entry already, before the API is asked.
    $s = $base; $s['throw_before_status'] = true; $s['log_fails'] = true; $s['debug'] = false;
    $x = array('marker' => '', 'no_note' => true, 'php_errlog' => 'a log entry could not be written: HARNESS_LOG_DETAIL');
    $c['callback_log_fails_still_500'] = array($s, $vic, null, array(
        'opencart' => array(500, 'pending', array(H_P_VIC), null, null, true, $x),
        'cscart' => array(500, 'pending', array(), null, null, true, $x),
    ));
    // CS-Cart: its first two entries are written, then the log fails while the callback's error is handled.
    $s['log_fails'] = 2;
    $c['callback_log_fails_from_error_handling'] = array($s, $vic, null, array(
        'cscart' => array(500, 'pending', array(H_P_VIC), null, null, true, $x),
        'opencart' => null,
    ));
    // OpenCart: a module without API settings fails every callback: logged whatever the log settings.
    $s = $base; $s['sdk_missing'] = true; $s['debug'] = false;
    $c['sdk_not_configured_logged_debug_off'] = array($s, $vic, null, array(
        'opencart' => array(500, 'pending', array(), null, null, true, array('log' => 'SDK is not configured')),
        'cscart' => array(200, 'paid', array(H_P_VIC)),
    ));
    $s = $twoOk; $s['throw_after_status'] = true; $s['debug'] = false;
    $c['exception_after_status_change_earlier_payment'] = array($s, $old, null, array(500, 'paid', array(H_P_OLD), null, null, false,
        array('marker' => H_P_OLD, 'marker_first' => true, 'no_note' => true, 'log' => 'processing error', 'errlog' => 'processing error')));
    // Callbacks MIA POS sends again (503) are logged with debug off.
    $s = $base; $s['api'] = 'down'; $s['debug'] = false;
    $c['api_unreachable_logged_debug_off'] = array($s, $vic, null, array(503, 'pending', array(H_P_VIC), null, null, true, array('log' => 'will retry')));
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'PENDING', 150.75, H_T_VIC, 5)); $s['debug'] = false;
    $c['api_not_finished_logged_debug_off'] = array($s, $vic, null, array(503, 'pending', array(H_P_VIC), null, null, true, array('log' => 'will retry')));
    // CS-Cart writes this line, about a request whose signature is not checked yet, to its database log only
    // with debug on, and always to the PHP error log.
    $s = $base; $s['key_down'] = true; $s['debug'] = false;
    $c['signature_check_unavailable_logged_debug_off'] = array($s, $vic, null, array(
        'cscart' => array(503, 'pending', array(), null, null, true, array('errlog' => 'will retry', 'no_log' => 'signature could not be checked')),
        'opencart' => array(503, 'pending', array(), null, null, true, array('log' => 'will retry')),
    ));
    // Requests refused before the signature is verified reach no log with debug off.
    $s = $base; $s['debug'] = false;
    $c['presignature_refusal_debug_off_not_logged'] = array($s, $vic, $exp, array(400, 'pending', array(), null, null, true,
        array('no_log' => array('callback received', 'invalid signature'))));
    // CS-Cart: the order was placed with a second payment method of the same terminal: the API is asked
    // with that method's settings; other settings than the first method's are a configuration error. MIA POS
    // retries the 500 for about two days only: a successful payment also gets a staff note on the order.
    $s = $base; $s['method'] = 'other_settings'; $s['debug'] = false;
    $c['order_method_with_other_api_settings'] = array($s, $vic, null, array(
        'cscart' => array(500, 'pending', array(), 'payment ' . H_P_VIC . ' received but not applied (API settings of the payment methods differ)', null, true,
            array('errlog' => 'different API settings', 'notes_count' => 1)),
        'opencart' => array(200, 'paid', array(H_P_VIC)),
    ));
    $c['order_method_with_other_api_settings_expired'] = array($s, $exp, null, array(
        'cscart' => array(500, 'pending', array(), null, null, true, array('errlog' => 'different API settings', 'no_note' => true)),
        'opencart' => array(200, 'failed', array()),
    ));
    $s = $base; $s['method'] = 'same_settings';
    $c['order_method_with_same_api_settings'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC)));
    // A line break in a value of a signed callback stays inside one log entry.
    $s = $base; $s['payments'] = array(); $s['debug'] = false;
    $c['signed_refusal_payment_id_with_line_break'] = array($s, h_result(H_P_VIC . "\nHARNESS_FAKE_ENTRY", 'SUCCESS', 150.75, H_T_VIC, 5), null, array(
        400, 'pending', array(), 'received but not applied (order has no MIA POS payment)', null, true, array('log_line_break_mark' => 'HARNESS_FAKE_ENTRY')));
    $odd = H_P_OLD . "\nHARNESS_FAKE_ENTRY";
    $s = $base; $s['api'] = array($odd => h_api($odd, 'SUCCESS', 150.75, H_T_VIC, 6)); $s['debug'] = false;
    $c['other_payment_id_with_line_break'] = array($s, h_result($odd, 'SUCCESS', 150.75, H_T_VIC, 5), null, array(
        'cscart' => array(200, 'pending', array($odd), null, null, true, array('log_line_break_mark' => 'HARNESS_FAKE_ENTRY', 'errlog' => 'not a payment of this shop')),
        'opencart' => array(400, 'pending', array(), 'received but not applied (payment not started for this order)', null, true, array('log_line_break_mark' => 'HARNESS_FAKE_ENTRY')),
    ));
    // OpenCart: entries sent to the customer are never read as the module's records: one quoting a
    // success note does not make a paid order "paid by this payment", one quoting a started payment does not
    // make a payment the order's.
    $s = $base; $s['status'] = 'paid';
    $s['buyer_comments'] = array('MIA POS Success, source callback: paymentId ' . H_P_VIC . ', status SUCCESS, amount 150.75, currency MDL, terminalId ' . H_T_VIC);
    $c['customer_entry_quotes_success_note'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC),
        'order already marked paid, no MIA POS payment recorded as paying it, possible double payment', null, true));
    $s = $base; $s['buyer_comments'] = array(sprintf('mia_payment_id: %s, redirect_salt: %s', H_P_UNK, h_token(8)));
    $c['customer_entry_quotes_started_payment'] = array($s, $unk, null, array(
        'opencart' => array(400, 'pending', array(), 'received but not applied (payment not started for this order)', null, true),
        'cscart' => array(200, 'pending', array(H_P_UNK)),
    ));
    // CS-Cart: paying empties the cart of a registered buyer only, read by that buyer.
    $s = $base; $s['guest'] = true;
    $c['guest_order_paid_no_cart_read'] = array($s, $vic, null, array(200, 'paid', array(H_P_VIC), null, null, false, array('cart_users' => array())));
    $c['registered_order_paid_buyer_cart_read'] = array($base, $vic, null, array(
        'cscart' => array(200, 'paid', array(H_P_VIC), null, null, false, array('cart_users' => array(1))),
        'opencart' => array(200, 'paid', array(H_P_VIC)),
    ));
    return $c;
}

/** Return cases that must look the same to the buyer. */
function h_neutral_redirect_cases($plugin)
{
    // A token that cannot be read gets the same answer. CS-Cart keeps the token of the latest payment only: the
    // return from an earlier payment with a token of its own (a version before 1.0.2) is one of them.
    $same = array('r_empty_token', 'r_wrong_token', 'r_token_not_a_string', 'r_unknown_order_same_answer', 'r_token_read_fails');
    return $plugin === 'cscart'
        ? array_merge($same, array('r_earlier_payment_expired', 'r_earlier_payment_success'))
        : $same;
}

/**
 * Returns stopped by a database outage, at the token read or at the order read after the token matched: the
 * buyer, who may have paid, gets one answer, the neutral "being processed" message, whole and identical (on
 * CS-Cart the English text, as its texts are read from the database).
 */
function h_outage_answer_cases()
{
    return array('r_database_down_at_token_debug_on', 'r_database_down_redirect_with_notice', 'r_database_persistent_redirect_with_notice');
}

/**
 * Returns stopped by a single error while the shop's texts can be read: the MIA POS API does not know the
 * payment or cannot be reached, the token cannot be read, or completing the order fails on a database or PHP
 * error. The buyer, who may have paid, gets one answer, the neutral "being processed" message, whole and
 * identical.
 */
function h_exception_answer_cases()
{
    return array('r_api_payment_not_found', 'r_api_unreachable', 'r_token_read_fails', 'r_order_update_fails_neutral_notice',
        'r_database_exception_text_not_shown', 'r_database_plain_text_not_shown', 'r_database_error_text_not_shown');
}

/**
 * Returns whose payment the API shows as successful and matching the order, but that do not complete it (see
 * h_redirect_cases()); a payment that does not match the order gets the verification error instead.
 */
function h_unapplied_success_cases()
{
    return array('r_order_update_fails_neutral_notice', 'r_order_closed_meanwhile_neutral_notice');
}

/**
 * Returns to the success URL whose payment the API shows as not successful, in progress or ended, and, for
 * OpenCart, no earlier payment of the order asked about completes it: the order is left to the callback (see
 * h_redirect_cases()). CS-Cart asks about the current payment only.
 */
function h_unconfirmed_success_cases($plugin)
{
    $cases = array('r_api_expired', 'r_api_pending', 'r_api_pending_order_failed_not_reopened', 'r_earlier_payment_expired',
        'r_earlier_paid_other_amount', 'r_earlier_paid_other_terminal', 'r_earlier_paid_beyond_the_newest_three',
        'r_earlier_api_error_stops_search', 'r_earlier_with_other_token_not_asked');
    return $plugin === 'cscart'
        ? array_merge($cases, array('r_earlier_paid_current_pending', 'r_earlier_paid_current_created', 'r_earlier_paid_current_failed'))
        : $cases;
}

/**
 * The answer to a return to the success URL whose payment $payId the API shows with $status, not successful:
 * the order keeps $orderStatus, no lock is taken, the buyer gets the neutral "being processed" message.
 */
function h_unconfirmed_success_answer($payId, $status, $orderStatus = 'pending')
{
    return array($orderStatus, array($payId), 'checkout', 'text_payment_processing', true,
        array('locks' => 0, 'log' => 'payment ' . $payId . ' of order ID 5 is ' . $status . ', order not changed, left to the callback'));
}

/**
 * Every return above that does not complete the order gets one answer across the lists: the token does not
 * match or cannot be read, an error stops the return, a successful payment that matches the order is not
 * applied, or the payment of a return to the success URL is not successful. OpenCart reads its texts from
 * files: a database outage gets the same answer too. CS-Cart reads them from the database: an outage gets the
 * English text, so h_outage_answer_cases() stays a list of its own there.
 */
function h_all_neutral_answer_cases($plugin)
{
    $all = array_merge(h_neutral_redirect_cases($plugin), h_exception_answer_cases(), h_unapplied_success_cases(),
        h_unconfirmed_success_cases($plugin), $plugin === 'opencart' ? h_outage_answer_cases() : array());
    return array_values(array_unique($all));
}

/**
 * The buyer's return. 'url': success (default) | fail, the URL returned to. 'token': current | earlier | a
 * literal | array. 'one_token': every payment of the order was saved with the order's one token
 * (h_saved_token()), except the payments whose indexes 'own_token' lists, saved with a token of their own;
 * 'token_secret': the secret key that token was computed with, before the shop's key changed to H_SECRET.
 * Expectation:
 * (status, api calls, page: success|checkout|failure, error message key without prefix or null, optional
 * no status change, optional extras); per plugin where they differ, null for a plugin the case does not
 * apply to.
 */
function h_redirect_cases()
{
    $okApi = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 5));
    $base = array('status' => 'pending', 'payments' => array(H_P_VIC), 'api' => $okApi, 'fail_update' => false, 'lock' => 'ok', 'mia_order' => true, 'order' => 5, 'token' => 'current', 'url' => 'success');
    $c = array();
    $c['r_genuine_success'] = array($base, array('paid', array(H_P_VIC), 'success', null));
    // A token that does not match: one neutral answer, "your payment is being processed" (CS-Cart also for the
    // token of an earlier payment of the order), also for an order that does not exist. Not "invalid
    // session, try again": a buyer who has paid would start a second payment.
    $neutral = array('pending', array(), 'checkout', 'text_payment_processing');
    $s = $base; $s['token'] = '';
    $c['r_empty_token'] = array($s, $neutral);
    $s = $base; $s['token'] = 'mia_656e0f1a2b3c4.12345678';
    $c['r_wrong_token'] = array($s, $neutral);
    $s = $base; $s['token'] = array(h_token(0));
    $c['r_token_not_a_string'] = array($s, $neutral);
    $s = $base; $s['order'] = 999;
    $c['r_unknown_order_same_answer'] = array($s, $neutral);
    // With debug off, a return with a token that does not match reaches no log.
    $s = $base; $s['token'] = 'mia_656e0f1a2b3c4.12345678'; $s['debug'] = false;
    $c['r_wrong_token_debug_off_not_logged'] = array($s, array('pending', array(), 'checkout', 'text_payment_processing', null, array('no_log' => 'token')));
    $s = $base; $s['mia_order'] = false;
    $c['r_order_of_other_payment_method'] = array($s, array('pending', array(), 'checkout', 'error_no_order'));
    // The API does not know the payment or cannot be reached: the token has matched, so the buyer, who may have
    // paid, gets the neutral "being processed" message, as on the other errors (h_exception_answer_cases()),
    // and the order is left to the callback.
    $apiError = array('pending', array(H_P_VIC), 'checkout', 'text_payment_processing', true, array('log' => 'could not be checked, order not changed'));
    $s = $base; $s['api'] = array();
    $c['r_api_payment_not_found'] = array($s, $apiError);
    $s = $base; $s['api'] = array(); $s['status'] = 'paid';
    $c['r_api_payment_not_found_order_paid'] = array($s, array('paid', array(), 'success', null));
    $s = $base; $s['api'] = 'down';
    $c['r_api_unreachable'] = array($s, $apiError);
    // The status call fails: the log has it whatever the log settings (CS-Cart: its PHP error log too).
    $s = $base; $s['api'] = 'down'; $s['debug'] = false;
    $c['r_api_unreachable_logged_always'] = array($s, array('pending', array(H_P_VIC), 'checkout', 'text_payment_processing', true,
        array('log' => 'could not be checked, order not changed: cURL error', 'errlog' => 'could not be checked, order not changed: cURL error')));
    $s = $base; $a = h_api(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 5); unset($a['status']); $s['api'] = array(H_P_VIC => $a);
    $c['r_api_answer_without_status'] = array($s, array('pending', array(H_P_VIC), 'checkout', 'error_payment_verification'));
    // OpenCart: the order total is in the shop's default currency (10.00), the payment in MDL at the order's rate
    // (195.00). The buyer's return completes the order for the payment of 195.00, not for one of 10.00.
    $conv = $base; $conv['order_total'] = '10.0000'; $conv['currency_value'] = '19.50000000';
    $s = $conv; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 195.00, H_T_VIC, 5));
    $c['r_converted_order_success'] = array($s, array('opencart' => array('paid', array(H_P_VIC), 'success', null), 'cscart' => null));
    $s = $conv; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 10.00, H_T_VIC, 5));
    $c['r_converted_order_total_in_default_currency'] = array($s, array('opencart' => array('pending', array(H_P_VIC), 'checkout', 'error_payment_verification', true,
        array('log' => 'does not match the order (differing: amount)')), 'cscart' => null));
    $s = $conv; $s['no_mdl_in_table'] = true; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 195.00, H_T_VIC, 5));
    $c['r_no_mdl_in_currency_table'] = array($s, array('opencart' => array('pending', array(H_P_VIC), 'checkout', 'error_payment_verification', true,
        array('log' => 'does not match the order (differing: amount)')), 'cscart' => null));
    $s = $base; $s['currency_value'] = '0';
    $c['r_order_without_rate'] =array($s, array('opencart' => array('pending', array(H_P_VIC), 'checkout', 'error_payment_verification', true,
        array('log' => 'does not match the order (differing: amount)')), 'cscart' => null));
    // The payment is not successful (yet): on the success URL the order is not changed and the buyer gets the
    // neutral "being processed" message (h_unconfirmed_success_cases()), the callback completes or fails the
    // order; the fail URL fails the order, or sets it to pending while the payment is in progress.
    $failed = array('opencart' => array('failed', array(H_P_VIC), 'failure', 'error_payment_failed'), 'cscart' => array('failed', array(H_P_VIC), 'checkout', 'payment_failed'));
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'EXPIRED', 150.75, H_T_VIC, 5));
    $c['r_api_expired'] = array($s, h_unconfirmed_success_answer(H_P_VIC, 'EXPIRED'));
    $s['url'] = 'fail';
    $c['r_fail_url_api_expired'] = array($s, $failed);
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'EXPIRED', 150.75, H_T_VIC, 5)); $s['status'] = 'paid';
    $c['r_api_expired_order_paid'] = array($s, array('paid', array(), 'success', null));
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'EXPIRED', 150.75, H_T_VIC, 5)); $s['status'] = 'cancelled';
    $c['r_api_expired_order_cancelled'] = array($s, array('cancelled', array(), 'checkout', 'error_payment_verification'));
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'PENDING', 150.75, H_T_VIC, 5));
    $c['r_api_pending'] = array($s, h_unconfirmed_success_answer(H_P_VIC, 'PENDING'));
    $s['url'] = 'fail';
    $c['r_fail_url_api_pending'] = array($s, array('pending', array(H_P_VIC), 'checkout', null));
    $s['url'] = 'success'; $s['status'] = 'failed';
    $c['r_api_pending_order_failed_not_reopened'] = array($s, h_unconfirmed_success_answer(H_P_VIC, 'PENDING', 'failed'));
    // The API shows the payment as successful for another amount, terminal or order: the callback refuses it
    // too, so the order does not complete by itself. The verification error, the order not changed, and with
    // debug off a line for the shop that names the payment, the order and the field that differs (CS-Cart: in
    // its PHP error log too); not the payer's data.
    $mismatch = 'URL: payment ' . H_P_VIC . ' of order ID 5 is successful in MIA POS but does not match the order (differing: ';
    // Case name => (amount, terminal, order) of the API answer, and the field that differs.
    $others = array(
        'amount' => array(1.00, H_T_VIC, 5, 'amount'),
        'terminal' => array(150.75, H_T_ATT, 5, 'terminalId'),
        'order' => array(150.75, H_T_VIC, 6, 'orderId'),
    );
    foreach ($others as $kind => $a) {
        $s = $base; $s['debug'] = false; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', $a[0], $a[1], $a[2]) + array('payerName' => H_PAYER));
        $line = $mismatch . $a[3] . '), order not changed; the shop must check the payment';
        $c['r_api_other_' . $kind] = array($s, array('pending', array(H_P_VIC), 'checkout', 'error_payment_verification', true,
            array('log' => $line, 'errlog' => $line, 'nowhere' => H_PAYER)));
    }
    // The API shows the payment as successful, but the order is not completed otherwise (the status cannot be
    // changed, or the order was closed meanwhile): the buyer has paid, so not an error but the neutral "being
    // processed" message (h_unapplied_success_cases()); the order is not changed.
    // The status cannot be changed (an event handler of the shop blocks it, for one; the change is tried, the
    // order stays pending): the line that says so is written whatever the log settings. CS-Cart: the paying
    // payment recorded before is put back.
    $s = $base; $s['fail_update'] = true; $s['debug'] = false;
    $c['r_order_update_fails_neutral_notice'] = array($s, array(
        'cscart' => array('pending', array(H_P_VIC), 'checkout', 'text_payment_processing', false, array('marker' => '', 'log' => 'not applied (update_failed), order not changed')),
        'opencart' => array('pending', array(H_P_VIC), 'checkout', 'text_payment_processing', false, array('log' => 'could not be completed by payment ' . H_P_VIC)),
    ));
    $s = $base; $s['lock'] = 'concurrent_cancelled';
    $c['r_order_closed_meanwhile_neutral_notice'] = array($s, array('cancelled', array(H_P_VIC), 'checkout', 'text_payment_processing', true,
        array('log' => 'not applied (not_awaiting), order not changed')));
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'EXPIRED', 150.75, H_T_VIC, 6));
    $c['r_api_expired_other_order'] = array($s, array('pending', array(H_P_VIC), 'checkout', 'error_payment_verification'));
    $s = $base; $s['lock'] = 'busy';
    $c['r_lock_busy'] = array($s, array('pending', array(H_P_VIC), 'checkout', 'text_payment_processing'));
    // A shop that installed the CS-Cart addon before the message existed gets the English text, not the key.
    $s = $base; $s['lock'] = 'busy'; $s['lang_missing'] = true;
    $c['r_lock_busy_message_before_reinstall'] = array($s, array(
        'opencart' => array('pending', array(H_P_VIC), 'checkout', 'text_payment_processing'),
        'cscart' => array('pending', array(H_P_VIC), 'checkout', 'Your payment is being processed. The order status will be updated shortly.'),
    ));
    // A reload of the fail page: no second history entry, no second mail.
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'EXPIRED', 150.75, H_T_VIC, 5)); $s['status'] = 'failed'; $s['url'] = 'fail';
    $c['r_api_expired_order_already_failed'] = array($s, array(
        'opencart' => array('failed', array(H_P_VIC), 'failure', 'error_payment_failed', true, array('new_rows' => 0)),
        'cscart' => array('failed', array(H_P_VIC), 'checkout', 'payment_failed', true),
    ));
    // The order was marked paid meanwhile with no MIA POS payment recorded: a note, the neutral page.
    $s = $base; $s['lock'] = 'concurrent_paid';
    $c['r_concurrent_request_paid_it'] = array($s, array('paid', array(H_P_VIC), 'checkout', 'text_payment_processing', true,
        array('note' => 'order already marked paid, no MIA POS payment recorded as paying it, possible double payment', 'notes_count' => 1)));
    // The buyer returns from an earlier payment of the order with a token of its own, as versions before 1.0.2
    // gave each payment a random one (CS-Cart keeps only the latest token).
    $two = $base; $two['payments'] = array(H_P_OLD, H_P_VIC); $two['token'] = 'earlier';
    $s = $two; $s['api'] = array(H_P_OLD => h_api(H_P_OLD, 'EXPIRED', 150.75, H_T_VIC, 5), H_P_VIC => h_api(H_P_VIC, 'PENDING', 150.75, H_T_VIC, 5));
    $c['r_earlier_payment_expired'] = array($s, array('opencart' => h_unconfirmed_success_answer(H_P_OLD, 'EXPIRED'), 'cscart' => array('pending', array(), 'checkout', 'text_payment_processing')));
    $s['url'] = 'fail';
    $c['r_fail_url_earlier_payment_expired'] = array($s, array('opencart' => array('pending', array(H_P_OLD), 'checkout', null), 'cscart' => array('pending', array(), 'checkout', 'text_payment_processing')));
    $s = $two; $s['api'] = array(H_P_OLD => h_api(H_P_OLD, 'SUCCESS', 150.75, H_T_VIC, 5), H_P_VIC => h_api(H_P_VIC, 'PENDING', 150.75, H_T_VIC, 5));
    $c['r_earlier_payment_success'] = array($s, array('opencart' => array('paid', array(H_P_OLD), 'success', null, false, array('marker' => H_P_OLD)), 'cscart' => array('pending', array(), 'checkout', 'text_payment_processing')));
    // With one token per order, the link of an earlier payment carries the token of the current one: the return
    // checks the order's current (latest) payment, not the earlier one.
    $s = $two; $s['one_token'] = true;
    $s['api'] = array(H_P_OLD => h_api(H_P_OLD, 'EXPIRED', 150.75, H_T_VIC, 5), H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 5));
    $c['r_one_token_return_checks_current_payment'] = array($s, array('paid', array(H_P_VIC), 'success', null, false, array('marker' => H_P_VIC)));
    // The shop's secret key changed after the payments were started: the return is checked against the token
    // saved with them, not one computed from the new key, so it is still accepted and checks the current payment.
    $s['token_secret'] = 'harness-secret-before-change';
    $c['r_secret_changed_saved_token_still_accepted'] = array($s, array('paid', array(H_P_VIC), 'success', null, false, array('marker' => H_P_VIC)));
    // Two payments of the order were live and the buyer paid the earlier one, while the current one, which the
    // one token leads to, is in progress or ended. On the success URL OpenCart asks about the order's earlier
    // payments saved with the same token, newest first, and the paid one completes the order, as the earlier
    // payment's own token did before 1.0.2. CS-Cart keeps the current payment only: the order is not changed,
    // the buyer gets the neutral message and the callback of the paid payment completes the order. The fail URL
    // answers by the current payment as before.
    foreach (array('PENDING', 'CREATED', 'FAILED') as $status) {
        $s = $two; $s['one_token'] = true;
        $s['api'] = array(H_P_OLD => h_api(H_P_OLD, 'SUCCESS', 150.75, H_T_VIC, 5), H_P_VIC => h_api(H_P_VIC, $status, 150.75, H_T_VIC, 5));
        $c['r_earlier_paid_current_' . strtolower($status)] = array($s, array(
            'opencart' => array('paid', array(H_P_VIC, H_P_OLD), 'success', null, false, array('marker' => H_P_OLD)),
            'cscart' => h_unconfirmed_success_answer(H_P_VIC, $status),
        ));
        $s['url'] = 'fail';
        $c['r_fail_url_earlier_paid_current_' . strtolower($status)] = array($s, $status === 'FAILED' ? $failed : array('pending', array(H_P_VIC), 'checkout', null));
    }
    // The current payment is pending and none of the earlier payments asked about completes the order: an
    // earlier payment paid for another amount or terminal (a line for the shop in the log), an earlier payment
    // the API cannot answer for (the search stops there), a paid payment older than the newest three earlier
    // ones, or one saved with another token (never asked). The order is not changed, the buyer gets the neutral
    // message. A payment saved twice is asked about once.
    $pending = array(H_P_VIC => h_api(H_P_VIC, 'PENDING', 150.75, H_T_VIC, 5));
    $leftToCallback = h_unconfirmed_success_answer(H_P_VIC, 'PENDING');
    foreach (array('amount' => array(1.00, H_T_VIC, 'amount'), 'terminal' => array(150.75, H_T_ATT, 'terminalId')) as $kind => $a) {
        $s = $two; $s['one_token'] = true; $s['api'] = $pending + array(H_P_OLD => h_api(H_P_OLD, 'SUCCESS', $a[0], $a[1], 5));
        $c['r_earlier_paid_other_' . $kind] = array($s, array('cscart' => $leftToCallback, 'opencart' => array('pending', array(H_P_VIC, H_P_OLD), 'checkout', 'text_payment_processing', true,
            array('log' => 'payment ' . H_P_OLD . ' of order ID 5 is successful in MIA POS but does not match the order (differing: ' . $a[2] . ')'))));
    }
    $s = $base; $s['one_token'] = true; $s['payments'] = array(H_P_UNK, H_P_OLD, H_P_VIC); $s['api'] = $pending + array(H_P_UNK => h_api(H_P_UNK, 'SUCCESS', 150.75, H_T_VIC, 5));
    $c['r_earlier_api_error_stops_search'] = array($s, array('cscart' => $leftToCallback, 'opencart' => array('pending', array(H_P_VIC, H_P_OLD), 'checkout', 'text_payment_processing', true,
        array('locks' => 0, 'log' => 'status of earlier payment ' . H_P_OLD . ' for order ID 5 could not be checked, order not changed'))));
    $s = $base; $s['one_token'] = true; $s['payments'] = array(H_P_UNK, H_P_ATT, H_P_NEW, H_P_OLD, H_P_VIC);
    $s['api'] = $pending + array(H_P_OLD => h_api(H_P_OLD, 'EXPIRED', 150.75, H_T_VIC, 5), H_P_NEW => h_api(H_P_NEW, 'PENDING', 150.75, H_T_VIC, 5),
        H_P_ATT => h_api(H_P_ATT, 'CREATED', 150.75, H_T_VIC, 5), H_P_UNK => h_api(H_P_UNK, 'SUCCESS', 150.75, H_T_VIC, 5));
    $c['r_earlier_paid_beyond_the_newest_three'] = array($s, array('cscart' => $leftToCallback, 'opencart' => array('pending', array(H_P_VIC, H_P_OLD, H_P_NEW, H_P_ATT), 'checkout', 'text_payment_processing', true, array('locks' => 0))));
    $s['payments'] = array(H_P_UNK, H_P_OLD, H_P_OLD, H_P_OLD, H_P_VIC);
    $c['r_earlier_saved_twice_asked_once'] = array($s, array('cscart' => $leftToCallback, 'opencart' => array('paid', array(H_P_VIC, H_P_OLD, H_P_UNK), 'success', null, false, array('marker' => H_P_UNK))));
    $s = $two; $s['token'] = 'current'; $s['one_token'] = true; $s['own_token'] = array(0); $s['api'] = $pending + array(H_P_OLD => h_api(H_P_OLD, 'SUCCESS', 150.75, H_T_VIC, 5));
    $c['r_earlier_with_other_token_not_asked'] = array($s, array('cscart' => $leftToCallback, 'opencart' => array('pending', array(H_P_VIC), 'checkout', 'text_payment_processing', true, array('locks' => 0))));
    // The buyer returns from the current payment while another payment of the order has just paid
    // it (both QRs paid): a staff note on the possible double payment, an error in the log, the neutral
    // "being processed" page. Extras (index 5) as for callbacks.
    $s = $base; $s['payments'] = array(H_P_OLD, H_P_VIC); $s['lock'] = 'concurrent_paid'; $s['concurrent_payer'] = H_P_OLD; $s['debug'] = false;
    $c['r_paid_by_other_payment_meanwhile'] = array($s, array('paid', array(H_P_VIC), 'checkout', 'text_payment_processing', true,
        array('note' => 'possible double payment', 'notes_count' => 1, 'log' => 'possible double payment', 'errlog' => 'possible double payment')));
    $s = $base; $s['lock'] = 'concurrent_paid'; $s['concurrent_payer'] = H_P_VIC;
    $c['r_paid_by_same_payment_meanwhile'] = array($s, array('paid', array(H_P_VIC), 'success', null, true, array('no_note' => true)));
    // A database exception (its text holds the SQL statement, in the shop's form or in a driver's plain one)
    // or a PHP TypeError while the return completes the order: the buyer and the order history get no error
    // text, the detail goes to the log without the statement, the order lock is released and the order, still
    // waiting for payment, is left to the callback: the neutral "being processed" message.
    foreach (array('exception', 'plain', 'error') as $kind) {
        $s = $base; $s['db_error'] = $kind; $s['debug'] = false;
        $x = array('no_text' => 'HARNESS_SQL_DETAIL', 'log' => 'HARNESS_SQL_DETAIL', 'released' => true, 'marker' => '');
        $c['r_database_' . $kind . '_text_not_shown'] = array($s, array(
            'cscart' => array('pending', array(H_P_VIC), 'checkout', 'text_payment_processing', true, $x + array('errlog' => 'HARNESS_SQL_DETAIL')),
            'opencart' => array('pending', array(H_P_VIC), 'checkout', 'text_payment_processing', true, $x + array('new_rows' => 0)),
        ));
    }
    // The token cannot be read (the database fails): nothing about the order is read, and the buyer, who may
    // have paid, gets the neutral "being processed" message, the answer of a token that does not match.
    $s = $base; $s['db_error'] = 'token_read'; $s['debug'] = false;
    $x = array('no_text' => 'HARNESS_SQL_DETAIL');
    $c['r_token_read_fails'] = array($s, array(
        'cscart' => array('pending', array(), 'checkout', 'text_payment_processing', true,
            $x + array('log' => 'could not be checked: HARNESS_SQL_DETAIL Too many connections (1040) (SQL statement not logged)')),
        'opencart' => array('pending', array(), 'checkout', 'text_payment_processing', true,
            $x + array('locks' => 0, 'log' => 'could not be checked: Error: HARNESS_SQL_DETAIL Too many connections Error No: 1040 (SQL statement not logged)')),
    ));
    // The database goes down while the return completes the order, after the order lock is taken, and stays
    // down (db_error down and persistent): the order cannot be read again, so the buyer is sent to the checkout
    // with the neutral "being processed" message (no error: a buyer who has paid may pay again; see
    // h_outage_answer_cases()), nothing shows or logs the statement, no lock is left held, and the order is
    // left to the callback. CS-Cart reads its texts and writes its log through the database as well: the buyer
    // gets the English text, the entries go to the PHP error log.
    foreach (array('down', 'persistent') as $kind) {
        $s = $base; $s['db_error'] = $kind; $s['debug'] = false;
        $x = array('no_text' => 'HARNESS', 'released' => true, 'marker' => '');
        $c['r_database_' . $kind . '_redirect_with_notice'] = array($s, array(
            'cscart' => array('pending', array(H_P_VIC), 'checkout', 'Your payment is being processed. The order status will be updated shortly.', true, $x + array(
                'redirect_url' => 'checkout.checkout', 'php_errlog' => 'the return for order ID 5 failed, order left to the callback: HARNESS_SQL_DETAIL')),
            'opencart' => array('pending', array(H_P_VIC), 'checkout', 'text_payment_processing', true, $x + array(
                'redirect_url' => 'checkout/checkout', 'new_rows' => 0, 'log' => 'the return for order ID 5 failed, order left to the callback: Error: HARNESS_SQL_DETAIL')),
        ));
    }
    // The database is down when the buyer returns (from the token read on), with debug logging on: the token
    // cannot be checked, nothing about the order is read, and the buyer gets the neutral "being processed"
    // message, as when the order cannot be read. CS-Cart: the English text, and the debug entry on the token,
    // which its log cannot take, goes to the PHP error log as a log failure.
    $s = $base; $s['db_error'] = 'down_at_token'; $s['debug'] = true;
    $x = array('no_text' => 'HARNESS', 'locks' => 0);
    $c['r_database_down_at_token_debug_on'] = array($s, array(
        'cscart' => array('pending', array(), 'checkout', 'Your payment is being processed. The order status will be updated shortly.', true, $x + array(
            'redirect_url' => 'checkout.checkout', 'php_errlog' => 'could not be checked: HARNESS_SQL_DETAIL')),
        'opencart' => array('pending', array(), 'checkout', 'text_payment_processing', true, $x + array(
            'redirect_url' => 'checkout/checkout', 'log' => 'could not be checked: Error: HARNESS_SQL_DETAIL')),
    ));
    // Of the API answer, the logs (CS-Cart's event log included) keep the identifiers and the fields compared
    // with the order only, not the data of the payer the API may send: on the return that pays (success URL),
    // fails or re-opens the order (fail URL), with debug logging on.
    $payer = array('payerName' => H_PAYER, 'payerIban' => H_PAYER . '_IBAN');
    $x = array('log' => 'Payment status response: {"paymentId":"' . H_P_VIC . '","orderId":"5","status":"', 'nowhere' => H_PAYER);
    $s = $base; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 5) + $payer);
    $c['r_paid_api_answer_logged_without_payer'] = array($s, array('paid', array(H_P_VIC), 'success', null, false, $x));
    $s = $base; $s['url'] = 'fail'; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'EXPIRED', 150.75, H_T_VIC, 5) + $payer);
    $c['r_expired_api_answer_logged_without_payer'] = array($s, array(
        'opencart' => array('failed', array(H_P_VIC), 'failure', 'error_payment_failed', false, $x),
        'cscart' => array('failed', array(H_P_VIC), 'checkout', 'payment_failed', false, $x),
    ));
    $s = $base; $s['url'] = 'fail'; $s['status'] = 'failed'; $s['api'] = array(H_P_VIC => h_api(H_P_VIC, 'PENDING', 150.75, H_T_VIC, 5) + $payer);
    $c['r_pending_api_answer_logged_without_payer'] = array($s, array('pending', array(H_P_VIC), 'checkout', null, false, $x));
    // The order is paid, then an error stops the return (a mail that cannot be sent): the success page.
    $s = $base; $s['throw_after_status'] = true; $s['debug'] = false;
    $c['r_error_after_status_change_success_page'] = array($s, array('paid', array(H_P_VIC), 'success', null, false, array('no_text' => 'HARNESS',
        'log' => 'the order mail could not be sent', 'released' => true, 'marker' => H_P_VIC)));
    // The same with a mail error that names the buyer's address: the address reaches no log (checked for every
    // case), the rest of the error text does.
    $s = $base; $s['mail_error'] = H_MAIL_ERROR; $s['debug'] = false;
    $c['r_mail_error_address_not_logged'] = array($s, array('paid', array(H_P_VIC), 'success', null, false, array('no_text' => 'RCPT',
        'log' => 'order left to the callback: RCPT TO not accepted from <[e-mail]>', 'released' => true, 'marker' => H_P_VIC)));
    // The log fails for every entry, and the return fails: the buyer still gets the neutral message only, and
    // the entry goes to the PHP error log. CS-Cart fails at its first entry already, before the API is asked.
    $s = $base; $s['db_error'] = 'error'; $s['log_fails'] = true; $s['debug'] = false;
    $x = array('no_text' => 'HARNESS', 'php_errlog' => 'a log entry could not be written: HARNESS_LOG_DETAIL', 'marker' => '');
    $c['r_log_fails_in_error_handling'] = array($s, array(
        'opencart' => array('pending', array(H_P_VIC), 'checkout', 'text_payment_processing', true, $x + array('released' => true)),
        'cscart' => array('pending', array(), 'checkout', 'text_payment_processing', true, $x + array('locks' => 0)),
    ));
    // CS-Cart: its first two entries are written, then the log fails while the return's error is handled.
    $s['log_fails'] = 2;
    $c['r_log_fails_from_error_handling'] = array($s, array(
        'cscart' => array('pending', array(H_P_VIC), 'checkout', 'text_payment_processing', true, $x + array('released' => true)),
        'opencart' => null,
    ));
    return $c;
}

function h_redirect_case($name)
{
    $cases = h_redirect_cases();
    if (!isset($cases[$name])) {
        fwrite(STDERR, "unknown redirect case $name\n");
        exit(2);
    }
    $state = $cases[$name][0];
    $n = count($state['payments']);
    if ($state['token'] === 'current') {
        $token = h_saved_token($state, $n - 1);
    } elseif ($state['token'] === 'earlier') {
        $token = h_saved_token($state, 0);
    } else {
        $token = $state['token'];
    }
    return array($state, array('orderId' => (string)$state['order'], 'salt' => $token));
}

/** The expectation for the plugin: its own when the case has one per plugin, null when it does not apply. */
function h_plugin_expect($e, $plugin)
{
    return array_key_exists($plugin, $e) ? $e[$plugin] : $e;
}

function h_pay_expect($name, $plugin)
{
    $cases = h_pay_cases();
    return h_plugin_expect($cases[$name][1], $plugin);
}

function h_redirect_expect($name, $plugin)
{
    $cases = h_redirect_cases();
    return h_plugin_expect($cases[$name][1], $plugin);
}

/**
 * Payment start for order 5 (CS-Cart processPaymentRequest, OpenCart pay()). 'create': throw (default) | ok |
 * error_with_details (the API error text holds a URL and a marker) | error_echoing_urls (the API error text
 * holds the success and fail URLs of the request). 'order': the order the payment starts for, instead of 5.
 * 'secret': the shop's secret key, instead of H_SECRET. 'one_token': as in h_redirect_cases(). Expectation:
 * (status, createPayment calls, optional extras, see h_extras_ok()); per plugin where they differ, null for a
 * plugin the case does not apply to.
 */
function h_pay_cases()
{
    $base = array('status' => 'pending', 'payments' => array(H_P_VIC), 'api' => array(), 'fail_update' => false);
    $c = array();
    $s = $base; $s['status'] = 'paid';
    $c['p_paid_order_gets_no_new_payment'] = array($s, array('paid', 0));
    $c['p_pending_order_starts_payment'] = array($base, array('pending', 1));
    $s = $base; $s['status'] = 'shipped';
    $c['p_shipped_order_gets_no_new_payment'] = array($s, array('shipped', 0));
    $s = $base; $s['status'] = 'cancelled';
    $c['p_cancelled_order_gets_no_new_payment'] = array($s, array('cancelled', 0));
    $s = $base; $s['status'] = 'failed';
    $c['p_failed_order_starts_payment'] = array($s, array('failed', 1));
    $s = $base; $s['status'] = 'new';
    $c['p_new_order_starts_payment'] = array($s, array('new', 1));
    $s = $base; $s['create'] = 'ok';
    $c['p_payment_created_and_saved'] = array($s, array('pending', 1, array('recorded' => true)));
    // 2. A callback of an earlier payment pays the order while the new payment is being created: the order is
    // read again under its lock, stays paid, and the new payment is not saved.
    $s = $base; $s['create'] = 'ok'; $s['lock'] = 'concurrent_paid';
    $c['p_repay_races_callback_order_stays_paid'] = array($s, array('paid', 1, array('recorded' => false, 'no_changes' => true)));
    // The buyer is asked to try again; the order lock is not waited for a second time.
    $s = $base; $s['create'] = 'ok'; $s['lock'] = 'busy';
    $c['p_repay_order_busy_payment_not_saved'] = array($s, array('pending', 1, array('recorded' => false, 'no_changes' => true, 'shown' => 'error_order_busy', 'locks' => 1)));
    // 3. The API error text (URL, cURL error) reaches the log only, not the buyer or the order history.
    $s = $base; $s['create'] = 'error_with_details'; $s['debug'] = false;
    $c['p_api_error_text_not_shown'] = array($s, array('pending', 1, array('recorded' => false, 'no_text' => 'HARNESS_API_DETAIL', 'log' => 'HARNESS_API_DETAIL')));
    // The API error echoes the success and fail URLs, which carry the return token: the token reaches no log,
    // the rest of the text does.
    $s = $base; $s['create'] = 'error_echoing_urls';
    $c['p_api_error_echoing_return_url_token_not_logged'] = array($s, array('pending', 1, array('recorded' => false, 'token_nowhere' => true,
        'log' => 'salt=[token]')));
    // OpenCart: no payment for an order placed with another payment method (CS-Cart runs the
    // add-on only for the orders of its own payment methods).
    $s = $base; $s['mia_order'] = false;
    $c['p_order_of_other_method_gets_no_payment'] = array($s, array('opencart' => array('pending', 0, array('shown' => 'error_invalid_session')), 'cscart' => array('pending', 1)));
    // A database exception (its text holds the SQL statement, in the shop's form or in a driver's plain one),
    // or a PHP TypeError, while the payment starts under the order lock: the buyer (and the OpenCart order
    // history) get one fixed text of the module, the detail goes to the log without the statement, and the
    // order lock is released. CS-Cart: the exceptions come from saving the payment, the TypeError from the
    // status change after it; OpenCart: all from the first order history entry.
    foreach (array('exception', 'plain', 'error') as $kind) {
        $s = $base; $s['create'] = 'ok'; $s['db_error'] = $kind; $s['debug'] = false;
        $x = array('no_text' => 'HARNESS_SQL_DETAIL', 'log' => 'HARNESS_SQL_DETAIL', 'shown' => 'error_payment_start', 'released' => true);
        $c['p_database_' . $kind . '_text_not_shown'] = array($s, array(
            'opencart' => array('pending', 1, $x + array('recorded' => false)),
            'cscart' => array('pending', 1, $x + array('recorded' => $kind === 'error', 'errlog' => 'HARNESS_SQL_DETAIL')),
        ));
    }
    // The log fails for every entry, and the database exception is handled: the buyer still gets the fixed
    // text. CS-Cart fails at its first entry already, before the payment is created.
    $s = $base; $s['create'] = 'ok'; $s['db_error'] = 'exception'; $s['log_fails'] = true; $s['debug'] = false;
    $x = array('no_text' => 'HARNESS', 'shown' => 'error_payment_start', 'recorded' => false,
        'php_errlog' => 'a log entry could not be written: HARNESS_LOG_DETAIL');
    $c['p_log_fails_in_error_handling'] = array($s, array(
        'opencart' => array('pending', 1, $x + array('released' => true)),
        'cscart' => array('pending', 0, $x + array('locks' => 0)),
    ));
    // CS-Cart: its first entry is written, then the log fails while the database exception is handled.
    $s['log_fails'] = 1;
    $c['p_log_fails_from_error_handling'] = array($s, array(
        'cscart' => array('pending', 1, $x + array('released' => true)),
        'opencart' => null,
    ));
    // The database goes down while the payment starts, after the order lock is taken, and stays down (see
    // 'db_error' down and persistent at h_cases()). The buyer still gets the failure page with the fixed text,
    // nothing shows or logs the statement, and no order lock is left held. OpenCart: the note on the failed
    // start cannot be added, and taking its lock fails too when the connection is lost. CS-Cart reads its
    // texts and writes its log through the database as well: the buyer gets the English text, the entries go
    // to the PHP error log.
    foreach (array('down' => 1, 'persistent' => 2) as $kind => $ocLocks) {
        $s = $base; $s['create'] = 'ok'; $s['db_error'] = $kind; $s['debug'] = false;
        $x = array('no_text' => 'HARNESS', 'recorded' => false, 'released' => true);
        $c['p_database_' . $kind . '_failure_page'] = array($s, array(
            'opencart' => array('pending', 1, $x + array('shown' => 'error_payment_start', 'redirect_url' => 'checkout/failure', 'locks' => $ocLocks,
                'log' => 'the note on the failed payment start could not be added: Error: HARNESS_SQL_DETAIL')),
            'cscart' => array('pending', 1, $x + array('shown' => 'The payment could not be started', 'redirect_url' => 'checkout.checkout', 'locks' => 1,
                'php_errlog' => 'could not be started: HARNESS_SQL_DETAIL')),
        ));
    }
    // A buyer error (a text of the module) while the log fails: the buyer gets that text, the entry goes to
    // the PHP error log. CS-Cart logs it as an event; OpenCart, with debug on, fails at its first log entry
    // already, before the buyer error, and gives the fixed text. With the first entry written, OpenCart logs
    // the buyer error with debug on only, and that entry fails.
    $s = $base; $s['status'] = 'paid'; $s['log_fails'] = true;
    $c['p_buyer_error_log_fails'] = array($s, array(
        'cscart' => array('paid', 0, array('shown' => 'error_invalid_session', 'php_errlog' => 'a log entry could not be written: HARNESS_LOG_DETAIL')),
        'opencart' => array('paid', 0, array('shown' => 'error_payment_start', 'php_errlog' => 'a log entry could not be written: HARNESS_LOG_DETAIL')),
    ));
    $s = $base; $s['status'] = 'paid'; $s['log_fails'] = 1;
    $c['p_buyer_error_log_fails_after_first'] = array($s, array(
        'opencart' => array('paid', 0, array('shown' => 'error_invalid_session', 'php_errlog' => '; entry: Payment error for order ID: 5 - error_invalid_session')),
        'cscart' => array('paid', 0, array('shown' => 'error_invalid_session')),
    ));
    // CS-Cart: starting the payment does not rebuild the order from a cart, for a guest neither.
    $s = $base; $s['create'] = 'ok'; $s['guest'] = true;
    $c['p_guest_order_not_rebuilt_from_cart'] = array($s, array('pending', 1, array('recorded' => true, 'rebuilds' => 0)));
    $s = $base; $s['create'] = 'ok';
    $c['p_order_not_rebuilt_from_cart'] = array($s, array('pending', 1, array('recorded' => true, 'rebuilds' => 0)));
    // One return token per order, the HMAC of h_return_token(): pressing "Pay" again for the order sends the same
    // request (h_pay_pairs()), which MIA POS answers with the earlier payment while it can still be paid. The
    // first press for a new order, the next one while the order waits for that payment (the same payment comes
    // back); another order and another secret key give other tokens.
    $token = h_return_token(H_T_VIC, 5, H_SECRET);
    $s = $base; $s['status'] = 'new'; $s['payments'] = array(); $s['create'] = 'ok';
    $c['p_order_started'] = array($s, array('pending', 1, array('recorded' => true, 'return_token' => $token)));
    $s = $base; $s['payments'] = array(H_P_NEW); $s['one_token'] = true; $s['create'] = 'ok';
    $c['p_order_started_again'] = array($s, array('pending', 1, array('recorded' => true, 'return_token' => $token)));
    $s = $base; $s['status'] = 'new'; $s['payments'] = array(); $s['create'] = 'ok'; $s['order'] = 6;
    $c['p_other_order_started'] = array($s, array('pending', 1, array('recorded' => true, 'return_token' => h_return_token(H_T_VIC, 6, H_SECRET))));
    $s = $base; $s['status'] = 'new'; $s['payments'] = array(); $s['create'] = 'ok'; $s['secret'] = 'harness-other-secret';
    $c['p_order_started_with_other_secret'] = array($s, array('pending', 1, array('recorded' => true,
        'return_token' => h_return_token(H_T_VIC, 5, 'harness-other-secret'))));
    // OpenCart: the order total is in the shop's default currency; the payment is created in MDL, the total times
    // the rate saved with the order, rounded to two decimals ('create_amount').
    foreach (array(
        'p_amount_converted_at_order_rate' => array('10.0000', '19.50000000', 195.00),
        'p_amount_converted_rounded_to_cents' => array('3.3333', '1.5', 5.00),
        'p_amount_in_default_mdl_unchanged' => array('150.7500', '1.00000000', 150.75),
    ) as $name => $a) {
        $s = $base; $s['create'] = 'ok'; $s['order_total'] = $a[0]; $s['currency_value'] = $a[1];
        $c[$name] = array($s, array('opencart' => array('pending', 1, array('recorded' => true, 'create_amount' => $a[2])), 'cscart' => null));
    }
    // An order without a usable rate (zero, empty, not a number, negative) starts no payment: the current rate of the
    // currency table is not taken instead.
    foreach (array('zero' => '0', 'empty' => '', 'text' => 'abc', 'negative' => '-1.5') as $kind => $rate) {
        $s = $base; $s['create'] = 'ok'; $s['currency_value'] = $rate;
        $c['p_order_without_rate_' . $kind . '_no_payment'] = array($s, array('opencart' => array('pending', 0, array('shown' => 'error_currency_not_supported',
            'recorded' => false, 'no_changes' => true, 'log' => 'no usable MDL amount')), 'cscart' => null));
    }
    // No payment starts either when MDL is not in the shop's currency table (the order has a rate of 19.5), or when
    // the order is in another currency than MDL (EUR at rate 1).
    $s = $base; $s['create'] = 'ok'; $s['order_total'] = '10.0000'; $s['currency_value'] = '19.50000000'; $s['no_mdl_in_table'] = true;
    $c['p_no_mdl_in_currency_table_no_payment'] = array($s, array('opencart' => array('pending', 0, array('shown' => 'error_currency_not_supported',
        'recorded' => false, 'no_changes' => true, 'log' => 'no usable MDL amount')), 'cscart' => null));
    $s = $base; $s['create'] = 'ok'; $s['order_total'] = '10.0000'; $s['currency_value'] = '1.00000000'; $s['order_currency'] = 'EUR';
    $c['p_order_in_other_currency_no_payment'] = array($s, array('opencart' => array('pending', 0, array('shown' => 'error_currency_not_supported',
        'recorded' => false, 'no_changes' => true, 'log' => 'no usable MDL amount')), 'cscart' => null));
    // Without the secret key no payment starts, and the buyer gets a text of the module (CS-Cart: not
    // configured; OpenCart: its API client is not set up without the key).
    $s = $base; $s['create'] = 'ok'; $s['secret'] = '';
    $c['p_no_secret_key_no_payment'] = array($s, array(
        'cscart' => array('pending', 0, array('shown' => 'error_configuration', 'recorded' => false, 'no_changes' => true)),
        'opencart' => array('pending', 0, array('shown' => 'error_sdk_initialization', 'recorded' => false, 'no_changes' => true)),
    ));
    return $c;
}

/**
 * Pairs of payment starts of h_pay_cases(), each run in a PHP process of its own, as two presses of "Pay" are
 * two requests: [case, case, true when their createPayment requests must be the same, every field, or false
 * when the return tokens of their success and fail URLs must differ]. run_plugin.php compares the first
 * createPayment request of each case.
 */
function h_pay_pairs()
{
    return array(
        'p_pair_same_order_same_request' => array('p_order_started', 'p_order_started_again', true),
        'p_pair_other_order_other_token' => array('p_order_started', 'p_other_order_started', false),
        'p_pair_other_secret_other_token' => array('p_order_started', 'p_order_started_with_other_secret', false),
    );
}

/** Genuine results as ecomm-svc sends them (JSON numbers as Jackson writes them), for the sign-string identity check. */
function h_sign_vectors()
{
    $v = array();
    foreach (array('100', '100.5', '100.50', '0.01', '1234567.89') as $amount) {
        foreach (array(false, true) as $swift) {
            $json = '{"terminalId":"' . H_T_VIC . '","orderId":"5","paymentId":"' . H_P_VIC . '","status":"SUCCESS","amount":' . $amount
                . ',"currency":"MDL","paymentType":"qr","paymentDate":"' . H_DATE . '"'
                . ($swift ? ',"swiftMessageId":"MSG-0001","swiftPayerBank":"MICBMD2X"' : '') . '}';
            $v['amount ' . $amount . ($swift ? ' with swift' : ' no swift')] = json_decode($json, true);
        }
    }
    return $v;
}

/**
 * The test data of the MIA POS signature guide (mia-pay-ecomm-integration, docs/en/signature-verification.md,
 * version 2 of 30.11.2026, section 9): a public key made only for that guide (TEST ONLY, used nowhere else), a
 * callback body exactly as sent and the string MIA POS signed for it. Copied from the guide, not computed here:
 * a module that builds the string differently from MIA POS fails contract_test.php.
 */
function h_doc_vector()
{
    return array(
        'public_key' => 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAg4KwfZRagKequQRYafbzOyzlvdcjJyWdMl/f2wHmC41UJ9hqBoIP61mPViaAaToZsbG1EUlL1Ro9EtvarBVRFm48jf6+uW2+2bu2eH37l+awbUydiS0s4/rTT88Blk5mSMm0Eyv+0Eni/IIhhPJMW9T7fATzlg51RixqxA14hUz3RXhJC25eKvBgjQL/rJlMOMGQm5CyaZA94ymk8K84qz10Y2lA7IPszSk9BWzyBCa9WVvuTa9Cq/bKgLRStOh7r4DglSj+cHF/jOQKcG8IWE9E2CDVupOE0TdesfYn7fU6XsTotirSUYAe5KWcnejTpgx2dtNKI/FiB7Uf22ioIQIDAQAB',
        'body' => '{"result":{"terminalId":"YOUR_TERMINAL_ID","orderId":"ORD-1001","paymentId":"5f0c2b9e-3c1d-4d3e-9a51-0b6f7c2d8e10","status":"SUCCESS","amount":50.00,"currency":"MDL","paymentType":"qr","paymentDate":"2026-10-25T09:00:00","swiftMessageId":"FT26298XYZ01","swiftPayerBank":"AGRNMD2X"},"signature":"P/TaAy92eWHyqrSTLIdNEhQfXn2zi4+nFjrFz4FXPkHulG5hHazNl6CMi03Qm4bNlq3riw8xTRM5O7MuZHgh8OSkiemu6hEVNrDn2SpXNbENJtNqTd3lYUkxygUFNNXnggb4uSURQXtjB79NfD5rusLOxiN5MUTpir5JRNPiPl5ZfK5BawYjiJx8KLj90Lym3LSuh9O4IGZomhmK/j9sPuJEvnnXxnzbs6lH+MoB9HCsZGvG1ae01RDeKCz7wImQyveqr14svanEGXIFqMzgMdMbCAjrPzlSMsB5Ulx1nJZpmBuz3Q+XsX3zqMo6v2HduYjV/tpTJ8ruUhEJmiM4Jg=="}',
        'string' => '50.00;MDL;ORD-1001;2026-10-25T09:00:00;5f0c2b9e-3c1d-4d3e-9a51-0b6f7c2d8e10;qr;SUCCESS;FT26298XYZ01;AGRNMD2X;YOUR_TERMINAL_ID',
    );
}

/**
 * The guide's callback body, then the same body with one character of its result object changed, for each
 * character of it: [name => raw body]. A digit becomes the next digit, a letter the same letter in the other
 * case, any other character an 'x'.
 */
function h_contract_bodies()
{
    $vector = h_doc_vector();
    $body = $vector['body'];
    $start = strpos($body, '{', 1);
    $end = strpos($body, '},"signature"') + 1;
    $bodies = array('published' => $body);
    for ($i = $start; $i < $end; $i++) {
        $char = $body[$i];
        if (ctype_digit($char)) {
            $other = (string)(((int)$char + 1) % 10);
        } elseif (ctype_alpha($char)) {
            $other = ctype_upper($char) ? strtolower($char) : strtoupper($char);
        } else {
            $other = 'x';
        }
        $bodies["char $i $char>$other"] = substr_replace($body, $other, $i, 1);
    }
    return $bodies;
}

/**
 * For each field of a genuine result: the result with one character in the middle of that field's value
 * replaced with ';' (a one-character value gets ';' appended). [case name => result]
 */
function h_semicolon_cases(array $genuine)
{
    $cases = array();
    foreach ($genuine as $field => $value) {
        $text = (string)$value;
        $result = $genuine;
        $result[$field] = strlen($text) > 1 ? substr_replace($text, ';', intdiv(strlen($text), 2), 1) : $text . ';';
        $cases['semicolon_in_' . $field] = $result;
    }
    return $cases;
}

/** Callback cases refused before the signature is verified: all answer 400 with the same body. */
function h_presignature_cases()
{
    $swift = h_result(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 5) + array('swiftMessageId' => 'MSG-0001', 'swiftPayerBank' => 'MICBMD2X');
    return array_merge(array_keys(h_semicolon_cases($swift)), array(
        'other_merchant_genuine_callback', 'forgery_semicolon_resplit', 'forgery_extra_fields', 'other_merchant_expired',
        'bad_signature', 'unknown_order_foreign_terminal', 'unknown_order_own_terminal_bad_signature', 'signature_not_a_string',
        'log_of_long_body_with_control_chars', 'missing_currency_signed', 'empty_currency_signed', 'null_amount_signed',
        'key_young_not_refetched', 'bad_signature_refetches_once', 'bad_signature_young_key_no_fetch',
        'unverified_value_not_logged', 'unsigned_field_name_not_logged', 'invalid_json_refused', 'bad_structure_refused',
        'signature_with_junk_character',
    ));
}

/**
 * One GET_LOCK in the harness, by the scenario's lock mode: [locked (0|1), whether another request paid the
 * order while this one waited for the lock].
 */
function h_lock_attempt(array &$H)
{
    $H['locks']++;
    $n = $H['locks'];
    $mode = $H['lock'];
    if ($mode === 'busy' || ($mode === 'busy_after_first' && $n > 1) || (!empty($H['note_lock_busy']) && $n > 1)) {
        return array(0, false);
    }
    return array(1, $mode === 'concurrent_paid' || ($mode === 'paid_on_second' && $n === 2));
}

function h_case($name)
{
    $cases = h_cases();
    if (!isset($cases[$name])) {
        fwrite(STDERR, "unknown case $name\n");
        exit(2);
    }
    list($state, $body, $signedFrom) = $cases[$name];
    if (isset($state['raw_body'])) {
        return array($state, $state['raw_body']);
    }
    if ($signedFrom === 'junk') {
        // The genuine signature with a character outside the base64 alphabet inserted.
        $sig = h_sign($body);
        return array($state, json_encode(array('result' => $body, 'signature' => substr($sig, 0, 10) . '*' . substr($sig, 10))));
    }
    $sig = $signedFrom === 'array' ? array(h_sign($body)) : h_sign($signedFrom === null ? $body : $signedFrom);
    return array($state, json_encode(array('result' => $body, 'signature' => $sig)));
}

function h_expect($name, $plugin)
{
    $cases = h_cases();
    return h_plugin_expect($cases[$name][3], $plugin);
}
