<?php
// Runs one scenario through the real OpenCart catalog controller with a stubbed OpenCart registry, order
// model, database and API client: a callback (callback(), php://input carries the body), a buyer's return
// (r_* cases, success() or fail()), a payment start (p_* cases, pay()), for case __sign__ the sign strings
// of h_sign_vectors(), or for case __contract__ what the module makes of the bodies of h_contract_bodies().
// Usage: php opencart_case.php <module tree> <case> <out json>
require __DIR__ . '/common.php';

$pluginDir = $argv[1];
$caseName = $argv[2];
$outFile = $argv[3];

$isSign = $caseName === '__sign__';
$isContract = $caseName === '__contract__';
$isRedirect = strpos($caseName, 'r_') === 0;
$isPay = strpos($caseName, 'p_') === 0;
$query = array();
if ($isPay) {
    $pc = h_pay_cases();
    $state = $pc[$caseName][0];
    $body = '';
} elseif ($isSign || $isContract) {
    $state = array('status' => 'pending', 'payments' => array(), 'api' => array(), 'fail_update' => false);
    $body = '';
} elseif ($isRedirect) {
    list($state, $query) = h_redirect_case($caseName);
    $body = '';
} else {
    list($state, $body) = h_case($caseName);
}
$GLOBALS['H_BODY'] = $body;

/** A success note as the module writes it when a payment completes the order (a staff note, notify false). */
function h_success_note($payId)
{
    return 'MIA POS Success, source callback: paymentId ' . $payId . ', status SUCCESS, amount 150.75, currency MDL, terminalId ' . H_T_VIC;
}

