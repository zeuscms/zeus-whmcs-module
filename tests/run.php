<?php

declare(strict_types=1);

define('ZEUS_WHMCS_TESTING', true);

require_once __DIR__.'/../modules/servers/zeus/zeus.php';

use Zeus\Whmcs\ApiException;
use Zeus\Whmcs\Client;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $message): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
}

function assertSame(mixed $expected, mixed $actual, string $message): void
{
    assertTrue($expected === $actual, $message.' (expected '.var_export($expected, true).', got '.var_export($actual, true).')');
}

// 1. Metadata & ConfigOptions contract
$meta = zeus_MetaData();
assertSame('Zeus IPTV Panel', $meta['DisplayName'], 'MetaData DisplayName');
assertTrue($meta['RequiresServer'] === true, 'MetaData RequiresServer');

$opts = zeus_ConfigOptions();
assertTrue(isset($opts['Package ID'], $opts['Line Type'], $opts['Device Type']), 'ConfigOptions core fields present');

// 2. Client requests: createLine + Idempotency-Key + Bearer token
$recorded = [];
$client = new Client(
    'https://panel.example.com/',
    'tok_live_123',
    10,
    true,
    function (string $method, string $url, array $headers, ?string $body) use (&$recorded): array {
        $recorded[] = compact('method', 'url', 'headers', 'body');

        if ($method === 'POST' && str_ends_with($url, '/api/reseller/v1/lines')) {
            return [
                'status' => 201,
                'body' => json_encode(['data' => ['id' => 42, 'username' => 'sub42', 'password' => 'pass42']]),
                'error' => '',
            ];
        }
        if ($method === 'POST' && str_ends_with($url, '/api/reseller/v1/lines/42/extend')) {
            return [
                'status' => 200,
                'body' => json_encode(['data' => ['id' => 42, 'expires_at' => '2027-01-19T00:00:00+00:00']]),
                'error' => '',
            ];
        }
        if ($method === 'DELETE' && str_ends_with($url, '/api/reseller/v1/lines/42')) {
            return ['status' => 204, 'body' => '', 'error' => ''];
        }
        if ($method === 'GET' && str_contains($url, '/api/reseller/v1/lines?')) {
            return [
                'status' => 200,
                'body' => json_encode(['data' => [['id' => 99, 'username' => 'lookup_user']]]),
                'error' => '',
            ];
        }

        return ['status' => 404, 'body' => json_encode(['message' => 'Not found']), 'error' => ''];
    }
);

$created = $client->createLine([
    'package_id' => 5,
    'line_type' => 'official',
    'device_type' => 'm3u',
    'notes' => 'WHMCS service #10',
], 'whmcs-create-10');

assertSame(42, $created['data']['id'] ?? null, 'createLine returns numeric line id');
assertSame('Bearer tok_live_123', $recorded[0]['headers']['Authorization'] ?? '', 'Bearer token header sent');
assertSame('whmcs-create-10', $recorded[0]['headers']['Idempotency-Key'] ?? '', 'Idempotency-Key sent on create');

$extended = $client->extendLine(42, 5, 'official', 'whmcs-renew-10-2026-12-19');
assertSame('2027-01-19T00:00:00+00:00', $extended['data']['expires_at'] ?? null, 'extendLine returns updated expiry');
assertSame('whmcs-renew-10-2026-12-19', $recorded[1]['headers']['Idempotency-Key'] ?? '', 'Idempotency-Key sent on extend');

$client->deleteLine(42);
assertSame('DELETE', $recorded[2]['method'], 'deleteLine sends HTTP DELETE');

// 3. resolveLineId uses stored ID first, falls back to username search
assertSame(77, $client->resolveLineId(77, 'ignored'), 'resolveLineId prefers stored numeric ID');
assertSame(99, $client->resolveLineId(null, 'lookup_user'), 'resolveLineId searches by username when custom field empty');

// 4. Error handling for 402 Insufficient Credits
$creditClient = new Client(
    'https://panel.example.com',
    'tok_live_123',
    10,
    true,
    static fn (): array => [
        'status' => 402,
        'body' => json_encode(['message' => 'Insufficient credits.', 'required' => 10, 'available' => 2]),
        'error' => '',
    ]
);

$caught402 = false;
try {
    $creditClient->extendLine(42, 5);
} catch (ApiException $e) {
    $caught402 = $e->getCode() === 402 && str_contains($e->getMessage(), 'Insufficient credits');
}
assertTrue($caught402, '402 Insufficient credits throws ApiException with code 402');

// 5. Server URL builder handles custom ports and standard ports cleanly
$capturedUrl = '';
$built = zeus_buildClient([
    'serversecure' => 'on',
    'serverhostname' => 'panel.example.com',
    'serverport' => '8443',
    'serveraccesshash' => 'secret_token',
], function (string $m, string $u) use (&$capturedUrl): array {
    $capturedUrl = $u;

    return ['status' => 200, 'body' => json_encode(['data' => ['id' => 1]]), 'error' => ''];
});
$built->me();
assertSame('https://panel.example.com:8443/api/reseller/v1/me', $capturedUrl, 'zeus_buildClient appends non-default port');

echo sprintf("zeus-whmcs-module tests: %d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
