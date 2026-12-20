<?php

declare(strict_types=1);

namespace OhnPay\Whmcs\Tests;

use OhnPay\Exception\ConnectionException;
use OhnPay\Http\HttpResponse;
use OhnPay\Http\Transport;
use PHPUnit\Framework\Assert;

/**
 * OhnPay's API in memory, with the rules of the real one that matter here:
 * signatures, idempotent `orderId`, which statuses may be cancelled, and what a
 * connected site's key may do. Everything above HTTP is the real code.
 */
final class FakeOhnPay implements Transport
{
    /** @var array<string, array<string, mixed>> By Transaction ID. */
    public array $orders = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>}> */
    public array $requests = [];

    /** @var array<string, mixed> */
    public array $payOptions = [
        'acceptingOrders' => true,
        'limits' => ['minTotalAmount' => '1.00', 'maxTotalAmount' => '49999.99'],
        'payOptions' => [['option' => 'SLIP', 'requires' => []], ['option' => 'CARD', 'requires' => []]],
    ];

    public bool $isDown = false;

    /** Make the next Order but lose the answer on the way. */
    public bool $losesNextCreate = false;

    /** Which store the Owner picks on the consent page. */
    public string $store = 'mer_1';

    /** @var array<string, array{secret: string, webhookSecret: string, origin: string, connection: string, isRevoked: bool}> By API key. */
    public array $keys = [];

    /** @var array<string, array<string, mixed>> */
    private array $codes = [];

    private int $count = 0;

    public function send(string $method, string $url, array $headers, string $body, int $timeoutMs): HttpResponse
    {
        $path = substr((string) parse_url($url, PHP_URL_PATH), 3);
        $query = (string) parse_url($url, PHP_URL_QUERY);
        $data = json_decode($body, true) ?: [];
        $this->requests[] = ['method' => $method, 'path' => $path, 'body' => $data];

        if ($this->isDown) {
            throw new ConnectionException('down');
        }
        if ($path === '/site-connections/exchange') {
            return $this->exchange($data);
        }

        $key = $headers['X-Api-Key'] ?? '';
        $site = $this->keys[$key] ?? null;
        $signed = ($headers['X-Timestamp'] ?? '') . ".{$method}./v1{$path}" . ($query === '' ? '' : "?{$query}") . ".{$body}";
        if ($site === null || $site['isRevoked'] || hash_hmac('sha256', $signed, $site['secret']) !== $headers['X-Signature']) {
            return self::error(401, 'INVALID_SIGNATURE');
        }

        return $this->route($method, $path, $query, $data, $key);
    }

    /** The Owner allows the site on the dashboard. Returns the query the browser comes back with. */
    public function allow(string $dashboardUrl): array
    {
        $query = self::readConnectUrl($dashboardUrl);
        $code = bin2hex(random_bytes(20));
        $this->codes[$code] = $query + ['store' => $this->store, 'isUsed' => false];

        return self::queryOf($query['returnUrl']) + ['code' => $code, 'state' => $query['state']];
    }

    public function refuse(string $dashboardUrl): array
    {
        $query = self::readConnectUrl($dashboardUrl);

        return self::queryOf($query['returnUrl']) + ['error' => 'access_denied', 'state' => $query['state']];
    }

    /** Change an Order as a customer, the shop or time would. */
    public function set(string $transactionId, string $status): void
    {
        $this->orders[$transactionId]['status'] = $status;
    }

    public function countOf(string $method, string $path): int
    {
        return count(array_filter($this->requests, static function (array $request) use ($method, $path): bool {
            return $request['method'] === $method && $request['path'] === $path;
        }));
    }

    private static function readConnectUrl(string $url): array
    {
        Assert::assertStringStartsWith('https://dashboard.ohnpay.com/connect/site?', $url);
        $query = self::queryOf($url);
        Assert::assertSame('whmcs', $query['platform']);
        Assert::assertSame(self::origin($query['siteUrl']), self::origin($query['returnUrl']));
        Assert::assertSame([], array_intersect(['code', 'state', 'error'], array_keys(self::queryOf($query['returnUrl']))));

        return $query;
    }

    private static function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    private static function origin(string $url): string
    {
        return parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST);
    }

    private function exchange(array $body): HttpResponse
    {
        $code = $this->codes[$body['code']] ?? null;
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $body['codeVerifier'], true)), '+/', '-_'), '=');
        if ($code === null || $code['isUsed'] || $challenge !== $code['codeChallenge'] || $body['returnUrl'] !== $code['returnUrl']) {
            return self::error(400, 'INVALID_CODE');
        }
        $this->codes[$body['code']]['isUsed'] = true;

        $origin = self::origin($code['siteUrl']);
        $connection = 'sic_' . substr(md5($code['store'] . $code['mode'] . $origin), 0, 8);
        foreach ($this->keys as $key => $site) {
            if ($site['connection'] === $connection) {
                $this->keys[$key]['isRevoked'] = true;
            }
        }

        $key = $code['mode'] . '_' . bin2hex(random_bytes(8));
        $this->keys[$key] = [
            'secret' => bin2hex(random_bytes(16)),
            'webhookSecret' => bin2hex(random_bytes(16)),
            'origin' => $origin,
            'connection' => $connection,
            'isRevoked' => false,
        ];

        return self::ok([
            'apiKey' => $key,
            'secretKey' => $this->keys[$key]['secret'],
            'webhookSecret' => $this->keys[$key]['webhookSecret'],
            'siteConnectionId' => $connection,
            'merchantId' => $code['store'],
            'mode' => $code['mode'],
        ]);
    }

    private function route(string $method, string $path, string $query, array $body, string $key): HttpResponse
    {
        $site = $this->keys[$key];
        if ($path === '/site-connections/disconnect') {
            $this->keys[$key]['isRevoked'] = true;

            return self::ok(['disconnected' => true]);
        }
        if ($path === '/pay-options') {
            return self::ok($this->payOptions);
        }
        if ($path === '/orders' && $method === 'POST') {
            return $this->create($body, $site);
        }
        if ($path === '/orders') {
            $wanted = self::queryOf('?' . $query)['orderId'];
            foreach ($this->orders as $order) {
                if ($order['orderId'] === $wanted && $order['connection'] === $site['connection']) {
                    return self::ok($order);
                }
            }

            return self::error(404, 'ORDER_NOT_FOUND');
        }

        $parts = explode('/', $path);
        $order = $this->orders[$parts[2]] ?? null;
        if ($order === null || $order['connection'] !== $site['connection']) {
            return self::error(404, 'ORDER_NOT_FOUND');
        }
        if (($parts[3] ?? '') === 'cancel') {
            if (!in_array($order['status'], ['PENDING', 'REVIEW'], true)) {
                return self::error(409, 'INVALID_STATE');
            }
            $this->set($parts[2], 'CANCELLED');
        }

        return self::ok($this->orders[$parts[2]]);
    }

    private function create(array $body, array $site): HttpResponse
    {
        foreach (['redirectUrl', 'webhookUrl'] as $field) {
            if (isset($body[$field]) && self::origin($body[$field]) !== $site['origin']) {
                return self::error(400, 'VALIDATION_ERROR');
            }
        }
        foreach ($this->orders as $order) {
            if ($order['orderId'] === $body['orderId'] && $order['connection'] === $site['connection']) {
                return $order['request'] === $body ? self::ok($order) : self::error(409, 'ORDER_ID_CONFLICT');
            }
        }

        $id = 'txn_' . ++$this->count;
        $this->orders[$id] = [
            'transactionId' => $id,
            'orderId' => $body['orderId'],
            'status' => 'PENDING',
            'totalAmount' => $body['amount'],
            'currency' => 'THB',
            'refundedAmount' => '0.00',
            'expiresAt' => gmdate('c', time() + $body['expiresIn']),
            'paymentUrl' => 'https://checkout.ohnpay.com/p/' . $id,
            'request' => $body,
            'connection' => $site['connection'],
        ];

        if ($this->losesNextCreate) {
            $this->losesNextCreate = false;
            $this->isDown = true;

            throw new ConnectionException('timed out');
        }

        return self::ok($this->orders[$id]);
    }

    private static function ok(array $data): HttpResponse
    {
        return new HttpResponse(200, [], (string) json_encode(['success' => true, 'data' => $data]));
    }

    private static function error(int $status, string $code): HttpResponse
    {
        return new HttpResponse($status, [], (string) json_encode(['success' => false, 'error' => ['code' => $code, 'message' => $code]]));
    }
}