$STATUS = array('pending' => 1, 'paid' => 2, 'failed' => 10, 'cancelled' => 7, 'shipped' => 3, 'new' => 0);
// Order history rows: 'preset' rows were there before the request (or another request wrote them) and are
// not the request's own; 'added' rows the request wrote; 'changed' rows changed the order status.
$history = array();
$hid = 0;
foreach ($state['payments'] as $i => $p) {
    $history[] = array('id' => ++$hid, 'comment' => sprintf('mia_payment_id: %s, redirect_salt: %s', $p, h_saved_token($state, $i)), 'status' => 1, 'notify' => false, 'preset' => true);
}
if (isset($state['junk_history'])) {
    $history[] = array('id' => ++$hid, 'comment' => $state['junk_history'], 'status' => 1, 'notify' => false, 'preset' => true);
}
// Entries sent to the customer that another extension or the staff wrote.
foreach (isset($state['buyer_comments']) ? $state['buyer_comments'] : array() as $comment) {
    $history[] = array('id' => ++$hid, 'comment' => $comment, 'status' => 1, 'notify' => true, 'preset' => true);
}
if (isset($state['stale_payer'])) {
    // A success note of a completion whose status change did not hold: the order stayed waiting for payment.
    $history[] = array('id' => ++$hid, 'comment' => h_success_note($state['stale_payer']), 'status' => 1, 'notify' => false, 'preset' => true);
}
if (isset($state['paid_by'])) {
    // Versions before 1.0.1 sent the customer the success entry with the raw API answer.
    $legacy = !empty($state['paid_note_legacy']);
    $paidNote = $legacy
        ? 'Source callback, Success mia_payment_info: ' . json_encode(h_api($state['paid_by'], 'SUCCESS', 150.75, H_T_VIC, 5), JSON_PRETTY_PRINT)
        : h_success_note($state['paid_by']);
    $history[] = array('id' => ++$hid, 'comment' => $paidNote, 'status' => 2, 'notify' => $legacy, 'preset' => true);
}
foreach (isset($state['notes']) ? $state['notes'] : array() as $note) {
    $history[] = array('id' => ++$hid, 'comment' => $note, 'status' => $STATUS[$state['status']], 'notify' => false, 'preset' => false);
}
$cacheKey = 'mia_pos_public_key.' . md5('https://ecomm.invalid');
$failedKey = 'mia_pos_public_key_failed.' . md5('https://ecomm.invalid');
$GLOBALS['H'] = array(
    'status' => $STATUS[$state['status']],
    'history' => $history,
    'api' => $state['api'],
    'fail_update' => $state['fail_update'],
    'throw_after_status' => !empty($state['throw_after_status']),
    'mail_error' => isset($state['mail_error']) ? $state['mail_error'] : null,
    'throw_before_status' => !empty($state['throw_before_status']),
    'sdk_missing' => !empty($state['sdk_missing']),
    'db_error' => isset($state['db_error']) ? $state['db_error'] : null,
    // Log entries written before the log fails (null: it does not fail).
    'log_fails' => !isset($state['log_fails']) || $state['log_fails'] === false ? null : ($state['log_fails'] === true ? 0 : (int)$state['log_fails']),
    'log_writes' => 0,
    'outage' => false,
    'key_down' => !empty($state['key_down']),
    'lock' => isset($state['lock']) ? $state['lock'] : 'ok',
    'mia_order' => !isset($state['mia_order']) || $state['mia_order'],
    // The terminal of the module's settings.
    'terminal' => isset($state['terminal']) ? $state['terminal'] : H_T_VIC,
    'api_calls' => array(),
    'status_changes' => array(),
    'notes' => array(),
    'redirect' => null,
    'locks' => 0,
    'held' => 0,
    'log' => array(),
    'create_calls' => 0,
    'key_calls' => 0,
    'lock_names' => array(),
    'debug' => !isset($state['debug']) || $state['debug'],
    'cache' => isset($state['key_cache']) ? array($cacheKey => h_cache_entry($state['key_cache'])) : array(),
    'concurrent_payer' => isset($state['concurrent_payer']) ? $state['concurrent_payer'] : null,
    'note_lock_busy' => !empty($state['note_lock_busy']),
    'create' => isset($state['create']) ? $state['create'] : 'throw',
    // The order's total (in the shop's default currency) and the exchange rate saved with the order.
    'order_total' => isset($state['order_total']) ? $state['order_total'] : '150.7500',
    'currency_value' => isset($state['currency_value']) ? $state['currency_value'] : '1.00000000',
    // The currency of the order (MDL unless the scenario says otherwise) and whether MDL is in the shop's currency table.
    'order_currency' => isset($state['order_currency']) ? $state['order_currency'] : 'MDL',
    'no_mdl_in_table' => !empty($state['no_mdl_in_table']),
    // The shop's order: 5, or the order of a payment start scenario with 'order'.
    'order' => $isPay && isset($state['order']) ? (int)$state['order'] : 5,
    // The shop's secret key.
    'secret' => isset($state['secret']) ? $state['secret'] : H_SECRET,
    // The createPayment requests (the API client stub).
    'create_payloads' => array(),
);
if ($isContract) {
    // The guide's test key, as if fetched from MIA POS a moment ago: signatures are checked with it, and one that
    // does not match does not make the module fetch the key again.
    $vector = h_doc_vector();
    $GLOBALS['H']['cache'][$cacheKey] = array('key' => $vector['public_key'], 'fetched_at' => time());
}
if (isset($state['key_failed_ago'])) {
    $GLOBALS['H']['cache'][$failedKey] = time() - $state['key_failed_ago'];
}
// The PHP error log, read back by h_finish(): where the module writes a log entry its own log cannot take.
$GLOBALS['H_ERRLOG'] = tempnam(sys_get_temp_dir(), 'herr');
ini_set('log_errors', '1');
ini_set('error_log', $GLOBALS['H_ERRLOG']);
$GLOBALS['H_CACHE_KEY'] = $cacheKey;
$GLOBALS['H_FAILED_KEY'] = $failedKey;
$GLOBALS['H_STATUS'] = $STATUS;

class H_InputStream
{
    public $context;
    private $data = '';
    private $pos = 0;

    public function stream_open($path, $mode, $options, &$opened)
    {
        if ($path !== 'php://input') {
            return false;
        }
        $this->data = $GLOBALS['H_BODY'];
        return true;
    }

