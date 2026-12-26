<?php
// php tests/run.php: against a fake server on this computer, then (when VORI_TEST_URL is set) against a running VORI API.
declare(strict_types=1);

error_reporting(E_ALL);
set_error_handler(static function (int $type, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $type)) return false;
    throw new ErrorException($message, 0, $type, $file, $line);
});
require __DIR__ . '/../src/Vori.php';

use Vori\Client;
use Vori\Webhook;

const KEY = 'gw_test_SECRETKEY';
const SECRET = 'whsec_SECRETSECRET';
const CHOOSING = ['id' => 'pay_a', 'status' => 'choosing', 'chain' => null, 'address' => null, 'amount' => null, 'price' => '25.00'];

function same($want, $got, string $what = ''): void
{
    if ($want !== $got) throw new Exception("$what: expected " . var_export($want, true) . ', got ' . var_export($got, true));
}

function fails(string $class, callable $call): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        if (!$e instanceof $class) throw new Exception("expected $class, got " . get_class($e) . ': ' . $e->getMessage());
        same(false, strpos($e->getMessage(), KEY), 'the key is in the error');
        return $e;
    }
    throw new Exception("expected $class, got no error");
}

$folder = sys_get_temp_dir() . '/vori-php-' . bin2hex(random_bytes(4));
mkdir($folder);
$fake = proc_open([PHP_BINARY, __DIR__ . '/fake.php', $folder], [], $pipes);
register_shutdown_function(static function () use ($fake, $folder): void {
    proc_terminate($fake);
    proc_close($fake);
    array_map('unlink', glob("$folder/*"));
    rmdir($folder);
});
for ($i = 0; !is_file("$folder/port") && $i < 200; $i++) usleep(50000);
$url = 'http://127.0.0.1:' . file_get_contents("$folder/port");
$client = new Client(KEY, $url);

$answers = static function (array ...$list) use ($folder): void {
    file_put_contents("$folder/seen", '');
    file_put_contents("$folder/answers.json", json_encode($list));
};
$seen = static function () use ($folder): array {
    return array_map(static fn ($line) => json_decode($line, true), file("$folder/seen", FILE_IGNORE_NEW_LINES));
};
$header = static fn (array $request, string $name): ?string => preg_match("/^$name: (.+?)\r?$/mi", $request[0], $m) ? $m[1] : null;
$keys = static fn (): array => array_map(static fn ($r) => $header($r, 'idempotency-key'), $seen());
$create = static fn (): array => $client->createPayment(['price' => '25.00', 'currency' => 'USD']);
$get = static fn (): array => $client->getPayment('pay_a');

