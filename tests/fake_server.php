<?php
// Router for `php -S 127.0.0.1:8099` (run.sh): records each request URI in the file H_FAKE_LOG names and
// answers like the MIA POS API with synthetic data. Paths under /slow/ wait 12 seconds first, longer than
// the clients' total timeout.
$uri = $_SERVER['REQUEST_URI'];
file_put_contents((string)getenv('H_FAKE_LOG'), $uri . "\n", FILE_APPEND);
if (strpos($uri, '/slow/') === 0) {
    sleep(12);
}
header('Content-Type: application/json');
$path = (string)parse_url($uri, PHP_URL_PATH);
if (substr($path, -strlen('/ecomm/api/v1/token')) === '/ecomm/api/v1/token') {
    echo json_encode(array('accessToken' => 'synthetic-access', 'refreshToken' => 'synthetic-refresh', 'accessTokenExpiresIn' => 300));
    return true;
}
echo json_encode(array('status' => 'SUCCESS', 'paymentId' => 'synthetic'));
return true;
