<?php
// Runs every callback, buyer's return and payment start scenario of common.php through the module, each in
// its own PHP process, and compares the outcome with the expectation, and the createPayment requests of the
// pairs of payment starts of h_pay_pairs() with each other. The same file in the CS-Cart and the OpenCart
// module; a scenario whose expectation for the module is null does not apply to it and is not run.
// Usage: php run_plugin.php <cscart|opencart> <module tree>
require __DIR__ . '/common.php';

$plugin = $argv[1];
$dir = $argv[2];
$runner = __DIR__ . '/' . $plugin . '_case.php';
$pass = 0;
$fail = 0;
$ran = array('callback' => 0, 'return' => 0, 'payment' => 0);

function h_run($runner, $dir, $name)
{
    $out = tempnam(sys_get_temp_dir(), 'hcase');
    $cmd = sprintf('php %s %s %s %s 2>&1', escapeshellarg($runner), escapeshellarg($dir), escapeshellarg($name), escapeshellarg($out));
    $stdout = shell_exec($cmd);
    $r = json_decode((string)file_get_contents($out), true);
    unlink($out);
    return array($r, trim((string)$stdout));
}

function h_ids($list)
{
    return implode(',', array_map(function ($p) { return substr($p, 0, 4); }, $list));
}

/** Logged text written from a received body has no control characters and a bounded length. */
function h_logs_clean($r)
{
    foreach (isset($r['logs']) ? $r['logs'] : array() as $line) {
        if (strpos($line, 'raw data') !== false && (preg_match('/[\x00-\x1F\x7F]/', $line) || strlen($line) > 2100)) {
            return false;
        }
    }
    return true;
}

/** Every order lock name is scoped to the shop (hash of database name and table prefix) and fits MySQL's 64. */
function h_lock_names_ok($r, $plugin)
{
    $shop = substr(sha1('harness_db|' . ($plugin === 'cscart' ? 'hx_' : 'oc_')), 0, 16);
    foreach (isset($r['lock_names']) ? $r['lock_names'] : array() as $name) {
        if (!preg_match('/^mia_pos_' . $shop . '_\d+$/', $name) || strlen($name) > 64) {
            return false;
        }
    }
    return true;
}

/** The return token in a success or fail URL (its salt parameter), or null when it has none. */
function h_url_token($url)
{
    return preg_match('/[?&]salt=([^&#]*)/', (string)$url, $m) ? $m[1] : null;
}

/** The names of the fields whose values differ between two requests. */
function h_differing_fields(array $a, array $b)
{
    $fields = array();
    foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $field) {
        if (!array_key_exists($field, $a) || !array_key_exists($field, $b) || $a[$field] !== $b[$field]) {
            $fields[] = $field;
        }
    }
    return $fields;
}

/** Order history the customer is sent carries no MIA POS payment data (OpenCart notify = true). */
function h_customer_notes_clean($r)
{
    foreach (isset($r['customer_notes']) ? $r['customer_notes'] : array() as $c) {
        if (preg_match('/[{}]|' . H_P_VIC . '|' . H_P_OLD . '|' . H_T_VIC . '|swift|terminal/i', $c)) {
            return false;
        }
    }
    return true;
}

/**
 * The checks an expectation adds (its extras), each optional: [ok, description of what failed].
 * key_calls, cache, key_failed: public key fetches, the key cached afterwards, a failed fetch recorded.
 * log / no_log: text a log line must hold / that no log line may hold (one text or a list each). nowhere:
 * text no log (the PHP error log too), nothing the buyer is shown and no order history entry may hold.
 * errlog: text the PHP error log must hold (CS-Cart, written whatever its log settings). php_errlog: text the
 * PHP error log must hold, both modules (where a log entry goes when the shop's log fails).
 * log_line_break_mark: a value with a line break before this mark did not start an entry of its own in the file log (CS-Cart: the PHP error
 * log, OpenCart: its log). note, no_note, notes_count: the staff notes on the order. marker: the payment
 * recorded as the one that paid the order; marker_first: it was recorded before (CS-Cart) or with (OpenCart)
 * the change to the paid status. new_rows: OpenCart order history entries added. recorded: the new payment
 * is saved; no_changes: no status change; no_text: text nothing the buyer or the order history shows may
 * hold; shown: text the buyer is shown; redirect_url: where the buyer is sent; locks: order lock attempts;
 * released: the order lock was taken and no lock is left held; rebuilds: the order rebuilt from a cart
 * (CS-Cart); cart_users: the buyers whose cart was read (CS-Cart); method_loads: payment methods loaded
 * (CS-Cart); token_nowhere: the return token of the payment start is in no log, nothing the buyer is shown and
 * no order history entry; return_token: the token the success and fail URLs of every createPayment request
 * carry, and the payment is saved with (a saved payment required when recorded is true); create_amount: the
 * amount, in MDL, of every createPayment request (OpenCart). Checked for every case: no log, nothing the buyer is shown and no order history entry holds the
 * statement of a database error (the buyer's e-mail and the token in it) or the buyer's e-mail from a mail error.
 */