    public function stream_read($count)
    {
        $chunk = substr($this->data, $this->pos, $count);
        $this->pos += strlen($chunk);
        return $chunk === false ? '' : $chunk;
    }

    public function stream_eof()
    {
        return $this->pos >= strlen($this->data);
    }

    public function stream_stat()
    {
        return array();
    }
}

class Registry
{
    private $data = array();
    public function get($k) { return isset($this->data[$k]) ? $this->data[$k] : null; }
    public function set($k, $v) { $this->data[$k] = $v; }
}

abstract class Controller
{
    protected $registry;
    public function __construct($registry) { $this->registry = $registry; }
    public function __get($k) { return $this->registry->get($k); }
    public function __set($k, $v) { $this->registry->set($k, $v); }
}

class Log
{
    public function __construct($f) {}

    /** Scenario 'log_fails': the log file cannot be written, for every entry or every entry after the first ones. */
    public function write($m)
    {
        $H = &$GLOBALS['H'];
        if ($H['log_fails'] !== null && ++$H['log_writes'] > $H['log_fails']) {
            throw new Exception('HARNESS_LOG_DETAIL fopen(/var/www/storage/logs/mia_pos_pay.log): Failed to open stream: Permission denied');
        }
        $GLOBALS['H']['log'][] = $m;
    }
}

class H_Config
{
    private $v;
    public function __construct()
    {
        $this->v = array(
            'payment_mia_base_url' => 'https://ecomm.invalid', 'payment_mia_merchant_id' => 'm1',
            'payment_mia_secret_key' => $GLOBALS['H']['sdk_missing'] ? '' : $GLOBALS['H']['secret'], 'payment_mia_terminal_id' => $GLOBALS['H']['terminal'],
            'payment_mia_order_pending_status_id' => '1', 'payment_mia_order_success_status_id' => '2',
            'payment_mia_order_fail_status_id' => '10', 'payment_mia_debug' => $GLOBALS['H']['debug'] ? '1' : '0',
            // The shop's processing and complete statuses (OpenCart keeps them as lists of ids).
            'config_processing_status' => array('5', '1', '2', '12', '3'), 'config_complete_status' => array('5', '3'),
        );
    }
    public function get($k) { return isset($this->v[$k]) ? $this->v[$k] : null; }
}

class H_Loader
{
    private $registry;
    public function __construct($r) { $this->registry = $r; }
    public function model($m) { $this->registry->set('model_' . str_replace('/', '_', $m), new H_OrderModel()); }
    public function language($l) {}
}

class H_Language
{
    // The one text the controller formats with a message: keep the placeholder, so the message shows.
    public function get($k) { return $k === 'text_payment_failed' ? 'text_payment_failed: %s' : $k; }
}

/**
 * Scenarios db_error down and persistent: once the outage has begun, every database call fails; GET_LOCK and
 * RELEASE_LOCK ($isLock) only when the connection is lost (down).
 */
function h_outage($isLock = false)
{
    $H = $GLOBALS['H'];
    if ($H['outage'] && (!$isLock || $H['db_error'] === 'down')) {
        throw new Exception(h_db_error_text('opencart', 'HARNESS_SQL_DETAIL MySQL server has gone away', 2006, true));
    }
}

class H_OrderModel
{
    public function getOrder($id)
    {
        h_outage();
        if ((int)$id !== $GLOBALS['H']['order']) {
            return false;
        }
        return array('order_id' => (string)$GLOBALS['H']['order'], 'order_status_id' => (string)$GLOBALS['H']['status'], 'total' => $GLOBALS['H']['order_total'], 'currency_code' => $GLOBALS['H']['order_currency'],
            'currency_value' => $GLOBALS['H']['currency_value'],
            'payment_code' => $GLOBALS['H']['mia_order'] ? 'mia' : 'cod', 'payment_firstname' => 'A', 'payment_lastname' => 'B',
            'telephone' => '+37369000000', 'email' => 'a@example.invalid');
    }

