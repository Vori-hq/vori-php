# VORI for PHP

Take crypto payments on your PHP site with [VORI](https://vorihq.com). The coins go straight to your own wallet: VORI never holds your keys or your money. This package creates payments, looks them up and checks webhooks. It can't move money.

PHP 7.4 or newer with the `curl` and `json` extensions. No other packages.

## Install

In a folder with a `composer.json` (`composer init` makes one):

```bash
composer config repositories.vori vcs https://github.com/Vori-hq/vori-php
composer require vori-hq/vori:^0.1.0
```

The first command tells Composer to get the package from this repository. VORI isn't on Packagist yet, so don't skip it.

Without Composer, copy `src/Vori.php` to your server and use `require 'Vori.php';`.

## Create a payment

Get a test key in your VORI wallet first: open your shop in the **Merchants** tab, then **Merchant settings**, **API keys** and **New test key**. Keep keys on your server, never in a web page or in git.

```php
<?php
require 'vendor/autoload.php';

$vori = new Vori\Client((string) getenv('GATEWAY_API_KEY'));

$payment = $vori->createPayment(
    ['price' => '25.00', 'currency' => 'USD', 'reference' => 'order-1042'], // the customer picks the coin
    'order-1042' // idempotency key
);
echo $payment['id'], ' ', $payment['checkout_url'];
```

Save the payment's `id` with your order before you send the customer to `checkout_url`.

The idempotency key stops a double click from creating two payments: the same key returns the same payment for 24 hours, even if it has expired. Use a new key when the customer starts again, such as `order-1042-2`. If you leave it out, a retry inside the package is still safe, but calling `createPayment` again makes a second payment.

To set the coin and amount yourself, send `chain`, `asset` and `amount` in place of `price` and `currency`:

```php
$vori->createPayment(['chain' => 'TRX', 'asset' => 'USDT', 'amount' => '12.50', 'reference' => 'order-1042']);
```

These are the coins you can send. A live key takes real coins only, and a test key takes test coins only.

| Network | `chain` | `asset` |
|---|---|---|
| Bitcoin | `BTC` | `BTC` |
| Litecoin | `LTC` | `LTC` |
| Dogecoin | `DOGE` | `DOGE` |
| Ethereum | `ETH` | `ETH`, `USDT`, `USDC` |
| BNB Smart Chain | `BSC` | `BNB`, `USDT`, `USDC` |
| Tron | `TRX` | `TRX`, `USDT` |
| Solana | `SOL` | `SOL`, `USDT`, `USDC` |
| Test: Ethereum Sepolia | `SEPOLIA` | `ETH`, `USDT`, `USDC` |
| Test: Tron Nile | `NILE` | `TRX`, `USDT` |
| Test: Solana devnet | `SOLDEV` | `SOL`, `USDC` |

Your shop can take the coins its wallet is set up for. VORI refuses the others with a message that says why. In code, the same list is `Vori\Assets::ALL`.

Prices and amounts are always strings, because numbers with decimals can lose digits.

## Handle the webhook

VORI calls your server when a payment changes. Set the address and copy the signing secret in **Merchant settings**, then **Webhooks**.

```php
<?php
require 'vendor/autoload.php';

try {
    // The raw body, not $_POST: the signature covers the text exactly as it arrived.
    $event = Vori\Webhook::parse(
        file_get_contents('php://input'),
        $_SERVER['HTTP_GATEWAY_SIGNATURE'] ?? null,
        (string) getenv('GATEWAY_WEBHOOK_SECRET')
    );
} catch (Vori\WebhookException $e) {
    http_response_code(400);
    exit;
}
$payment = $event['payment'];
if ($event['event'] === 'payment.confirmed' && !$payment['test']) {
    // Find the order you saved $payment['id'] with. Check that $payment['price'] and $payment['currency']
    // match it, then mark it as paid once.
}
http_response_code(200);
```

- Deliver only on `payment.confirmed`, never because the customer came back to your shop.
- The same message can arrive twice. Mark the order as paid only if it isn't yet, in one database transaction.
- VORI writes prices with two decimals: `"25"` comes back as `"25.00"`.
- Anyone with the checkout link can mark a *test* payment as paid, so your real shop must ignore payments where `test` is true.

## Other requests

```php
$vori->getPayment('pay_...');
$vori->listPayments('confirmed', 20);
$csvText = $vori->exportPayments('2026-12-01', '2026-12-31', 'confirmed');
$vori->paymentStats('2026-12-01', '2026-12-31', 'Africa/Lagos');
```

The API lists the newest 100 payments at most. For older ones, use the export: its text starts with the column names, and cells that could run as a formula in a spreadsheet start with an apostrophe.

`paymentStats` needs a live key. A test key gets `ForbiddenException`.

## Read a payment

You get the payment exactly as VORI sends it. [See every field](https://docs.vorihq.com/api-reference/payments#the-payment-object).

- While the customer picks a coin, `status` is `choosing`, `chain`, `asset`, `address` and `amount` are `null`, and fields such as `amount_received` are missing. Read those with `$payment['amount_received'] ?? null`.
- If `chain` is set but `address` is `null`, VORI blocked the address as a safety measure. Don't take that payment: create a new one with a new idempotency key.
- VORI can add new fields, statuses and events. Ignore any you don't know.

## Errors

| Error | When |
|---|---|
| `InvalidRequestException` | `400` or `422`: a value isn't allowed. The message says which. |
| `AuthenticationException` | `401`: the key is wrong or was replaced |
| `ForbiddenException` | `403`: this key can't do this, or the merchant is suspended |
| `NotFoundException` | `404`: it doesn't exist, or this key can't see it |
| `ConflictException` | `409`: the idempotency key was used for a different payment, or a test payment is past this step |
| `RateLimitException` | `429`: too many requests, or too many open payments |
| `ServerException` | `5xx`: VORI is busy or has a problem |
| `NetworkException` | No answer. The payment may or may not exist. |
| `WebhookException` | The signature is wrong or too old. Answer `400`. |

They are in the `Vori` namespace, and all of them are a `VoriException`. Answers from VORI are also an `ApiException`, with `$status` and `$retryAfter` (seconds, or `null`). After a failed `createPayment`, `$e->idempotencyKey` holds the key that was used: send it again to get the same payment, not a second one.

A mistake in your code, such as a float as a price, throws `InvalidArgumentException` before anything is sent.

By default a request waits 15 seconds, and is repeated up to 2 times after no answer, a `5xx`, or a `429` that asks for 10 seconds or less. Creating a payment repeats with the same idempotency key, so it can't create two. Change this with `new Vori\Client($key, 'https://vorihq.com', 30, 0)`: the address, the timeout and the repeats.

## Test it

A test key uses test coins that are worth nothing. You can move a test payment along yourself:

```php
$vori->simulatePayment($payment['id'], 'confirm'); // or 'pay', or 'expire'; the payment needs a coin first
```

Your webhook then gets a real, signed message. [See the go-live checklist](https://docs.vorihq.com/guides/sandbox#go-live).

To run this package's own tests: `php tests/run.php`

## Licence

MIT. See [LICENSE](LICENSE).