function h_extras_ok($r, $x, $plugin)
{
    $bad = array();
    $logs = implode("\n", isset($r['logs']) ? $r['logs'] : array());
    $staff = isset($r['staff_notes']) ? $r['staff_notes'] : '';
    $shown = $r['body'] . json_encode($r['notify']) . json_encode($r['lang_params']) . json_encode($r['error_key']);
    if (isset($x['key_calls']) && (int)$r['key_calls'] !== $x['key_calls']) {
        $bad[] = 'key_calls=' . $r['key_calls'];
    }
    if (isset($x['cache']) && $r['cache'] !== $x['cache']) {
        $bad[] = 'cache=' . var_export($r['cache'], true);
    }
    foreach (isset($x['no_log']) ? (array)$x['no_log'] : array() as $text) {
        if (strpos($logs, $text) !== false) {
            $bad[] = 'log contains ' . $text;
        }
    }
    foreach (isset($x['log']) ? (array)$x['log'] : array() as $text) {
        if (strpos($logs, $text) === false) {
            $bad[] = 'log lacks ' . $text;
        }
    }
    if (!empty($x['no_note']) && strpos($staff, 'received but not applied') !== false) {
        $bad[] = 'unexpected staff note';
    }
    if (isset($x['notes_count']) && substr_count($staff, 'received but not applied') !== $x['notes_count']) {
        $bad[] = 'staff notes=' . substr_count($staff, 'received but not applied');
    }
    if (isset($x['note']) && strpos($staff, $x['note']) === false) {
        $bad[] = 'staff note lacks ' . $x['note'];
    }
    if (isset($x['errlog']) && $plugin === 'cscart' && strpos($r['errlog'], $x['errlog']) === false) {
        $bad[] = 'PHP error log lacks ' . $x['errlog'];
    }
    if (isset($x['php_errlog']) && strpos($r['errlog'], $x['php_errlog']) === false) {
        $bad[] = 'PHP error log lacks ' . $x['php_errlog'];
    }
    if (isset($x['log_line_break_mark'])) {
        // The file log: CS-Cart's PHP error log, OpenCart's log (one write() per entry). The value must be
        // logged, and not after a line break of its own.
        $mark = $x['log_line_break_mark'];
        $file = $plugin === 'cscart' ? $r['errlog'] : implode("\0", $r['logs']);
        if (strpos($file, $mark) === false) {
            $bad[] = 'the value is not logged';
        } elseif (preg_match('/[\r\n]' . preg_quote($mark, '/') . '/', $file)) {
            $bad[] = 'a callback value started a log entry';
        }
    }
    if (isset($x['key_failed']) && $r['key_failed'] !== $x['key_failed']) {
        $bad[] = 'key failure recorded=' . var_export($r['key_failed'], true);
    }
    if (isset($x['marker']) && $r['marker'] !== $x['marker']) {
        $bad[] = 'paying payment recorded=' . var_export($r['marker'], true);
    }
    if (isset($x['marker_first']) && $r['marker_first'] !== $x['marker_first']) {
        $bad[] = 'paying payment recorded with or before the status=' . var_export($r['marker_first'], true);
    }
    if (isset($x['new_rows']) && $r['new_rows'] !== null && (int)$r['new_rows'] !== $x['new_rows']) {
        $bad[] = 'order history entries added=' . $r['new_rows'];
    }
    if (isset($x['recorded']) && $r['recorded'] !== $x['recorded']) {
        $bad[] = 'new payment saved=' . var_export($r['recorded'], true);
    }
    if (!empty($x['no_changes']) && $r['status_changes'] !== array()) {
        $bad[] = 'status changes ' . json_encode($r['status_changes']);
    }
    if (isset($x['no_text'])) {
        // Everything the buyer is shown or the order history keeps.
        if (strpos($shown . $staff . json_encode($r['customer_notes']), $x['no_text']) !== false) {
            $bad[] = 'buyer or history shows ' . $x['no_text'];
        }
    }
    if (isset($x['shown']) && strpos($shown, $x['shown']) === false) {
        $bad[] = 'buyer is not shown ' . $x['shown'] . ': ' . $shown;
    }
    if (isset($x['redirect_url']) && $r['redirect_url'] !== $x['redirect_url']) {
        $bad[] = 'buyer sent to ' . var_export($r['redirect_url'], true);
    }
    $everything = $logs . $r['errlog'] . $shown . $staff . json_encode($r['customer_notes']);
    if (isset($x['nowhere']) && strpos($everything, $x['nowhere']) !== false) {
        $bad[] = 'a log, the buyer or the order history gets ' . $x['nowhere'];
    }
    if (isset($x['return_token'])) {
        $urlTokens = array();
        foreach (isset($r['create_payloads']) ? $r['create_payloads'] : array() as $payload) {
            foreach (array('successUrl', 'failUrl') as $field) {
                $urlTokens[] = h_url_token(isset($payload[$field]) ? $payload[$field] : '');
            }
        }
        if (array_values(array_unique($urlTokens, SORT_REGULAR)) !== array($x['return_token'])) {
            $bad[] = 'return tokens in the URLs ' . json_encode($urlTokens);
        }
        $saved = isset($r['saved_tokens']) ? $r['saved_tokens'] : array();
        if (($saved && array_values(array_unique($saved)) !== array($x['return_token'])) || (!$saved && !empty($x['recorded']))) {
            $bad[] = 'return tokens saved ' . json_encode($saved);
        }
    }
    if (isset($x['create_amount'])) {
        // The amount of every createPayment request, in MDL.
        $payloads = isset($r['create_payloads']) ? $r['create_payloads'] : array();
        if (!$payloads) {
            $bad[] = 'no createPayment request';
        }
        foreach ($payloads as $payload) {
            if (!isset($payload['amount'], $payload['currency']) || (float)$payload['amount'] !== (float)$x['create_amount'] || $payload['currency'] !== 'MDL') {
                $bad[] = 'createPayment amount ' . json_encode(isset($payload['amount']) ? $payload['amount'] : null) . ' ' . json_encode(isset($payload['currency']) ? $payload['currency'] : null);
            }
        }
    }
    if (!empty($x['token_nowhere'])) {
        $token = isset($r['start_token']) ? (string)$r['start_token'] : '';
        if ($token === '') {
            $bad[] = 'no return token sent to createPayment';
        } elseif (stripos($everything, $token) !== false) {
            $bad[] = 'a log, the buyer or the order history gets the return token';
        }
    }
    foreach (array(H_SQL_EMAIL, H_SQL_TOKEN) as $statementValue) {
        if (strpos($everything, $statementValue) !== false) {
            $bad[] = 'a log or the buyer gets the statement of a database error (' . $statementValue . ')';
        }
    }
    if (isset($x['locks']) && (int)$r['locks'] !== $x['locks']) {
        $bad[] = 'order lock attempts=' . $r['locks'];
    }
    if (!empty($x['released']) && ((int)$r['locks'] < 1 || (int)$r['held'] !== 0)) {
        $bad[] = 'order lock attempts=' . $r['locks'] . ', still held=' . $r['held'];
    }
    if (isset($x['rebuilds']) && (int)$r['rebuilds'] !== $x['rebuilds']) {
        $bad[] = 'order rebuilt from a cart ' . $r['rebuilds'] . ' times';
    }
    if (isset($x['cart_users']) && $r['cart_users'] !== $x['cart_users']) {
        $bad[] = 'carts read for ' . json_encode($r['cart_users']);
    }
    if (isset($x['method_loads']) && $plugin === 'cscart' && (int)$r['method_loads'] !== $x['method_loads']) {
        $bad[] = 'payment methods loaded=' . $r['method_loads'];
    }
    if (!empty($x['generic_400']) && trim($r['body']) !== 'Invalid callback') {
        $bad[] = 'body ' . json_encode(trim($r['body']));
    }
    if (!h_lock_names_ok($r, $plugin)) {
        $bad[] = 'lock names ' . json_encode($r['lock_names']);
    }
    if (!h_customer_notes_clean($r)) {
        $bad[] = 'customer notes ' . json_encode($r['customer_notes']);
    }
    return array(!$bad, implode('; ', $bad));
}