    /**
     * As OpenCart 3 does it: the order status and the history row are saved, then the customer is mailed (a
     * mail that cannot be sent throws after both are saved).
     */
    public function addOrderHistory($id, $status, $comment = '', $notify = false)
    {
        h_outage();
        $H = &$GLOBALS['H'];
        if ($H['db_error'] === 'down' || $H['db_error'] === 'persistent') {
            // The outage begins (with the connection, MySQL drops the named locks).
            $H['outage'] = true;
            if ($H['db_error'] === 'down') {
                $H['held'] = 0;
            }
            h_outage();
        }
        if (in_array($H['db_error'], array('exception', 'plain', 'error'), true)) {
            // An error before anything is saved: a database error, whose text holds the SQL statement (as the
            // mysqli driver words it, or a driver's plain form), or a PHP TypeError.
            $kind = $H['db_error'];
            $H['db_error'] = null;
            if ($kind === 'error') {
                throw new TypeError("HARNESS_SQL_DETAIL addOrderHistory(): Argument #2 must be of type int, called in /var/www/shop/catalog/model/checkout/order.php");
            }
            throw new Exception(h_db_error_text($kind === 'plain' ? 'plain' : 'opencart', "HARNESS_SQL_DETAIL Duplicate entry '7' for key 'PRIMARY'", 1062));
        }
        if ($H['throw_before_status'] && (string)$status === '2') {
            // The shop fails before anything is saved (an extension's event, for one).
            $H['throw_before_status'] = false;
            throw new Exception('HARNESS: an event failed before the status change');
        }
        $changed = (string)$status !== (string)$H['status'];
        $H['history'][] = array('id' => count($H['history']) + 1, 'comment' => $comment, 'status' => $status, 'notify' => (bool)$notify,
            'preset' => false, 'added' => true, 'changed' => $changed && !$H['fail_update']);
        if ($changed) {
            $H['status_changes'][] = array($H['status'], $status);
        } else {
            $H['notes'][] = $comment;
        }
        if (!$H['fail_update']) {
            $H['status'] = (int)$status;
        }
        if ($changed && $H['throw_after_status'] && (int)$status === 2) {
            $H['throw_after_status'] = false;
            throw new Exception('HARNESS: the order mail could not be sent');
        }
        if ($notify && $H['mail_error'] !== null) {
            // The entry is saved, then the mail to the customer fails with this text.
            $text = $H['mail_error'];
            $H['mail_error'] = null;
            throw new Exception($text);
        }
    }
}

/**
 * As OpenCart's Cart\Currency::format() with $format false: the number times the rate, rounded to the currency's
 * decimal places; an empty rate is replaced by the current one from the currency table (here 17, not 1, so that
 * a module that passes an empty rate shows); a currency that is not in the table is converted with the given rate
 * to two decimal places. has() is as OpenCart's: whether the currency is in the table; a scenario with
 * 'no_mdl_in_table' has a table without MDL.
 */
class H_Currency
{
    private $table = array('MDL' => array('value' => 17.0, 'decimal_place' => 2));

    public function __construct()
    {
        if ($GLOBALS['H']['no_mdl_in_table']) {
            unset($this->table['MDL']);
        }
    }

    public function has($currency)
    {
        return isset($this->table[$currency]);
    }

    public function format($number, $currency, $value = '', $format = true)
    {
        if (!isset($this->table[$currency])) {
            // As OpenCart: a currency that is not in the table has two decimal places, and only a given rate converts.
            return $value ? round((float)$number * $value, 2) : $number;
        }
        if (!$value) {
            $value = $this->table[$currency]['value'];
        }
        return round((float)$number * $value, (int)$this->table[$currency]['decimal_place']);
    }
}

class H_Response
{
    public function redirect($url) { $GLOBALS['H']['redirect'] = $url; }
}

class H_Url
{
    public function link($route, $args = '', $secure = false) { return $route; }
}

class H_Session
{
    public $data = array();
}

class H_Request
{
    public $get = array();
}

class H_Cache
{
    public function get($key) { return isset($GLOBALS['H']['cache'][$key]) ? $GLOBALS['H']['cache'][$key] : false; }
    public function set($key, $value) { $GLOBALS['H']['cache'][$key] = $value; }
}

