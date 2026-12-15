<?php
// The module's bundled HTTP clients against fake_server.php on 127.0.0.1:8099 (started by run.sh):
// the payment id goes into the URL path encoded, and a request to a server that answers after 12 s ends
// after about 10 s (connect timeout 5 s, total 10 s). Usage: php net_test.php <directory of the bundled SDK>
$dir = $argv[1];
require $dir . '/MiaPosApiClient.php';
require $dir . '/MiaPosAuthClient.php';
$base = 'http://127.0.0.1:8099';
$log = (string)getenv('H_FAKE_LOG');
$pass = 0;
$fail = 0;

function h_net_report($ok, $text)
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    printf("%-4s %s\n", $ok ? 'PASS' : 'FAIL', $text);
}

file_put_contents($log, '');
$id = 'a/b?c#d';
try {
    $api = new MiaPosApiClient($base);
    $api->getPaymentStatus('synthetic-token', $id);
} catch (Exception $e) {
}
$lines = file($log, FILE_IGNORE_NEW_LINES);
$got = $lines ? end($lines) : '(no request)';
$want = '/ecomm/api/v1/payment/' . rawurlencode($id);
h_net_report($got === $want, "payment id encoded in the URL: requested $got (want $want)");

$clients = array(
    'api' => function () use ($base) { $c = new MiaPosApiClient($base . '/slow'); $c->getPaymentStatus('synthetic-token', 'p1'); },
    'auth' => function () use ($base) { $c = new MiaPosAuthClient($base . '/slow', 'm1', 's1'); $c->getAccessToken(); },
);
foreach ($clients as $client => $call) {
    $t = microtime(true);
    $outcome = 'returned';
    try {
        $call();
    } catch (Exception $e) {
        $outcome = 'threw';
    }
    $elapsed = microtime(true) - $t;
    h_net_report($outcome === 'threw' && $elapsed >= 9 && $elapsed < 11.5, sprintf('%s client against a server that answers after 12 s: %s after %.1f s', $client, $outcome, $elapsed));
}
printf("HTTP clients on PHP %s: %d passed, %d failed\n", PHP_VERSION, $pass, $fail);
exit($fail ? 1 : 0);