function h_report($ok, $name, $got, $detail)
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    printf("%-4s %-52s %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $got, $ok ? '' : ' ' . $detail);
}

foreach (array_keys(h_cases()) as $name) {
    $e = h_expect($name, $plugin);
    if ($e === null) {
        continue;
    }
    $ran['callback']++;
    list($r, $stdout) = h_run($runner, $dir, $name);
    if (!is_array($r)) {
        h_report(false, $name, 'no result', $stdout);
        continue;
    }
    $got = sprintf('%s %s api=[%s] | %s', $r['code'], $r['status'], h_ids($r['api_calls']), substr(trim(preg_replace('/\s+/', ' ', $r['body'])), 0, 50));
    $x = isset($e[6]) ? $e[6] : array();
    if (in_array($name, h_presignature_cases(), true)) {
        $x['generic_400'] = true;
    }
    list($xOk, $xBad) = h_extras_ok($r, $x, $plugin);
    $ok = $r['error'] === null
        && (int)$r['code'] === $e[0]
        && $r['status'] === $e[1]
        && $r['api_calls'] === $e[2]
        && (!isset($e[3]) || strpos($r['staff_notes'], $e[3]) !== false)
        && (!isset($e[4]) || (isset($r['stored']) && $r['stored'] === $e[4]))
        && (empty($e[5]) || $r['status_changes'] === array())
        && h_logs_clean($r)
        && $xOk;
    h_report($ok, $name, $got, sprintf('(expected %d %s api=[%s]%s%s) changes=%s logs_clean=%s %s staff=%s %s %s', $e[0], $e[1], h_ids($e[2]),
        isset($e[3]) ? ' note~' . $e[3] : '', isset($e[4]) ? ' stored=' . $e[4] : '', json_encode($r['status_changes']),
        var_export(h_logs_clean($r), true), $xBad, json_encode($r['staff_notes']), $r['error'], $stdout));
}

