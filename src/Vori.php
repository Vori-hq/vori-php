<?php
// VORI payments for PHP servers: create and look up crypto payments, and check webhooks.
// PHP 7.4+ with the curl and json extensions. One file: use Composer, or just require it.
// Docs: https://docs.vorihq.com
declare(strict_types=1);

namespace Vori;

/** Everything this package throws for a failed request or webhook. */
class VoriException extends \RuntimeException
{
    /** Set by createPayment: use it again to repeat the same payment safely. */
    public ?string $idempotencyKey = null;
}

/** No complete answer. After createPayment, the payment may or may not exist. */
class NetworkException extends VoriException {}

/** VORI answered with an error. */
class ApiException extends VoriException
{
    public int $status;
    /** Seconds, when VORI says how long to wait. */
    public ?int $retryAfter;

    public function __construct(int $status, string $message, ?int $retryAfter = null)
    {
        parent::__construct("$message (HTTP $status)", $status);
        $this->status = $status;
        $this->retryAfter = $retryAfter;
    }
}

/** 400 or 422: a value isn't allowed. */
class InvalidRequestException extends ApiException {}
/** 401: the API key is wrong or was replaced. */
class AuthenticationException extends ApiException {}
/** 403: this key can't do this, or the merchant is suspended. */
class ForbiddenException extends ApiException {}
/** 404: it doesn't exist, or this key can't see it. */
class NotFoundException extends ApiException {}
/** 409: for example, the idempotency key was used for a different payment. */
class ConflictException extends ApiException {}
/** 429: too many requests (see $retryAfter), or too many open payments ($retryAfter is null). */
class RateLimitException extends ApiException {}
/** 5xx: VORI is busy or has a problem. */
class ServerException extends ApiException {}
/** The signature is wrong or too old, or the body isn't a VORI event. Answer 400 and do nothing. */
class WebhookException extends VoriException {}

/**
 * A client for one merchant. Keep the API key on your server.
 *
 * Payments are arrays as VORI sends them. While a payment's status is "choosing", its coin fields are null or
 * missing, so read them with ?? null. If chain is set but address is null, VORI blocked the address: create a new payment.
 */
final class Client
{
    public const VERSION = '0.1.0';
    private const MAX_WAIT = 10; // seconds: a longer Retry-After is thrown as RateLimitException instead of holding up your server
    private const FIELDS = ['price', 'currency', 'accept', 'chain', 'asset', 'amount', 'reference', 'return_url'];
    private const ERRORS = [
        400 => InvalidRequestException::class, 401 => AuthenticationException::class, 403 => ForbiddenException::class,
        404 => NotFoundException::class, 409 => ConflictException::class, 422 => InvalidRequestException::class,
        429 => RateLimitException::class,
    ];

    private string $apiKey;
    private string $baseUrl;
    private float $timeout;
    private int $retries;

    /**
     * @param float $timeout seconds for each try
     * @param int $retries how often a failed request is repeated (0: never)
     */
    public function __construct(
        #[\SensitiveParameter]
        string $apiKey,
        string $baseUrl = 'https://vorihq.com',
        float $timeout = 15,
        int $retries = 2
    ) {
        if (!preg_match('/^gw_[A-Za-z0-9_-]+$/D', $apiKey)) {
            throw new \InvalidArgumentException('apiKey must be a VORI API key: it starts with "gw_" and has no spaces');
        }
        $url = parse_url($baseUrl) ?: [];
        $scheme = strtolower($url['scheme'] ?? '');
        $local = $scheme === 'http' && in_array(strtolower($url['host'] ?? ''), ['localhost', '127.0.0.1', '[::1]'], true);
        if (empty($url['host']) || isset($url['user']) || isset($url['query']) || isset($url['fragment']) || !($scheme === 'https' || $local)) {
            throw new \InvalidArgumentException('baseUrl must start with https:// (http:// only for localhost)');
        }
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
        $this->retries = $retries;
    }