$tests = [];
$tests['create sends only what was given'] = static function () use ($answers, $client, $seen, $header): void {
    $answers([201, [], CHOOSING]);
    $sent = ['price' => '25.00', 'currency' => 'USD', 'reference' => 'Zoë 1'];
    same(CHOOSING, $client->createPayment($sent + ['return_url' => null], 'order-1'));
    [$request] = $seen();
    same(0, strpos($request[0], 'POST /payments HTTP'));
    same($sent, json_decode($request[1], true));
    same('Bearer ' . KEY, $header($request, 'authorization'));
    same('order-1', $header($request, 'idempotency-key'));
    same('application/json', $header($request, 'content-type'));
    same('vori-php/' . Client::VERSION, $header($request, 'user-agent'));
};
$tests['retries repeat the same key'] = static function () use ($answers, $create, $keys, $seen): void {
    $answers([503, ['Retry-After' => 1], ['detail' => ['error' => 'busy']]], ['drop'], [200, [], CHOOSING], [201, [], CHOOSING]);
    $create();
    $first = $keys();
    same(3, count($first));
    same(1, count(array_unique($first)));
    same(true, strlen($first[0]) > 20);
    same(true, $seen()[1][2] - $seen()[0][2] >= 0.95, 'waits as long as Retry-After says');
    $create();
    same(false, $keys()[3] === $first[0], 'a new call is a new payment');
};
$tests['no answer'] = static function () use ($answers, $create, $keys): void {
    $answers(['drop'], ['drop'], ['drop']);
    $e = fails(Vori\NetworkException::class, $create);
    same(array_fill(0, 3, $e->idempotencyKey), $keys());
};
$tests['timeout'] = static function () use ($answers, $url): void {
    $answers(['slow']);
    fails(Vori\NetworkException::class, static fn () => (new Client(KEY, $url, 0.2, 0))->getPayment('pay_a'));
};
$tests['rate limit'] = static function () use ($answers, $get, $seen): void {
    $answers([429, ['Retry-After' => 1], ['detail' => ['error' => 'too many']]], [200, [], CHOOSING]);
    $get();
    same(2, count($seen()));
    $answers([429, ['Retry-After' => 60], ['detail' => ['error' => 'too many']]]); // too long to hold up a server
    same(60, fails(Vori\RateLimitException::class, $get)->retryAfter);
    $answers([429, [], ['detail' => ['error' => '100 open test payments']]]); // waiting won't help
    same(null, fails(Vori\RateLimitException::class, $get)->retryAfter);
    same(1, count($seen()));
};
$tests['simulate is public and never repeated'] = static function () use ($answers, $client, $seen, $header): void {
    $answers([503]);
    fails(Vori\ServerException::class, static fn () => $client->simulatePayment('pay_a', 'confirm'));
    same(1, count($seen()));
    same(0, strpos($seen()[0][0], 'POST /pay/pay_a/simulate HTTP'));
    same('{"action":"confirm"}', $seen()[0][1]);
    same(null, $header($seen()[0], 'authorization'));
};
$tests['redirects are not followed'] = static function () use ($answers, $get, $seen, $url): void {
    $answers([302, ['Location' => "$url/elsewhere"]]);
    same(302, fails(Vori\ApiException::class, $get)->status);
    same(1, count($seen()));
};
$tests['errors'] = static function () use ($answers, $get): void {
    $kinds = [400 => 'InvalidRequest', 401 => 'Authentication', 403 => 'Forbidden', 404 => 'NotFound', 409 => 'Conflict', 422 => 'InvalidRequest'];
    foreach ($kinds as $status => $kind) {
        $answers([$status, [], ['detail' => ['error' => 'why']]]);
        $e = fails("Vori\\{$kind}Exception", $get);
        same([$status, "why (HTTP $status)"], [$e->status, $e->getMessage()]);
    }
    $answers([422, [], ['detail' => [['loc' => ['body', 'price'], 'msg' => 'Input should be a valid string']]]]);
    same('price: Input should be a valid string (HTTP 422)', fails(Vori\InvalidRequestException::class, $get)->getMessage());
    $answers(...array_fill(0, 3, [502, [], '<html>Bad gateway</html>']));
    same(502, fails(Vori\ServerException::class, $get)->status);
    foreach (['<html>', 'null', '"x"'] as $body) { // baseUrl points at some other website
        $answers([200, [], $body]);
        fails(Vori\NetworkException::class, $get);
    }
};
$tests['lists and export'] = static function () use ($answers, $client, $seen): void {
    $answers([200, [], ['payments' => [CHOOSING]]], [200, [], "\u{FEFF}created_at,id\r\n"], [200, [], ['unit' => 'day']]);
    same([CHOOSING], $client->listPayments('choosing', 5));
    same("created_at,id\r\n", $client->exportPayments('2026-12-01', '2026-12-31'));
    $client->paymentStats('2026-12-01', '2026-12-31', 'Africa/Lagos');
    same(['/payments?status=choosing&limit=5', '/payments/export?since=2026-12-01&until=2026-12-31',
        '/payments/stats?since=2026-12-01&until=2026-12-31&tz=Africa%2FLagos'], array_map(static fn ($r) => explode(' ', $r[0])[1], $seen()));
};
$tests['bad input sends nothing'] = static function () use ($answers, $client, $seen, $url): void {
    $answers();
    $bad = InvalidArgumentException::class;
    foreach ([['price' => 25], ['price' => 25.5], ['amount' => 1.0], ['price' => '25', 'referance' => 'x']] as $params) {
        fails($bad, static fn () => $client->createPayment($params));
    }
    foreach (['', str_repeat('x', 101), "a\r\nX: 1", "a\n", 'é'] as $key) fails($bad, static fn () => $client->createPayment(['price' => '25'], $key));
    foreach (['', '../accounts/me', 'pay_a/../b', "pay_a\n"] as $id) fails($bad, static fn () => $client->getPayment($id));
    foreach (['', 'gws_session', "gw_a\r\nX: 1", "gw_a\n"] as $key) fails($bad, static fn () => new Client($key));
    foreach (['http://vorihq.com', 'vorihq.com', 'https://u:p@vorihq.com', 'ftp://localhost', 'http://localhost.evil.com', ''] as $base) {
        fails($bad, static fn () => new Client(KEY, $base));
    }
    same([], $seen());
    same(false, strpos(print_r($client, true) . json_encode($client), KEY), 'the key is shown');
    fails(LogicException::class, static fn () => serialize($client));
};