/** The payment id of a row the module writes when a payment completes the order, or null. */
function h_paying_id_of_row($h, $notifyFiltered)
{
    $c = $h['comment'];
    if (strpos($c, 'MIA POS Success, source ') === 0 && (!$notifyFiltered || !$h['notify'])) {
        return preg_match('/: paymentId ([A-Za-z0-9._+-]+)/', $c, $m) ? $m[1] : '';
    }
    if (strpos($c, 'Source ') === 0 && strpos($c, 'Success mia_payment_info: ') !== false && (!$notifyFiltered || $h['notify'])) {
        $data = json_decode(substr($c, strpos($c, 'Success mia_payment_info: ') + 26), true);
        return is_array($data) && isset($data['paymentId']) ? (string)$data['paymentId'] : '';
    }
    return null;
}

/**
 * The order_history queries of the module, emulated by what their SQL asks for: the LIKE patterns and, when
 * the SQL has them, the notify conditions.
 */
class H_DB
{
    public function escape($value)
    {
        return addslashes((string)$value);
    }

    private function result(array $rows)
    {
        return (object)array('rows' => $rows, 'row' => $rows ? $rows[0] : array(), 'num_rows' => count($rows));
    }

    public function query($sql)
    {
        h_outage(strpos($sql, 'GET_LOCK') !== false || strpos($sql, 'RELEASE_LOCK') !== false);
        if ($GLOBALS['H']['db_error'] === 'down_at_token' && strpos($sql, "LIKE 'mia_payment_id: %'") !== false) {
            // Scenario db_error down_at_token: the connection is lost at the return's token read (then as down).
            $GLOBALS['H']['db_error'] = 'down';
            $GLOBALS['H']['outage'] = true;
            $GLOBALS['H']['held'] = 0;
            h_outage();
        }
        if ($GLOBALS['H']['db_error'] === 'token_read' && strpos($sql, "LIKE 'mia_payment_id: %'") !== false) {
            // Scenario db_error token_read: the payments started for the order (with their tokens) cannot be read.
            $GLOBALS['H']['db_error'] = null;
            throw new Exception(h_db_error_text('opencart', 'HARNESS_SQL_DETAIL Too many connections', 1040));
        }
        if (preg_match("/(GET_LOCK|RELEASE_LOCK)\\('((?:[^'\\\\]|\\\\.)*)'/", $sql, $m)) {
            $GLOBALS['H']['lock_names'][] = stripslashes($m[2]);
        }
        if (strpos($sql, 'COUNT(*)') !== false) {
            $total = 0;
            if (preg_match("/order_id = '5' AND comment = '((?:[^'\\\\]|\\\\.)*)'/", $sql, $m)) {
                foreach ($GLOBALS['H']['history'] as $h) {
                    if ($h['comment'] === stripslashes($m[1])) {
                        $total++;
                    }
                }
            }
            return $this->result(array(array('total' => $total)));
        }
        if (strpos($sql, 'GET_LOCK') !== false) {
            list($locked, $paidMeanwhile) = h_lock_attempt($GLOBALS['H']);
            $GLOBALS['H']['held'] += $locked;
            if ($locked && $GLOBALS['H']['lock'] === 'concurrent_cancelled') {
                // The staff cancelled the order while this request waited for the lock.
                $GLOBALS['H']['status'] = 7;
            }
            if ($paidMeanwhile) {
                // Another request completed the order while this one waited for the lock; a payment that paid
                // it leaves its success note, as the module writes it.
                $GLOBALS['H']['status'] = 2;
                if ($GLOBALS['H']['concurrent_payer'] !== null) {
                    $GLOBALS['H']['history'][] = array('id' => count($GLOBALS['H']['history']) + 1, 'status' => 2, 'notify' => false, 'preset' => true,
                        'comment' => h_success_note($GLOBALS['H']['concurrent_payer']));
                    $GLOBALS['H']['concurrent_payer'] = null;
                }
            }
            return $this->result(array(array('locked' => $locked)));
        }
        if (strpos($sql, 'RELEASE_LOCK') !== false) {
            $GLOBALS['H']['held']--;
            return $this->result(array(array('released' => 1)));
        }
        if (!preg_match("/order_id = '(\\d+)'/", $sql, $m) || (int)$m[1] !== 5) {
            return $this->result(array());
        }
        $rows = array();
        $paidNotes = strpos($sql, "LIKE 'MIA POS Success, source %'") !== false;
        $notifyFiltered = strpos($sql, "notify = '0'") !== false;
        foreach ($GLOBALS['H']['history'] as $h) {
            if ($paidNotes) {
                $take = h_paying_id_of_row($h, $notifyFiltered) !== null;
            } elseif (strpos($sql, "LIKE 'mia_payment_id: %'") !== false) {
                $take = strpos($h['comment'], 'mia_payment_id: ') === 0 && (!$notifyFiltered || !$h['notify']);
            } else {
                $take = strpos($h['comment'], 'mia_payment_id') !== false;
            }
            if ($take) {
                $rows[] = array('comment' => $h['comment']);
            }
        }
        if (strpos($sql, 'order_history_id DESC') !== false) {
            $rows = array_reverse($rows);
        }
        return $this->result($rows);
    }
}

