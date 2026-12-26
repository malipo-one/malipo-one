# Malipo One PHP SDK

Official PHP client for the [Malipo One](https://malipo.one) payments API — mobile money collection, payment links, refunds and balances for Tanzania.

## Requirements

- PHP 8.1+
- Composer

## Installation

```bash
composer require malipo-one/php-sdk
```

## Quick Start

```php
use MalipoOne\Client;

$malipo = new Client(
    clientId:     'your-client-id',
    clientSecret: 'your-client-secret',
);
```

Tokens are fetched and cached automatically. You never call `/oauth/token` yourself.

---

## Payment Links

Create a hosted payment page and share the URL with your customer:

```php
// Fixed-amount link (must be paid exactly; single payment, closes once paid)
$link = $malipo->paymentLinks()->create([
    'title'       => 'Invoice #1234',
    'amount'      => 50000,
    'business_id' => 12,           // optional — auto-creates invoice
    'description' => 'Web design services',
    'expires_at'  => '2026-12-31T23:59:59+03:00',
]);

echo $link['data']['url'];        // https://malipo.one/pay/ABCD1234
echo $link['data']['reference'];  // ABCD1234
echo $link['data']['status'];     // pending | paid | expired | cancelled
echo $link['data']['invoice_created']; // true

// Reusable link for contributions or donations: no fixed amount + `multiple`.
// Takes any number of payments and stays `pending` until it expires or is deactivated.
$link = $malipo->paymentLinks()->create([
    'title'        => 'Donate to Our Cause',
    'payment_mode' => 'multiple',
]);

// Retrieve a link by reference — poll `status` (or use a `payment.success`
// webhook) to confirm payment server-side. Do not treat a customer merely
// reaching `success_url` as proof of payment; that redirect is not signed
// or otherwise verifiable on its own.
$link = $malipo->paymentLinks()->get('ABCD1234');
```

The payer can cancel from the hosted page itself (there is no merchant
cancel endpoint). Cancelling redirects them to `cancel_url` if you set one,
sets `status` to `cancelled`, and closes the link.

---

## Payments (USSD Push)

Send a payment prompt directly to a customer's phone.

> Direct collection is being rolled out. Until it is enabled, `initiate()` fails with
> HTTP 503 and the error code `not_available`; use payment links meanwhile.

**CRDB has no
USSD-push rail** — `operator: 'CRDB'` here will queue but never actually
complete, because there's no PIN prompt for the customer to approve. For
CRDB, use [Payment Links](#payment-links) instead: it gives the customer a
hosted page with a reference to pay against on any CRDB channel (SimBanking,
internet banking, agent, branch), and settles automatically once CRDB
confirms it.

```php
use Ramsey\Uuid\Uuid;

$payment = $malipo->payments()->initiate(
    params: [
        'amount'    => 50000,
        'currency'  => 'TZS',
        'phone'     => '+255700000001',
        'reference' => 'INV-2025-001',
        'operator'  => 'MPESA',         // MPESA | TIGOPESA | HALOPESA | AIRTEL | CRDB
    ],
    idempotencyKey: Uuid::uuid4()->toString()
);

// Poll until status changes from pending (or use webhooks)
$payment = $malipo->payments()->get($payment['data']['id']);
echo $payment['data']['status']; // pending | success | failed

// List payments
$payments = $malipo->payments()->list(['status' => 'SUCCESS', 'per_page' => 10]);
```

---

## Refunds

```php
use Ramsey\Uuid\Uuid;

$refund = $malipo->refunds()->create(
    params: [
        'payment_id' => '9d3c8b12-4e6a-4a1f-b2c3-1d2e3f4a5b6c',
        'reason'     => 'Customer requested cancellation.',
        'amount'     => 25000, // omit for full refund
    ],
    idempotencyKey: Uuid::uuid4()->toString()
);
```

Until refunds are enabled, `create()` fails with HTTP 503 `not_available`. Refunds are
processed asynchronously: listen for the `refund.processed` webhook.

---

## Balance

```php
$balance = $malipo->balance()->get();
```

---

## Webhooks

Register a URL in your merchant dashboard and choose the events to receive. Verify
every delivery against the **raw** request body before trusting it:

```php
use MalipoOne\Webhook;

$payload = file_get_contents('php://input');

if (! Webhook::verify($payload, $_SERVER['HTTP_X_MALIPO_SIGNATURE'] ?? '', 'whsec_...')) {
    http_response_code(400);
    exit;
}

$event = $_SERVER['HTTP_X_MALIPO_EVENT']; // the event name is in the header, not the body
$data  = json_decode($payload, true);
```

| Event | Sent when | Body fields |
|---|---|---|
| `payment.success` | A payment link is paid, or an API payment succeeds | `id`, `reference`, `amount`, `currency`, `status`, `phone`, `operator`, `transid` |
| `payment.failed` | An API payment fails | same as above |
| `refund.processed` | A refund finishes (`status`: `processed` or `failed`) | `id`, `payment_id`, `amount`, `currency`, `status`, `reason` |

For a payment link, `id` and `reference` are those of the **link**. A reusable link sends
one event per payment, so use `transid` to tell payments apart.

Reply with a `2xx` status within 10 seconds. A delivery that cannot connect or times out
is tried up to 3 times; a non-`2xx` reply is not retried.

---

## Error Handling

```php
use MalipoOne\Exceptions\AuthenticationException;
use MalipoOne\Exceptions\MalipoOneException;
use MalipoOne\Exceptions\ValidationException;

try {
    $link = $malipo->paymentLinks()->create(['title' => 'Test']);
} catch (ValidationException $e) {
    // 422 — field-level errors
    foreach ($e->getFieldErrors() as $field => $messages) {
        echo "$field: " . implode(', ', $messages) . "\n";
    }
} catch (AuthenticationException $e) {
    // 401 — bad credentials or revoked client
    echo "Auth failed: " . $e->getMessage();
} catch (MalipoOneException $e) {
    // Everything else. getStatusCode() is 0 if no response was received.
    echo "API error {$e->getStatusCode()} {$e->getErrorCode()}: " . $e->getMessage();
}
```

`getErrorCode()` returns the API's machine-readable code, and `getRetryAfter()` the
seconds to wait when the API sends `Retry-After`.

| HTTP | Code | Meaning |
|---|---|---|
| 401 | `unauthenticated` | Missing, invalid or expired token |
| 403 | `access_denied` | Merchant account is not approved |
| 403 | `contract_required` | No active signed contract |
| 403 | `ip_allowlist_required` | No allowed IP address is configured |
| 403 | `ip_not_allowed` | Request came from an IP that is not on your allowlist |
| 404 | `not_found` | Resource does not exist |
| 409 | `duplicate_reference` | Payment reference already used |
| 409 | `request_in_progress` | First request with this idempotency key is still running |
| 422 | `validation_error` | Field validation failed |
| 422 | `missing_idempotency_key` | Key missing or longer than 255 characters |
| 422 | `idempotency_key_reused` | Key already used with a different request |
| 422 | `invalid_state` | The payment cannot be refunded |
| 422 | `invalid_amount` | Refund exceeds the refundable balance |
| 429 | `too_many_requests` | Over 60 requests (or 30 token requests) per minute |
| 500 | `server_error` | Internal error |
| 503 | `not_available` | Direct collection or refunds are not enabled yet |

All 422 codes raise `ValidationException`.

### IP allowlist

Add your servers' public IP addresses in the merchant dashboard. The allowlist applies to
the token request and every API call; in production an account with no allowed IP is refused.

---

## Custom Base URL

```php
$malipo = new Client(
    clientId:     'your-client-id',
    clientSecret: 'your-client-secret',
    baseUrl:      'https://localhost/one/public_html', // a sub-folder is kept
);
```

---

## License

MIT © [Malipo One](https://malipo.one)