$body = json_encode(['event' => 'payment.confirmed', 'payment' => ['id' => 'pay_a', 'merchant_name' => 'Zoë']], JSON_UNESCAPED_UNICODE);
$sign = static function (?string $of = null, string $secret = SECRET, int $age = 0) use ($body): string {
    $t = time() - $age;
    return "t=$t,v1=" . hash_hmac('sha256', "$t." . ($of ?? $body), $secret);
};
$tests['webhook: genuine'] = static function () use ($body, $sign): void {
    same('Zoë', Webhook::parse($body, $sign(), SECRET)['payment']['merchant_name']);
    same(true, Webhook::verify($body, $sign(null, SECRET, 290), SECRET));
    same(true, Webhook::verify($body, $sign(null, SECRET, 900), SECRET, 1000));
};
$tests['webhook: refused'] = static function () use ($body, $sign): void {
    $good = $sign();
    [$t] = explode(',', $good);
    $bad = [["$body ", $good], [$body, $sign(null, 'whsec_other')], [$body, $sign(null, SECRET, 400)], [$body, $sign(null, SECRET, -400)],
        [$body, strtoupper($good)], [$body, substr($good, 0, -1)]];
    foreach ([null, '', 'garbage', 't=1', 'v1=a', 't=x,v1=y', 't=' . str_repeat('9', 5000) . ',v1=a', "$t,v1=é", $t] as $h) $bad[] = [$body, $h];
    foreach ($bad as [$text, $h]) {
        same(false, Webhook::verify($text, $h, SECRET), (string) $h);
        fails(Vori\WebhookException::class, static fn () => Webhook::parse($text, $h, SECRET));
    }
    foreach (['not json', '[]', '{"event":"x"}', '{"event":1,"payment":{}}'] as $text) { // signed, but no event
        fails(Vori\WebhookException::class, static fn () => Webhook::parse($text, $sign($text), SECRET));
    }
    foreach (['', 'secret'] as $secret) { // an unset setting must never mean "accept anything"
        fails(InvalidArgumentException::class, static fn () => Webhook::verify($body, $sign(null, $secret), $secret));
    }
};