/** The payment the order history records as the one that paid the order (the latest such row), or ''. */
function h_marker($history)
{
    $marker = '';
    foreach ($history as $h) {
        $id = h_paying_id_of_row($h, true);
        if ($id !== null) {
            $marker = $id;
        }
    }
    return $marker;
}

/** Whether the row that set the paid status is the module's staff note naming the payment (null: no such row). */
function h_marker_first($history)
{
    foreach ($history as $h) {
        if (!empty($h['changed']) && (int)$h['status'] === 2) {
            return strpos($h['comment'], 'MIA POS Success, source ') === 0 && !$h['notify'];
        }
    }
    return null;
}

function h_finish()
{
    if ($GLOBALS['isSign'] || $GLOBALS['isContract']) {
        return;
    }
    $body = ob_get_contents();
    $err = error_get_last();
    $H = $GLOBALS['H'];
    register_shutdown_function(function () { @unlink($GLOBALS['H_ERRLOG']); });
    $neutral = array_search((int)$H['status'], $GLOBALS['H_STATUS'], true);
    $staff = array();
    $customer = array();
    $added = 0;
    // The return tokens of the payments the request saved.
    $savedTokens = array();
    foreach ($H['history'] as $h) {
        if (!empty($h['added'])) {
            $added++;
            if (preg_match('/^mia_payment_id: \S+, redirect_salt: (\S+)$/', $h['comment'], $m)) {
                $savedTokens[] = $m[1];
            }
        }
        if (!empty($h['preset'])) {
            continue;
        }
        if ($h['notify']) {
            $customer[] = $h['comment'];
        } else {
            $staff[] = $h['comment'];
        }
    }
    $cache = isset($H['cache'][$GLOBALS['H_CACHE_KEY']]) ? $H['cache'][$GLOBALS['H_CACHE_KEY']] : null;
    $cacheKey = null;
    if (is_array($cache) && isset($cache['key'])) {
        $right = h_keys();
        $cacheKey = $cache['key'] === $right['pub_b64'] ? 'right' : 'other';
    }
    $session = $GLOBALS['registry']->get('session');
    file_put_contents($GLOBALS['outFile'], json_encode(array(
        'code' => http_response_code() === false ? 200 : http_response_code(), // unset = 200 on a real server
        'body' => $body,
        'status' => $neutral,
        'api_calls' => $H['api_calls'],
        'status_changes' => $H['status_changes'],
        'notes' => implode(' | ', $H['notes']),
        'logs' => $H['log'],
        'create_calls' => $H['create_calls'],
        'key_calls' => $H['key_calls'],
        'locks' => $H['locks'],
        'held' => $H['held'],
        'lock_names' => $H['lock_names'],
        'staff_notes' => implode("\n", $staff),
        'customer_notes' => $customer,
        'notify_types' => array(),
        'cache' => $cacheKey,
        'errlog' => (string)@file_get_contents($GLOBALS['H_ERRLOG']),
        'key_failed' => isset($H['cache'][$GLOBALS['H_FAILED_KEY']]),
        'marker' => h_marker($H['history']),
        'marker_first' => h_marker_first($H['history']),
        'new_rows' => $added,
        'cart_users' => array(),
        'start_token' => isset($H['start_token']) ? $H['start_token'] : '',
        'create_payloads' => $H['create_payloads'],
        'saved_tokens' => $savedTokens,
        'rebuilds' => 0,
        'recorded' => strpos(json_encode($H['history']), 'mia_payment_id: ' . H_P_NEW) !== false,
        'notify' => array(),
        'lang_params' => array(),
        'page' => $H['redirect'] === null ? null : str_replace('checkout/', '', $H['redirect']),
        'redirect_url' => $H['redirect'],
        'error_key' => isset($session->data['error']) ? $session->data['error'] : null,
        'error' => $err && in_array($err['type'], array(E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR), true) ? $err['message'] : null,
    )));
}
register_shutdown_function('h_finish');