    /** var_dump and print_r never show the key. */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl];
    }

    /** The key stays out of sessions and caches. */
    public function __serialize(): array
    {
        throw new \LogicException('Vori\Client holds an API key and cannot be serialized');
    }

    /**
     * Create a payment: price + currency (the customer picks the coin), or chain + asset + amount.
     *
     * The same idempotency key returns the same payment for 24 hours. Without one, a random key makes this call's
     * own retries safe, but calling createPayment again makes a second payment.
     *
     * @param array{price?: string, currency?: string, accept?: string[], chain?: string, asset?: string, amount?: string, reference?: string, return_url?: string} $params
     */
    public function createPayment(array $params, ?string $idempotencyKey = null): array
    {
        foreach ($params as $name => $value) {
            if (!in_array($name, self::FIELDS, true)) {
                throw new \InvalidArgumentException("unknown field $name: use " . implode(', ', self::FIELDS));
            }
            if (($name === 'price' || $name === 'amount') && $value !== null && !is_string($value)) {
                throw new \InvalidArgumentException("$name must be a string like \"25.00\": floats lose digits");
            }
        }
        $key = $idempotencyKey ?? bin2hex(random_bytes(16));
        if (!preg_match('/^[!-~]([ -~]{0,98}[!-~])?$/D', $key)) {
            throw new \InvalidArgumentException('idempotencyKey must be 1 to 100 plain characters (letters, digits, punctuation)');
        }
        try {
            return $this->json('POST', '/payments', $params, $key);
        } catch (VoriException $e) {
            $e->idempotencyKey = $key;
            throw $e;
        }
    }

    public function getPayment(string $id): array
    {
        return $this->json('GET', '/payments/' . self::id($id));
    }

    /** The newest payments first, 100 at most. For older ones use exportPayments. */
    public function listPayments(?string $status = null, int $limit = 50): array
    {
        return $this->json('GET', '/payments?' . self::query(['status' => $status, 'limit' => $limit]))['payments'];
    }

    /** Payments created between two dates ("2026-12-01", UTC, both included) as CSV text, oldest first. */
    public function exportPayments(string $since, string $until, ?string $status = null): string
    {
        $csv = $this->request('GET', '/payments/export?' . self::query(['since' => $since, 'until' => $until, 'status' => $status]));
        return strncmp($csv, "\u{FEFF}", 3) === 0 ? substr($csv, 3) : $csv;
    }

    /** Confirmed live payments between two dates in US dollars. Needs a live key. */
    public function paymentStats(string $since, string $until, string $tz = 'UTC'): array
    {
        return $this->json('GET', '/payments/stats?' . self::query(['since' => $since, 'until' => $until, 'tz' => $tz]));
    }

    /** Test payments only: "pay", "confirm" or "expire". Returns what the checkout page shows. Never retried. */
    public function simulatePayment(string $id, string $action): array
    {
        return $this->json('POST', '/pay/' . self::id($id) . '/simulate', ['action' => $action]);
    }

    private function json(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        $data = json_decode($this->request($method, $path, $body, $idempotencyKey), true);
        if (!is_array($data)) {
            throw new NetworkException("the answer wasn't from the VORI API: check baseUrl");
        }
        return $data;
    }

    private function request(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): string
    {
        $headers = ['Accept: application/json'];
        if (strncmp($path, '/payments', 9) === 0) { // /pay/... is public and gets no key
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        $options = [
            CURLOPT_URL => $this->baseUrl . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false, // following one would send the API key to another address
            CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_USERAGENT => 'vori-php/' . self::VERSION,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $sent = array_filter($body, static fn ($value) => $value !== null);
            $options[CURLOPT_POSTFIELDS] = json_encode((object) $sent, JSON_THROW_ON_ERROR);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        // A POST without an idempotency key could do its work twice, so it's never repeated.
        $retries = $method === 'GET' || $idempotencyKey !== null ? $this->retries : 0;
        for ($attempt = 0; ; $attempt++) {
            $wait = 0.5 * 2 ** $attempt;
            $after = '';
            $curl = curl_init();
            curl_setopt_array($curl, $options);
            curl_setopt($curl, CURLOPT_HEADERFUNCTION, static function ($curl, string $line) use (&$after): int {
                if (stripos($line, 'retry-after:') === 0) {
                    $after = trim(substr($line, 12));
                }
                return strlen($line);
            });
            $answer = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($answer === false) {
                $error = new NetworkException('no answer from VORI: ' . curl_error($curl));
            } elseif ($status >= 200 && $status < 300) {
                return $answer;
            } else {
                $error = self::apiError($status, $answer, preg_match('/^\d{1,6}$/D', $after) ? (int) $after : null);
                if ($status === 429 || $error->retryAfter) {
                    $wait = $error->retryAfter; // null (too many open payments): waiting won't help
                } elseif ($status < 500) {
                    $wait = null;
                }
            }
            if ($attempt >= $retries || $wait === null || $wait > self::MAX_WAIT) {
                throw $error;
            }
            usleep((int) ($wait * 1000000));
        }
    }

    private static function apiError(int $status, string $answer, ?int $retryAfter): ApiException
    {
        $data = json_decode($answer, true);
        $detail = is_array($data) ? $data['detail'] ?? null : null;
        $message = "VORI answered with status $status"; // a proxy's error page, for example
        if (is_array($detail) && is_string($detail['error'] ?? null)) {
            $message = $detail['error'];
        } elseif (is_array($detail) && isset($detail[0]['msg'])) { // 422: one entry per field
            $message = implode('; ', array_map(static function ($d): string {
                $loc = (array) ($d['loc'] ?? []);
                return end($loc) . ': ' . ($d['msg'] ?? '');
            }, $detail));
        }
        $class = self::ERRORS[$status] ?? ($status >= 500 ? ServerException::class : ApiException::class);
        return new $class($status, $message, $retryAfter);
    }

    private static function id(string $id): string
    {
        if (!preg_match('/^pay_[A-Za-z0-9_-]+$/D', $id)) {
            throw new \InvalidArgumentException('id must be a VORI payment ID: it starts with "pay_"');
        }
        return $id;
    }

    private static function query(array $params): string
    {
        return http_build_query($params, '', '&'); // leaves out null
    }
}

final class Webhook
{
    /**
     * True if the Gateway-Signature header is valid and at most $tolerance seconds old.
     *
     * @param string $rawBody the request body exactly as it arrived: file_get_contents('php://input')
     */
    public static function verify(
        string $rawBody,
        ?string $signature,
        #[\SensitiveParameter]
        string $secret,
        int $tolerance = 300
    ): bool {
        if (strncmp($secret, 'whsec_', 6) !== 0) {
            throw new \InvalidArgumentException('secret must be your webhook signing secret: it starts with "whsec_"');
        }
        $fields = [];
        foreach (explode(',', (string) $signature) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) === 2) {
                $fields[$pair[0]] = $pair[1];
            }
        }
        $timestamp = $fields['t'] ?? '';
        if (!preg_match('/^\d{1,12}$/D', $timestamp) || abs(time() - (int) $timestamp) > $tolerance) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret), $fields['v1'] ?? '');
    }

    /** Checks the signature, then returns ['event' => 'payment.confirmed', 'payment' => [...]]. Throws WebhookException if it isn't genuine. */
    public static function parse(
        string $rawBody,
        ?string $signature,
        #[\SensitiveParameter]
        string $secret,
        int $tolerance = 300
    ): array {
        if (!self::verify($rawBody, $signature, $secret, $tolerance)) {
            throw new WebhookException('the webhook signature is wrong or too old');
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event) || !is_string($event['event'] ?? null) || !is_array($event['payment'] ?? null)) {
            throw new WebhookException("the webhook body isn't a VORI event");
        }
        return $event;
    }
}