if (getenv('VORI_TEST_URL')) {
    $base = getenv('VORI_TEST_URL');
    $vori = new Client(getenv('VORI_TEST_KEY'), $base);
    $live = new Client(getenv('VORI_TEST_LIVE_KEY'), $base, 15, 0);
    $secret = getenv('VORI_TEST_WEBHOOK_SECRET');
    $days = [gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d', time() + 86400)];
    $shop = static fn (string $path, array $p): array => json_decode(file_get_contents(getenv('VORI_TEST_SHOP') . "/$path?id={$p['id']}"), true);
    $fixed = ['chain' => 'SEPOLIA', 'asset' => 'USDC', 'amount' => '12.50'];

    $tests['live: a price order'] = static function () use ($vori, $base): void {
        $order = ['price' => '25', 'currency' => 'USD', 'reference' => 'order-1042', 'return_url' => 'https://shop.example/1042'];
        $key = 'order-' . bin2hex(random_bytes(8));
        $payment = $vori->createPayment($order, $key);
        same(['choosing', '25.00', null, true], [$payment['status'], $payment['price'], $payment['address'], $payment['test']]);
        same(true, in_array('SEPOLIA/USDC', $payment['accept'], true));
        same("$base/pay/{$payment['id']}", $payment['checkout_url']);
        same($payment, $vori->createPayment($order, $key));
        fails(Vori\ConflictException::class, static fn () => $vori->createPayment(['price' => '26'] + $order, $key));
        same($payment, $vori->getPayment($payment['id']));
        same(true, in_array($payment, $vori->listPayments('choosing'), true));
    };
    $tests['live: paid, with its webhook'] = static function () use ($vori, $fixed, $shop, $secret, $days): void {
        $payment = $vori->createPayment($fixed + ['reference' => '=order Zoë']);
        same(['pending', '12.5', '0'], [$payment['status'], $payment['amount'], $payment['amount_received']]);
        same(0, strpos($payment['address'], '0x'));
        same('confirmed', $vori->simulatePayment($payment['id'], 'confirm')['status']);
        $sent = $shop('webhook', $payment);
        $event = Webhook::parse($sent['body'], $sent['signature'], $secret);
        same('payment.confirmed', $event['event']);
        same(true, $event['payment'] == $vori->getPayment($payment['id']), 'the webhook has the same payment'); // ==: keys in another order
        same(false, Webhook::verify(str_replace('12.5', '99.5', $sent['body']), $sent['signature'], $secret));
        $csv = $vori->exportPayments($days[0], $days[1], 'confirmed');
        same(0, strpos($csv, 'created_at,confirmed_at,id,'));
        same(true, strpos($csv, "{$payment['id']},'=order Zoë,confirmed") !== false, $csv);
        fails(Vori\ConflictException::class, static fn () => $vori->simulatePayment($payment['id'], 'pay'));
    };
    $tests['live: a blocked address'] = static function () use ($vori, $fixed, $shop): void {
        $payment = $vori->createPayment($fixed);
        $shop('tamper', $payment);
        $payment = $vori->getPayment($payment['id']);
        same(['SEPOLIA', null, null], [$payment['chain'], $payment['address'], $payment['address_url']]);
    };
    $tests['live: errors'] = static function () use ($vori, $base, $days): void {
        fails(Vori\AuthenticationException::class, static fn () => (new Client('gw_wrong', $base))->listPayments());
        fails(Vori\ForbiddenException::class, static fn () => $vori->paymentStats(...$days));
        fails(Vori\NotFoundException::class, static fn () => $vori->getPayment('pay_missing'));
        fails(Vori\InvalidRequestException::class, static fn () => $vori->createPayment(['chain' => 'BTC', 'asset' => 'BTC', 'amount' => '1']));
        fails(Vori\InvalidRequestException::class, static fn () => $vori->createPayment(['price' => '25.001', 'currency' => 'USD']));
        fails(Vori\InvalidRequestException::class, static fn () => $vori->createPayment(['price' => '25', 'currency' => ['USD']])); // 422
    };
    $tests['live: stats until the rate limit'] = static function () use ($live, $days): void {
        $stats = $live->paymentStats($days[0], $days[1], 'Africa/Lagos');
        same(['day', '0.00', 3], [$stats['unit'], $stats['total_usd'], count($stats['buckets'])]);
        $e = fails(Vori\RateLimitException::class, static function () use ($live, $days): void {
            for ($i = 0; $i < 130; $i++) $live->paymentStats(...$days); // two windows' worth, in case one ends meanwhile
        });
        same(true, $e->retryAfter >= 1 && $e->retryAfter <= 60);
    };
} else {
    echo "live tests skipped: VORI_TEST_URL is not set\n";
}

$failed = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo "ok    $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL  $name: ", get_class($e), ': ', $e->getMessage(), ' (line ', $e->getLine(), ")\n";
    }
}
echo 'PHP ', PHP_VERSION, ': ', count($tests) - $failed, ' passed, ', $failed, " failed\n";
exit($failed ? 1 : 0);
