# Easy Payment Gateway — Magento 2 Extension

> Official Magento 2 payment method integration for the **Easy Payment** gateway. Accept card payments, bank transfers, mobile money, and USSD from your Magento 2 store.

---

## Features

| Feature | Description |
|---|---|
| **Create Payments** | Redirect customers to Easy Payment checkout |
| **Verify Payments** | Real-time payment status verification |
| **Refund Payments** | Full and partial refund support from Magento admin |
| **Webhook Sync** | Async webhook notifications update order status automatically |
| **Callback Handling** | Customer redirected back after payment with status update |
| **Multi-method** | Card, bank transfer, mobile money, and USSD |
| **Admin Config** | Merchant ID, API Key, Base URL configurable from admin |
| **Debug Mode** | Optional request/response logging for troubleshooting |

---

## Requirements

- **Magento 2** ≥ 2.4.6
- **PHP** ≥ 8.1
- An **Easy Payment** merchant account with API key

---

## Installation

### Via Composer (recommended)

```bash
composer require easypayment/gateway
bin/magento module:enable EasyPayment_Gateway
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
```

### Manual Installation

1. Download or clone this repository.
2. Copy the `EasyPayment/Gateway` directory into `app/code/`:

```bash
mkdir -p app/code/EasyPayment/Gateway
cp -r magento-extension/* app/code/EasyPayment/Gateway/
```

3. Run Magento setup commands:

```bash
bin/magento module:enable EasyPayment_Gateway
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
```

---

## Configuration

1. Log in to the Magento Admin panel.
2. Navigate to **Stores → Configuration → Sales → Payment Methods**.
3. Find **Easy Payment Gateway** in the list.
4. Configure the following fields:

| Field | Description | Example |
|---|---|---|
| **Enabled** | Enable or disable the payment method | Yes |
| **Title** | Display name shown at checkout | Easy Payment Gateway |
| **Merchant ID / Slug** | Your Easy Payment merchant slug | my-store |
| **API Key** | Your Easy Payment API key | ep_live_abc123… |
| **API Base URL** | Easy Payment API endpoint | https://api.easypayment.io |
| **Payment Action** | Authorize or Authorize & Capture | Authorize and Capture |
| **Debug Mode** | Enable API request/response logging | No |
| **New Order Status** | Initial order status | Pending Payment |
| **Sort Order** | Position in payment method list | 10 |

5. Click **Save Config**.
6. Flush the Magento cache.

---

## Architecture

### Payment Flow

```
Customer places order
        │
        ▼
  Magento sets order to
  "Pending Payment" state
        │
        ▼
  Start Controller creates
  payment via Easy Payment API
  POST /api/pay/create
        │
        ▼
  Customer redirected to
  Easy Payment checkout page
        │
        ▼
  Customer completes payment
        │
        ├──── Callback redirect ────┐
        │   GET /easypayment/payment/callback?trxId=...
        │   Verifies payment → updates order
        │
        └──── Webhook (async) ────┐
            POST /easypayment/payment/webhook
            Re-verifies → updates order
```

### File Structure

```
magento-extension/
├── composer.json
├── registration.php
├── etc/
│   ├── module.xml                           # Module declaration
│   ├── config.xml                           # Default config values
│   └── adminhtml/
│       └── system.xml                       # Admin configuration fields
├── Model/
│   ├── Client.php                           # API client (create/verify/refund)
│   └── Gateway.php                          # Payment method model
├── Controller/
│   └── Payment/
│       ├── Start.php                        # Redirect to payment page
│       ├── Callback.php                     # Handle customer return
│       └── Webhook.php                      # Handle async notifications
├── view/
│   └── frontend/
│       └── layout/
│           └── checkout_index_index.xml     # Checkout layout
├── README.md
└── LICENSE
```

---

## API Reference

The `EasyPayment\Gateway\Model\Client` class provides three methods:

### `createPayment()`

```php
$result = $this->apiClient->createPayment(
    amount: 5000.00,
    method: 'card',
    customerName: 'Jane Doe',
    customerEmail: 'jane@example.com',
    customerPhone: '+2348000000000',
    reference: '000000001'
);
// Returns: ['success' => true, 'trxId' => 'EP-abc123', 'paymentUrl' => '...']
```

**API Endpoint:** `POST /api/pay/create`

### `verifyPayment()`

```php
$result = $this->apiClient->verifyPayment('EP-abc123');
// Returns: ['success' => true, 'status' => 'completed', 'amount' => 5000.00, ...]
```

**API Endpoint:** `GET /api/pay/verify/{trxId}`

### `refundPayment()`

```php
$result = $this->apiClient->refundPayment('EP-abc123');
// Returns: ['success' => true, 'refundStatus' => 'processing', ...]
```

**API Endpoint:** `POST /api/pay/refund`

---

## Webhook Setup

After installing the extension, configure your Easy Payment dashboard to send webhook events to:

```
https://your-store.com/easypayment/payment/webhook
```

Supported events:

| Event | Order State |
|---|---|
| `payment.completed` | Processing |
| `payment.failed` | Canceled |
| `payment.refunded` | Closed |

The webhook controller **re-verifies** every event with the Easy Payment API before updating the order, preventing spoofed notifications.

---

## Refunds

Refunds can be initiated from the Magento Admin:

1. Go to **Sales → Orders**.
2. Open the order.
3. Click **Invoices** → create an invoice if not already invoiced.
4. Click **Credit Memo** → submit the refund.

The extension calls `POST /api/pay/refund` with the original `trxId`.

---

## Troubleshooting

| Issue | Solution |
|---|---|
| "Payment method not showing" | Verify API Key and Merchant ID are filled in. Flush cache. |
| "Unable to initiate payment" | Check `var/log/exception.log` and enable Debug Mode. |
| "Webhook not received" | Verify the webhook URL is reachable from Easy Payment servers. |
| "Payment verified but order not updated" | Check `var/log/system.log` for webhook processing errors. |

---

## Support

- 📧 Email: dev@easypayment.io
- 🐛 Issues: [GitHub Issues](https://github.com/easy-payment/magento-extension/issues)
- 📖 Docs: [Easy Payment Documentation](https://docs.easypayment.io)

---

## License

MIT © Easy Payment
