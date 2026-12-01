<?php
// The string the module verifies the signature over is the string MIA POS signs, for genuine results with
// several amounts, with and without the optional SWIFT fields.
// Usage: php sign_test.php <cscart|opencart> <module tree>
require __DIR__ . '/common.php';

$plugin = $argv[1];
$out = tempnam(sys_get_temp_dir(), 'hsign');
$cmd = sprintf('php %s %s __sign__ %s 2>&1', escapeshellarg(__DIR__ . '/' . $plugin . '_case.php'), escapeshellarg($argv[2]), escapeshellarg($out));
$stdout = trim((string)shell_exec($cmd));
$got = json_decode((string)file_get_contents($out), true);
unlink($out);
$pass = 0;
$fail = 0;
foreach (h_sign_vectors() as $name => $result) {
    $want = h_ecomm_sign_string($result);
    $have = is_array($got) && isset($got[$name]) ? $got[$name] : null;
    $ok = $have === $want;
    $ok ? $pass++ : $fail++;
    printf("%-4s sign string %-28s %s\n", $ok ? 'PASS' : 'FAIL', $name, $ok ? '' : 'module=' . var_export($have, true) . " signer=$want $stdout");
}
printf("%s sign string on PHP %s: %d passed, %d failed\n", $plugin, PHP_VERSION, $pass, $fail);
exit($fail ? 1 : 0);
