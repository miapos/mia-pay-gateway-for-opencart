# MIA POS Payment Gateway for OpenCart

Accept payments in your OpenCart store through the MIA POS payment system.

Version 1.0.3

## Description

This plugin integrates MIA POS as a payment method in your OpenCart store. MIA POS is a payment system provided by Finergy Tech that allows you to accept payments via QR codes and direct payment requests.

### Features

- Accept payments via QR codes
- Support for Request to Pay (RTP) payments
- Automatic order status updates
- Secure payment processing using signature verification
- Multilingual support (RO, RU, EN)
- Easy integration with OpenCart

## Requirements

- Registration on the MIA POS platform
- OpenCart version 3.x
- The MDL currency must be set up in the store (currency code `MDL`, with its exchange rate to the store's default currency); the buyer places the order in MDL
- PHP 7.2 or higher
- Installed SSL certificate
- PHP extensions: _curl_, _json_ and _openssl_ must be enabled
- MySQL or MariaDB. The module locks an order with `GET_LOCK` while it changes it. Such a lock holds only on one database server: on a Galera or other multi-primary cluster, send all the shop's database connections to one node, or two requests for the same order can change it at the same time.

## Installation

1. Download the extension file: **mia-pay-gateway.ocmod.zip**.
2. In the OpenCart admin panel, go to **Extensions > Installer**.
3. Click **Upload** and select the extension file. OpenCart will begin the installation process after the upload is complete.
4. Go to **Extensions > Modifications** and click the **Refresh** button.
5. Navigate to **Extensions > Extensions** and select the **Payments** type. You should see **MIA POS Payment Gateway** in the list.
6. Click **Install**.
7. Click **Edit** to configure the necessary settings.

## Updating from version 1.0

1. In **Extensions > Installer**, upload the new **mia-pay-gateway.ocmod.zip**. It replaces the module files and keeps the settings.
2. Do not uninstall and reinstall the payment method in **Extensions > Extensions**: uninstalling deletes its settings, and orders waiting for a MIA POS payment cannot be completed until you enter them again.
3. Orders paid by MIA POS before the update carry the paying payment in the order history, and the module still reads it there.
4. A payment started on version 1.0.2 in a store whose default currency is not MDL does not match by amount after the update to 1.0.3, and the order is not marked paid; the order gets a note for the staff. Check such orders manually. If the buyer's payment has been received, decide manually whether to count it toward the order or return it to the buyer; ask the buyer to pay again only if the payment has not been received. It is best to update when there are no started but unpaid MIA POS payments.
5. When the default currency is MDL, the amount does not change as long as the MDL currency has two decimal places in the store (the amount is rounded to the number of decimal places of the MDL currency in the store).

## Configuration

### Required Parameters

- **Merchant ID**: Your unique merchant identifier (provided by MIA POS).
- **Secret Key**: The secret key for API authentication (provided by MIA POS).
- **Terminal ID**: The identifier for your terminal (provided by MIA POS).
- **API Base URL**: The API endpoint URL for MIA POS. This URL must be obtained from your bank. Ensure to test the plugin in the bank’s test environment first.

### Optional Parameters

- **Direct Redirect**: When enabled and Payment Type is QR, mobile users are automatically redirected to the banking app when the checkout page opens, without needing to tap a button manually. The page continues polling payment status in the background and redirects to the success/fail URL upon completion.
- **Order Status Settings: Payment Pending** - The order status when the payment is pending.
- **Order Status Settings: Payment Success** - The order status after successful payment.
- **Order Status Settings: Payment Failed** - The order status when the payment fails.

## Testing

To test the plugin, you must use the bank's test environment and a test MIA POS account. Contact your bank to obtain test credentials.

1. Configure the plugin using test credentials.
2. Perform test purchases to verify the payment process.
3. Check that order statuses are updated correctly.
4. Verify the processing of callback notifications.

## Changelog

### 1.0.3

- The MIA POS payment amount is now in MDL at the rate saved with the order: when the store's default currency is not MDL, the order total is converted with the MDL exchange rate stored in the order, and the same amount is checked when the payment is confirmed.
- An order without a MDL exchange rate (a missing, zero or invalid rate) is not paid with this method: no payment is created and the buyer sees the message that the currency is not supported.
- If MDL is not in the store's currency list, no payment is created either (as without a rate).

### 1.0.2

- When the buyer starts the payment for the same order again (presses the pay button twice or pays from a second tab), the module sends MIA POS the same request, so while the earlier payment can still be paid the buyer gets that payment instead of a second one. This needs a MIA POS server that returns the payment of a repeated request; a server without that rule creates a new payment, as before.
- The return links carry one token per order, computed from the secret key, the terminal and the order. The return checks the order's latest payment saved with that token; on the success page, when that payment is not paid, also up to three earlier payments of the order, newest first, and a paid one completes the order on return, as before. A paid earlier payment still pays the order through its callback too.
- A return to the success page while the payment is not confirmed yet shows "Your payment is being processed" and does not change the order: the callback updates it. The return to the fail page works as before.

### 1.0.1

- An order is marked paid only after the MIA POS API confirms the payment: this shop's terminal, the order, its total and MDL. Callbacks with a field MIA POS does not sign, a value with `;` or a missing required field are refused.
- The buyer's return to the success or fail page carries a random token and changes the order only by the API answer.
- A return link whose token matches no payment of the order (a wrong, missing or unreadable token) shows the neutral "Your payment is being processed" message instead of "Invalid session... Please try again", so that a buyer who has paid does not pay again. The callback updates the order.
- A confirmed payment that cannot be applied (the order is closed, or the amount differs) gets a note for the staff in the order history; the order status is not changed.
- Order history entries sent to the customer no longer contain MIA POS payment data; the details stay in notes for the staff.
- API requests time out after 10 seconds, and the MIA POS public key is cached.
- If the buyer started the payment twice and paid the earlier QR, that payment pays the order while the order still waits for payment.
- A confirmed payment for an order that another payment already paid is a possible double payment: the order is not changed, the staff get a note "received but not applied (... possible double payment) - check manually" and the log gets an error.
- When the buyer returns while a callback is updating the same order, the buyer sees a neutral "Your payment is being processed" message instead of an error.
- Every callback refused before the signature check gets the same answer.
- Starting a new payment locks the order and re-reads it: an order paid or closed meanwhile keeps its status, and no new payment is started.
- Refusals of callbacks with a valid signature (unknown order, no MIA POS payment, another payment method) and payments that cannot be applied are always logged as errors, also with debug logging off.
- The buyer sees a fixed error text when a payment cannot be started; the API error details go to the log only.
- An error on the buyer's return to the success or fail page (of the database, a mail or PHP) goes to the log only. The buyer sees the success page when the order is paid, and otherwise, also when the database fails while the return link or the order is checked, the neutral "Your payment is being processed" message, not an error, so that a buyer who has paid does not pay again. The same message is shown when the MIA POS API cannot be asked about the payment on the return (it cannot be reached or answers with an error), or shows the payment as successful while the order could not be completed with it (its status could not be changed, for one). The callback then completes the order: MIA POS sends it again for about two days. A successful payment that does not match the order (another amount, terminal or order) shows the verification error instead, as the callback refuses it too: the shop must check that payment, which the log names whatever the debug setting.
- A successful callback is decided under the order lock, from the order as it is at that moment. The staff note with the paying payment is written in the same order history entry as the paid status, and the customer is notified after it, so a second payment of the same order is always recognised, also while the first one is still being applied.
- A confirmed payment for an order that is already paid without a MIA POS payment in its history (marked paid by hand or by another payment method) also gets the staff note and an error in the log: a possible double payment.
- The module reads its payment records only from the history entries it writes itself (staff notes not sent to the customer), not from other comments.
- When the order history names more than one MIA POS payment as paying the order (a status change that did not hold, then a later payment), the last one is the payment that paid the order: a repeated callback of an earlier one gets the staff note for a payment of an order already paid by another payment.
- A repeated callback with the same failed, expired or pending result, or a reload of the fail page, adds no second history entry and sends the customer no second e-mail.
- A payment can be started only for an order placed with this payment method. When the order is being updated at that moment, the buyer is asked to try again in a minute. The buyer sees only the module's own texts, never database or mail error details.
- After a failed fetch of the MIA POS public key, the key is not fetched again for 60 seconds.
- Callbacks that MIA POS will send again (HTTP 503: the API cannot be reached, the payment is not finished yet, the signature cannot be checked), processing errors and callbacks that arrive while the module is not configured (no API settings) are logged as errors, also with debug logging off.

## Support

For support and inquiries, please contact:
- Website: [https://finergy.md/](https://finergy.md/)
- Email: [info@finergy.md](mailto:info@finergy.md)