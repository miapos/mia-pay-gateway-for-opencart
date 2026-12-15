#!/bin/sh
# Runs the module's tests: the callback, buyer's return and payment start scenarios, the sign string check,
# the check against the test data of the MIA POS signature guide and the HTTP client checks against a local
# fake API (127.0.0.1:8099). Test RSA keys are generated for the run and removed after it.
# Usage: sh tests/run.sh [module tree, default: this checkout]
set -u
here=$(cd "$(dirname "$0")" && pwd)
tree=${1:-$(dirname "$here")}
if [ -d "$tree/upload/catalog" ]; then
  plugin=opencart
  sdk="$tree/upload/system/library/mia/sdk"
elif [ -d "$tree/app/addons/mia_pos" ]; then
  plugin=cscart
  sdk="$tree/app/addons/mia_pos/payments"
else
  echo "not a module tree: $tree" >&2
  exit 2
fi
keys=$(mktemp -d)
H_KEYS_DIR=$keys
H_FAKE_LOG=$keys/requests.log
export H_KEYS_DIR H_FAKE_LOG
srv=
cleanup() {
  if [ -n "$srv" ]; then kill "$srv" 2>/dev/null; fi
  rm -rf "$keys"
}
trap cleanup EXIT
trap 'exit 130' INT TERM
php "$here/genkey.php" "$keys" && php "$here/genkey.php" "$keys" other_ || exit 1
rc=0
php "$here/run_plugin.php" "$plugin" "$tree" || rc=1
php "$here/sign_test.php" "$plugin" "$tree" || rc=1
php "$here/contract_test.php" "$plugin" "$tree" || rc=1
php -S 127.0.0.1:8099 "$here/fake_server.php" >/dev/null 2>&1 &
srv=$!
# Waits for the fake API to accept connections, at most 5 seconds.
php -r '$end = microtime(true) + 5;
do {
    $s = @fsockopen("127.0.0.1", 8099, $errno, $errstr, 0.2);
    if ($s) {
        fclose($s);
        exit(0);
    }
    usleep(100000);
} while (microtime(true) < $end);
exit(1);' || { echo "the fake API on 127.0.0.1:8099 did not start" >&2; rc=1; }
php "$here/net_test.php" "$sdk" || rc=1
if [ $rc -eq 0 ]; then echo "ALL PASSED ($plugin, PHP $(php -r 'echo PHP_VERSION;'))"; else echo "FAILED ($plugin)"; fi
exit $rc
