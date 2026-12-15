<?php
// A throwaway RSA key pair for one test run, written to the directory run.sh creates and removes.
// Usage: php genkey.php <directory> [file name prefix, e.g. other_]
$dir = $argv[1];
$prefix = isset($argv[2]) ? $argv[2] : '';
$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
if ($key === false) {
    fwrite(STDERR, "openssl_pkey_new failed: " . openssl_error_string() . "\n");
    exit(1);
}
openssl_pkey_export($key, $priv);
$details = openssl_pkey_get_details($key);
if (file_put_contents($dir . '/' . $prefix . 'private.pem', $priv) === false
    || file_put_contents($dir . '/' . $prefix . 'public.pem', $details['key']) === false) {
    fwrite(STDERR, "the test key cannot be written to $dir\n");
    exit(1);
}