$neutral = array();
$outage = array();
$exception = array();
$allNeutral = array();
foreach (array_keys(h_redirect_cases()) as $name) {
    $e = h_redirect_expect($name, $plugin);
    if ($e === null) {
        continue;
    }
    $ran['return']++;
    list($r, $stdout) = h_run($runner, $dir, $name);
    if (!is_array($r)) {
        h_report(false, $name, 'no result', $stdout);
        continue;
    }
    $got = sprintf('%s api=[%s] page=%s msg=%s', $r['status'], h_ids($r['api_calls']), var_export($r['page'], true), var_export($r['error_key'], true));
    list($xOk, $xBad) = h_extras_ok($r, isset($e[5]) ? $e[5] : array(), $plugin);
    // CS-Cart: the "being processed" message is a notice, every other message an error.
    $typeOk = $plugin !== 'cscart' || $e[3] === null || !$r['notify_types']
        || end($r['notify_types']) === (strpos($e[3], 'text_') === 0 || strpos($e[3], 'Your payment') === 0 ? 'N' : 'E');
    $ok = $r['error'] === null
        && $r['status'] === $e[0]
        && $r['api_calls'] === $e[1]
        && $r['page'] === $e[2]
        && $r['error_key'] === $e[3]
        && (empty($e[4]) || $r['status_changes'] === array())
        && $typeOk
        && $xOk;
    h_report($ok, $name, $got, sprintf('(expected %s api=[%s] page=%s msg=%s) changes=%s type_ok=%s %s %s %s', $e[0], h_ids($e[1]), $e[2], var_export($e[3], true),
        json_encode($r['status_changes']), var_export($typeOk, true), $xBad, $r['error'], $stdout));
    $view = json_encode(array($r['code'], $r['body'], $r['page'], $r['notify'], $r['notify_types'], $r['lang_params'], $r['error_key'], $r['redirect_url']));
    if (in_array($name, h_neutral_redirect_cases($plugin), true)) {
        $neutral[$name] = $view;
    }
    if (in_array($name, h_outage_answer_cases(), true)) {
        $outage[$name] = $view;
    }
    if (in_array($name, h_exception_answer_cases(), true)) {
        $exception[$name] = $view;
    }
    if (in_array($name, h_all_neutral_answer_cases($plugin), true)) {
        $allNeutral[$name] = $view;
    }
}
// The buyer's view of every return whose token does not match is byte-identical.
$views = array_unique(array_values($neutral));
h_report(count($neutral) === count(h_neutral_redirect_cases($plugin)) && count($views) === 1, 'r_neutral_answers_identical',
    count($views) . ' distinct answer(s) for ' . count($neutral) . ' cases', json_encode($neutral));