final class Assets
{
    /** Every coin VORI supports. What one merchant can take depends on their wallet; VORI refuses the rest with a clear message. */
    public const ALL = [
        ['chain' => 'BTC', 'asset' => 'BTC', 'decimals' => 8, 'confirmations' => 2, 'contract' => null, 'test' => false],
        ['chain' => 'LTC', 'asset' => 'LTC', 'decimals' => 8, 'confirmations' => 6, 'contract' => null, 'test' => false],
        ['chain' => 'DOGE', 'asset' => 'DOGE', 'decimals' => 8, 'confirmations' => 6, 'contract' => null, 'test' => false],
        ['chain' => 'ETH', 'asset' => 'ETH', 'decimals' => 18, 'confirmations' => 12, 'contract' => null, 'test' => false],
        ['chain' => 'ETH', 'asset' => 'USDT', 'decimals' => 6, 'confirmations' => 12, 'contract' => '0xdAC17F958D2ee523a2206206994597C13D831ec7', 'test' => false],
        ['chain' => 'ETH', 'asset' => 'USDC', 'decimals' => 6, 'confirmations' => 12, 'contract' => '0xA0b86991c6218b36c1d19D4a2e9Eb0cE3606eB48', 'test' => false],
        ['chain' => 'BSC', 'asset' => 'BNB', 'decimals' => 18, 'confirmations' => 15, 'contract' => null, 'test' => false],
        ['chain' => 'BSC', 'asset' => 'USDT', 'decimals' => 18, 'confirmations' => 15, 'contract' => '0x55d398326f99059fF775485246999027B3197955', 'test' => false],
        ['chain' => 'BSC', 'asset' => 'USDC', 'decimals' => 18, 'confirmations' => 15, 'contract' => '0x8AC76a51cc950d9822D68b83fE1Ad97B32Cd580d', 'test' => false],
        ['chain' => 'TRX', 'asset' => 'TRX', 'decimals' => 6, 'confirmations' => 20, 'contract' => null, 'test' => false],
        ['chain' => 'TRX', 'asset' => 'USDT', 'decimals' => 6, 'confirmations' => 20, 'contract' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 'test' => false],
        ['chain' => 'SOL', 'asset' => 'SOL', 'decimals' => 9, 'confirmations' => 1, 'contract' => null, 'test' => false],
        ['chain' => 'SOL', 'asset' => 'USDT', 'decimals' => 6, 'confirmations' => 1, 'contract' => 'Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB', 'test' => false],
        ['chain' => 'SOL', 'asset' => 'USDC', 'decimals' => 6, 'confirmations' => 1, 'contract' => 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v', 'test' => false],
        ['chain' => 'SEPOLIA', 'asset' => 'ETH', 'decimals' => 18, 'confirmations' => 3, 'contract' => null, 'test' => true],
        ['chain' => 'SEPOLIA', 'asset' => 'USDT', 'decimals' => 6, 'confirmations' => 3, 'contract' => '0xaA8E23Fb1079EA71e0a56F48a2aA51851D8433D0', 'test' => true],
        ['chain' => 'SEPOLIA', 'asset' => 'USDC', 'decimals' => 6, 'confirmations' => 3, 'contract' => '0x1c7D4B196Cb0C7B01d743Fbc6116a902379C7238', 'test' => true],
        ['chain' => 'NILE', 'asset' => 'TRX', 'decimals' => 6, 'confirmations' => 20, 'contract' => null, 'test' => true],
        ['chain' => 'NILE', 'asset' => 'USDT', 'decimals' => 6, 'confirmations' => 20, 'contract' => 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf', 'test' => true],
        ['chain' => 'SOLDEV', 'asset' => 'SOL', 'decimals' => 9, 'confirmations' => 1, 'contract' => null, 'test' => true],
        ['chain' => 'SOLDEV', 'asset' => 'USDC', 'decimals' => 6, 'confirmations' => 1, 'contract' => '4zMMC9srt5Ri5X14GAgXhaHii3GnPAEERYPJgZJDncDU', 'test' => true],
    ];
}
