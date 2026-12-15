<?php
// The add-on against the test data of the MIA POS signature guide (h_doc_vector()): for the published callback it
// verifies exactly the string the guide gives and the signature is valid with the guide's key. With any one
// character of the result changed (h_contract_bodies()) the callback is refused: a changed value reaches the
// signature check with another sign string and the signature is not accepted; a changed field name or JSON
// character is refused before a sign string is built. The key is never fetched again.
// Usage: php contract_test.php <cscart|opencart> <module tree>
require __DIR__ . '/common.php';

/**
 * 'value' when the body still holds a result with the guide's field names (only a value changed), otherwise
 * 'structure' (the JSON or a field name is broken).
 */
function h_contract_kind($raw, array $published)
{
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !isset($decoded['result']) || !is_array($decoded['result'])) {
        return 'structure';
    }
    $names = array_keys($decoded['result']);
    $want = array_keys($published);
    sort($names);
    sort($want);
    return $names === $want ? 'value' : 'structure';
}

$plugin = $argv[1];
$out = tempnam(sys_get_temp_dir(), 'hcontract');
$cmd = sprintf('php %s %s __contract__ %s 2>&1', escapeshellarg(__DIR__ . '/' . $plugin . '_case.php'), escapeshellarg($argv[2]), escapeshellarg($out));
$stdout = trim((string)shell_exec($cmd));
$got = json_decode((string)file_get_contents($out), true);
unlink($out);
$vector = h_doc_vector();
$published = json_decode($vector['body'], true);
$bodies = h_contract_bodies();
$pass = 0;
$fail = 0;
$kinds = array('value' => 0, 'structure' => 0);
foreach ($bodies as $name => $raw) {
    $have = is_array($got) && isset($got[$name]) ? $got[$name] : null;
    $kind = $name === 'published' ? 'published' : h_contract_kind($raw, $published['result']);
    $ok = is_array($have) && $have['key_calls'] === 0;
    if ($ok && $kind === 'published') {
        $ok = $have['string'] === $vector['string'] && $have['verified'] === true;
    } elseif ($ok && $kind === 'value') {
        $ok = is_string($have['string']) && $have['string'] !== $vector['string'] && $have['verified'] === false;
    } elseif ($ok) {
        $ok = $have['string'] === null && $have['verified'] === false;
    }
    if ($ok && $kind !== 'published') {
        $kinds[$kind]++;
    }
    $ok ? $pass++ : $fail++;
    if (!$ok || $kind === 'published') {
        printf("%-4s contract %-9s %-20s %s\n", $ok ? 'PASS' : 'FAIL', $kind, $name, $ok ? '' : json_encode($have) . ' ' . $stdout);
    }
}
printf("%s contract with the guide's test data on PHP %s: %d passed, %d failed (%d changed values refused by the signature"
    . " check, %d changed names or JSON characters refused before it)\n",
    $plugin, PHP_VERSION, $pass, $fail, $kinds['value'], $kinds['structure']);
exit($fail > 0 || $pass !== count($bodies) || $kinds['value'] === 0 ? 1 : 0);
