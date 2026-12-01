# MIA POS Payment Gateway for OpenCart

Accept payments in your OpenCart store through the MIA POS payment system.

Version 1.0.1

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
- PHP 7.2 or higher
- Installed SSL certificate
- PHP extensions: _curl_ and _json_ must be enabled

## Installation

1. Download the extension file: **mia-pay-gateway.ocmod.zip**.
2. In the OpenCart admin panel, go to **Extensions > Installer**.
3. Click **Upload** and select the extension file. OpenCart will begin the installation process after the upload is complete.
4. Go to **Extensions > Modifications** and click the **Refresh** button.
5. Navigate to **Extensions > Extensions** and select the **Payments** type. You should see **MIA POS Payment Gateway** in the list.
6. Click **Install**.
7. Click **Edit** to configure the necessary settings.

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

### 1.0.1

- An order is marked paid only after the MIA POS API confirms the payment: this shop's terminal, the order, its total and MDL. Callbacks with a field MIA POS does not sign, a value with `;` or a missing required field are refused.
- The buyer's return to the success or fail page carries a random token and changes the order only by the API answer.
- A confirmed payment that cannot be applied (the order is closed, or the amount differs) gets a note for the staff in the order history; the order status is not changed.
- Order history entries sent to the customer no longer contain MIA POS payment data; the details stay in notes for the staff.
- API requests time out after 10 seconds, and the MIA POS public key is cached.
- If the buyer started the payment twice and paid the earlier QR, that payment pays the order while the order still waits for payment.
- A confirmed payment for an order that another payment already paid is a possible double payment: the order is not changed, the staff get a note "received but not applied (... possible double payment) - check manually" and the log gets an error.
- When the buyer returns while a callback is updating the same order, the buyer sees a neutral "Your payment is being processed" message instead of an error.
- Every callback refused before the signature check gets the same answer, so a caller cannot learn which orders and terminals are this shop's.
- Starting a new payment locks the order and re-reads it: an order paid or closed meanwhile keeps its status, and no new payment is started.
- Refusals of callbacks with a valid signature (unknown order, no MIA POS payment, another payment method) and payments that cannot be applied are always logged as errors, also with debug logging off.
- The buyer sees a fixed error text when a payment cannot be started; the API error details go to the log only.

## Support

For support and inquiries, please contact:
- Website: [https://finergy.md/](https://finergy.md/)
- Email: [info@finergy.md](mailto:info@finergy.md)