$registry = new Registry();
$registry->set('config', new H_Config());
$registry->set('load', new H_Loader($registry));
$registry->set('language', new H_Language());
$registry->set('db', new H_DB());
$registry->set('response', new H_Response());
$registry->set('url', new H_Url());
$registry->set('currency', new H_Currency());
$registry->set('session', new H_Session());
$registry->set('cache', new H_Cache());
$request = new H_Request();
$request->get = $query;
$registry->set('request', $request);

define('DIR_SYSTEM', $pluginDir . '/upload/system/');
define('DB_PREFIX', 'oc_');
define('DB_DATABASE', 'harness_db');
set_include_path(__DIR__ . '/stubs');
stream_wrapper_unregister('php');
stream_wrapper_register('php', 'H_InputStream');
ob_start();
require $pluginDir . '/upload/catalog/controller/extension/payment/mia.php';
$controller = new ControllerExtensionPaymentMia($registry);
if ($isSign) {
    $method = new ReflectionMethod('ControllerExtensionPaymentMia', 'formSignStringByResult');
    $method->setAccessible(true);
    $out = array();
    foreach (h_sign_vectors() as $name => $result) {
        $out[$name] = $method->invoke($controller, $result, 5);
    }
    file_put_contents($outFile, json_encode($out));
    exit(0);
}
if ($isContract) {
    // For each body, read as callback() reads it up to the signature check (the terminal check left out: the
    // guide's terminal is not this shop's): the string the module verifies (null when it refuses the result
    // first) and whether the signature verifies.
    $form = new ReflectionMethod('ControllerExtensionPaymentMia', 'formSignStringByResult');
    $form->setAccessible(true);
    $verify = new ReflectionMethod('ControllerExtensionPaymentMia', 'verifySignature');
    $verify->setAccessible(true);
    $sdk = MiaPosSdk::getInstance('https://ecomm.invalid', 'm1', 's1');
    $out = array();
    foreach (h_contract_bodies() as $name => $raw) {
        $data = json_decode($raw, true);
        $string = null;
        $verified = false;
        if (is_array($data) && isset($data['result'], $data['signature'], $data['result']['orderId'], $data['result']['status'], $data['result']['paymentId'])
            && is_array($data['result']) && is_string($data['signature'])
        ) {
            try {
                $string = $form->invoke($controller, $data['result']);
                $verified = $verify->invoke($controller, $sdk, $string, $data['signature']);
            } catch (InvalidArgumentException $e) {
                $string = null;
            }
        }
        $out[$name] = array('string' => $string, 'verified' => $verified, 'key_calls' => $GLOBALS['H']['key_calls']);
    }
    file_put_contents($outFile, json_encode($out));
    exit(0);
}
if ($isPay) {
    $registry->get('session')->data['order_id'] = $GLOBALS['H']['order'];
    $controller->pay();
} elseif ($isRedirect) {
    $controller->{$state['url']}();
} else {
    $controller->callback();
}
