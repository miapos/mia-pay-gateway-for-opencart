# Tests

Tests of the OpenCart module. They are not part of the module: they are not in `mia-pay-gateway.ocmod.zip`, and `.gitattributes` leaves `tests/` out of archives made with `git archive`.

- `run_plugin.php` runs every callback, buyer's return and payment start scenario of `common.php` through the catalog controller `upload/catalog/controller/extension/payment/mia.php`, each in its own PHP process, with stubbed OpenCart registry, order model and database (`opencart_case.php`) and a stubbed MIA POS API client (`stubs/`), and compares the outcome with the expected one. Two presses of "Pay" for one order are two requests: for each pair of payment starts in `h_pay_pairs()`, each run in its own process, it also compares the two requests sent to `createPayment`.
- `sign_test.php` checks that the string the module verifies the signature over is the string MIA POS signs.
- `contract_test.php` checks the module against the test data of the MIA POS signature guide (`docs/en/signature-verification.md` of `mia-pay-ecomm-integration`, version 2, section 9), copied into `h_doc_vector()` of `common.php`: for the published callback the module verifies exactly the published string and the signature is valid with the published test key; with any one character of the result changed, the callback is refused: a changed value reaches the signature check with another sign string and the signature is not accepted, a changed field name or JSON character is refused before a sign string is built. The key is a test key made for that guide only.
- `net_test.php` runs the bundled HTTP clients (`upload/system/library/mia/sdk`) against a local fake API (`fake_server.php` on 127.0.0.1:8099): the payment id is encoded in the URL, and a request to a server that does not answer ends after about 10 seconds. This part takes about 20 seconds.

## Running

From the repository root, on PHP 7.2 and 8.3, without network access:

```sh
docker run --rm --network none -v "$PWD":/m:ro php:7.2-cli sh /m/tests/run.sh /m
docker run --rm --network none -v "$PWD":/m:ro php:8.3-cli sh /m/tests/run.sh /m
```

With PHP 7.2 or newer (with the openssl extension) installed locally: `sh tests/run.sh`.

To run these tests against the module of an older commit, check that commit out and pass its tree: `git worktree add /tmp/old <commit>`, then `sh tests/run.sh /tmp/old`. An archive made with `git archive` does not do: it leaves `tests/` out.

The last line is `ALL PASSED` and the exit code is 0 when every check passes; a failed check is printed as a `FAIL` line with what was expected.

## Smoke test on a real shop

What the stubs cannot show is checked by hand on an OpenCart shop before a release:

- Two presses of "Pay" for one order, the second while the first payment can still be paid, with a MIA POS server that returns the payment of a repeated request: MIA POS has one payment for the order, and both presses lead to its checkout page.
- Two tabs of one cart: in OpenCart 3 a tab that goes through the confirm step again gets a new order and its own payment. Pay in one tab and return by its success page: the paid order is completed, and the other order stays unpaid.

## Data

All data is synthetic. The RSA keys that sign the test callbacks are generated for each run in a temporary directory and removed after it; no key or credential is stored in the repository. Nothing leaves the machine: the fake API listens on the loopback interface only.