// So is the view of every return stopped by a database outage, at the token read or at the order read.
$views = array_unique(array_values($outage));
h_report(count($outage) === count(h_outage_answer_cases()) && count($views) === 1, 'r_outage_answers_identical',
    count($views) . ' distinct answer(s) for ' . count($outage) . ' cases', json_encode($outage));
// And the view of every return stopped by a single error while the texts can be read, of the API included.
$views = array_unique(array_values($exception));
h_report(count($exception) === count(h_exception_answer_cases()) && count($views) === 1, 'r_exception_answers_identical',
    count($views) . ' distinct answer(s) for ' . count($exception) . ' cases', json_encode($exception));
// And across the lists: every return that does not complete the order (OpenCart: an outage too).
$views = array_unique(array_values($allNeutral));
h_report(count($allNeutral) === count(h_all_neutral_answer_cases($plugin)) && count($views) === 1, 'r_all_neutral_answers_identical',
    count($views) . ' distinct answer(s) for ' . count($allNeutral) . ' cases', json_encode($allNeutral));

$payResults = array();
foreach (array_keys(h_pay_cases()) as $name) {
    $e = h_pay_expect($name, $plugin);
    if ($e === null) {
        continue;
    }
    $ran['payment']++;
    list($r, $stdout) = h_run($runner, $dir, $name);
    $payResults[$name] = $r;
    list($xOk, $xBad) = is_array($r) ? h_extras_ok($r, isset($e[2]) ? $e[2] : array(), $plugin) : array(false, '');
    $ok = is_array($r) && $r['error'] === null && $r['status'] === $e[0] && (int)$r['create_calls'] === $e[1] && $xOk;
    h_report($ok, $name, sprintf('%s createPayment=%s', is_array($r) ? $r['status'] : '?', is_array($r) ? $r['create_calls'] : '?'),
        sprintf('(expected %s %d) %s %s %s', $e[0], $e[1], $xBad, is_array($r) ? $r['error'] : '', $stdout));
}

// Two presses of "Pay" are two requests: each case of a pair ran in a process of its own above, and their first
// createPayment requests are compared (h_pay_pairs()).
$ran['pair'] = 0;
foreach (h_pay_pairs() as $check => $pair) {
    list($a, $b, $same) = $pair;
    if (h_pay_expect($a, $plugin) === null || h_pay_expect($b, $plugin) === null) {
        continue;
    }
    $ran['pair']++;
    $pa = isset($payResults[$a]['create_payloads'][0]) ? $payResults[$a]['create_payloads'][0] : null;
    $pb = isset($payResults[$b]['create_payloads'][0]) ? $payResults[$b]['create_payloads'][0] : null;
    if (!is_array($pa) || !is_array($pb)) {
        h_report(false, $check, 'no createPayment request', '');
        continue;
    }
    if ($same) {
        $ok = $pa === $pb;
        h_report($ok, $check, $ok ? 'the same request' : 'differing: ' . implode(', ', h_differing_fields($pa, $pb)), '');
        continue;
    }
    $ta = array(h_url_token($pa['successUrl']), h_url_token($pa['failUrl']));
    $tb = array(h_url_token($pb['successUrl']), h_url_token($pb['failUrl']));
    $ok = !in_array(null, array_merge($ta, $tb), true) && $ta[0] !== $tb[0] && $ta[1] !== $tb[1];
    h_report($ok, $check, $ok ? 'other return tokens' : 'the same or no return token', '');
}

// Every scenario runs for at least one of the two modules: one with a null expectation for both runs nowhere.
$nowhere = array();
foreach (array('h_expect' => h_cases(), 'h_redirect_expect' => h_redirect_cases(), 'h_pay_expect' => h_pay_cases()) as $expect => $cases) {
    foreach (array_keys($cases) as $name) {
        if ($expect($name, 'cscart') === null && $expect($name, 'opencart') === null) {
            $nowhere[] = $name;
        }
    }
}
h_report(!$nowhere, 'every_case_runs_for_a_module', $nowhere ? 'not run: ' . implode(', ', $nowhere) : 'yes', '');

printf("%s on PHP %s: %d passed, %d failed (%d callback + %d return + 4 same-answer + %d payment start + %d same-request + 1 coverage checks)\n", $plugin, PHP_VERSION,
    $pass, $fail, $ran['callback'], $ran['return'], $ran['payment'], $ran['pair']);
exit($fail ? 1 : 0);
