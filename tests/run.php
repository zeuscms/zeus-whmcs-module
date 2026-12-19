<?php

declare(strict_types=1);

define('ZEUS_WHMCS_TESTING', true);

require_once __DIR__.'/../modules/servers/zeus/zeus.php';

use Zeus\Whmcs\ApiException;
use Zeus\Whmcs\Client;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}

function assertSame(mixed $expected, mixed $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, sprintf("FAIL: %s (expected %s, got %s)\n", $label, var_export($expected, true), var_export($actual, true)));
    }
}

$captured = [];
$mockTransport = static function (string $method, string $url, array $headers, ?string $body, int $timeout, bool $verifyTls) use (&$captured): array {
    $captured[] = compact('method', 'url', 'headers', 'body', 'timeout', 'verifyTls');

    if ($method === 'GET' && str_ends_with($url, '/api/reseller/v1/me')) {
        return ['status' => 200, 'body' => json_encode(['data' => ['id' => 7, 'credits' => 150]]), 'error' => ''];
    }
    if ($method === 'POST' && str_ends_with($url, '/api/reseller/v1/lines')) {
        return ['status' => 201, 'body' => json_encode(['data' => ['id' => 42, 'username' => 'sub01', 'password' => 'sec99']]), 'error' => ''];
    }
    if ($method === 'POST' && str_ends_with($url, '/api/reseller/v1/lines/42/extend')) {
        return ['status' => 200, 'body' => json_encode(['data' => ['id' => 42, 'expires_at' => '2027-01-19T00:00:00Z']]), 'error' => ''];
    }
    if ($method === 'GET' && str_ends_with($url, '/api/reseller/v1/lines/42')) {
        return ['status' => 200, 'body' => json_encode(['data' => ['id' => 42, 'enabled' => true, 'blocked' => false, 'device_type' => 'm3u', 'max_connections' => 1, 'expires_at' => '2020-01-01T00:00:00Z']]), 'error' => ''];
    }
    if ($method === 'PATCH' && str_ends_with($url, '/api/reseller/v1/lines/42')) {
        return ['status' => 200, 'body' => json_encode(['data' => ['id' => 42]]), 'error' => ''];
    }
    if ($method === 'GET' && str_contains($url, '/api/reseller/v1/lines?')) {
        return ['status' => 200, 'body' => json_encode(['data' => [['id' => 99, 'username' => 'other'], ['id' => 42, 'username' => 'sub01']]]), 'error' => ''];
    }
    if ($method === 'DELETE' && str_ends_with($url, '/api/reseller/v1/lines/42')) {
        return ['status' => 204, 'body' => '', 'error' => ''];
    }

    return ['status' => 402, 'body' => json_encode(['message' => 'Insufficient reseller credits']), 'error' => ''];
};

// 1. Strict positive int parsing rejects floats and scientific notation.
assertSame(42, Client::parsePositiveInt('42'), 'parsePositiveInt accepts positive digit string');
assertSame(null, Client::parsePositiveInt('12.9'), 'parsePositiveInt rejects float string');
assertSame(null, Client::parsePositiveInt('1e3'), 'parsePositiveInt rejects scientific notation');
assertSame(null, Client::parsePositiveInt('0'), 'parsePositiveInt rejects zero');
assertSame(null, Client::parsePositiveInt('-5'), 'parsePositiveInt rejects negative');

// 2. HTTPS enforcement rejects plain HTTP unless explicitly opted in.
$httpBlocked = false;
try {
    zeus_buildClient([
        'serversecure' => '',
        'serverhostname' => 'panel.example.com',
        'serveraccesshash' => 'tok',
    ], $mockTransport);
} catch (ApiException $e) {
    $httpBlocked = str_contains($e->getMessage(), 'HTTPS is required');
}
assertTrue($httpBlocked, 'zeus_buildClient blocks insecure HTTP by default');

// 3. Malformed / HTML / empty HTTP 200 responses throw ApiException instead of returning [].
foreach (['', '<html>502 Bad Gateway</html>', '{}'] as $badBody) {
    $badClient = new Client('https://panel.example.com', 'tok', 10, true, static fn (): array => [
        'status' => 200,
        'body' => $badBody,
        'error' => '',
    ]);
    $threwMe = false;
    try {
        $badClient->me();
    } catch (ApiException) {
        $threwMe = true;
    }
    assertTrue($threwMe, 'me() rejects malformed 200 body: '.$badBody);

    $threwCreate = false;
    try {
        $badClient->createLine(['package_id' => 1, 'line_type' => 'official', 'device_type' => 'm3u']);
    } catch (ApiException) {
        $threwCreate = true;
    }
    assertTrue($threwCreate, 'createLine() rejects malformed 200 body: '.$badBody);
}

// 4. Full zeus_CreateAccount lifecycle persists numeric custom field ID via UpdateClientProduct and checks result.
$localApiCalls = [];
$baseParams = [
    'serversecure' => 'on',
    'serverhostname' => 'panel.example.com',
    'serverport' => '443',
    'serveraccesshash' => 'sanctum-token-123',
    'serviceid' => 10,
    'userid' => 77,
    'pid' => 3,
    'configoption1' => '5',
    'configoption2' => 'official',
    'configoption3' => 'm3u',
    'configoption4' => 'MAC Address',
    'configoption5' => 'Zeus Line ID',
    'customfields' => [],
    'zeus_transport' => $mockTransport,
    'zeus_customfield_id_resolver' => static fn (array $p, string $name): int => 88,
    'zeus_local_api' => static function (string $cmd, array $payload) use (&$localApiCalls): array {
        $localApiCalls[] = [$cmd, $payload];

        return ['result' => 'success'];
    },
];

$createRes = zeus_CreateAccount($baseParams);
assertSame('success', $createRes, 'zeus_CreateAccount returns success when API + localAPI succeed');
assertSame(1, count($localApiCalls), 'zeus_CreateAccount invokes UpdateClientProduct');
$decodedFields = unserialize(base64_decode((string) $localApiCalls[0][1]['customfields']));
assertSame([88 => '42'], $decodedFields, 'UpdateClientProduct stores Line ID under numeric custom field ID');
assertSame('sub01', $localApiCalls[0][1]['serviceusername'], 'UpdateClientProduct stores username');
assertSame('sec99', $localApiCalls[0][1]['servicepassword'], 'UpdateClientProduct stores password for WHMCS encryption');

// 5. localAPI failure must NOT return success!
$failPersistParams = $baseParams;
$failPersistParams['zeus_local_api'] = static fn (): array => ['result' => 'error', 'message' => 'DB locked'];
$failRes = zeus_CreateAccount($failPersistParams);
assertTrue($failRes !== 'success' && str_contains($failRes, '#42'), 'zeus_CreateAccount reports persistence error with Line ID');

// 6. MAG line requires valid MAC before API call.
$magParams = $baseParams;
$magParams['configoption3'] = 'mag';
$beforeCount = count($captured);
$magRes = zeus_CreateAccount($magParams);
assertTrue($magRes !== 'success' && count($captured) === $beforeCount, 'MAG CreateAccount validates MAC before API call');

// 7. Renew uses invoice-scoped Idempotency-Key and ChangePackage refuses silent credit deduction.
$renewParams = $baseParams;
$renewParams['invoiceid'] = 9001;
$renewParams['customfields'] = ['Zeus Line ID' => '42'];
$captured = [];
assertSame('success', zeus_Renew($renewParams), 'zeus_Renew succeeds');
assertTrue(
    str_contains($captured[0]['headers']['Idempotency-Key'] ?? '', 'whmcs-renew-') &&
    str_contains($captured[0]['headers']['Idempotency-Key'] ?? '', 'inv9001'),
    'zeus_Renew sends invoice-scoped Idempotency-Key'
);

$captured = [];
$extendRes = zeus_ExtendLine($renewParams);
assertSame('success', $extendRes, 'zeus_ExtendLine succeeds');
assertTrue(
    str_starts_with($captured[0]['headers']['Idempotency-Key'] ?? '', 'whmcs-extend-'),
    'zeus_ExtendLine uses separate extend scope from automatic Renew'
);

$captured = [];
$pkgRes = zeus_ChangePackage($renewParams);
assertTrue($pkgRes !== 'success' && count($captured) === 0, 'zeus_ChangePackage does not silently call paid /extend');

// 8. ChangePassword rejects empty password and sanitizes errors for customers.
assertTrue(zeus_ChangePassword(array_merge($renewParams, ['password' => '   '])) !== 'success', 'zeus_ChangePassword rejects empty password');
$errPwParams = $renewParams;
$errPwParams['password'] = 'newpass123';
$errPwParams['zeus_transport'] = static fn (): array => ['status' => 500, 'body' => json_encode(['message' => 'SQLSTATE internal secret']), 'error' => ''];
$pwErr = zeus_ChangePassword($errPwParams);
assertTrue($pwErr !== 'success' && ! str_contains($pwErr, 'SQLSTATE'), 'zeus_ChangePassword sanitizes remote error message');

// 9. ClientArea detects expired line and sanitizes errors.
$clientArea = zeus_ClientArea($renewParams);
assertSame(true, $clientArea['templateVariables']['isExpired'], 'zeus_ClientArea marks past expires_at as expired');
assertSame(null, $clientArea['templateVariables']['error'], 'zeus_ClientArea succeeds without error');

// 10. Resolve line ID via username lookup + 204 DELETE + 402 error handling.
$client = zeus_buildClient($baseParams, $mockTransport);
assertSame(42, $client->resolveLineId(null, 'sub01'), 'resolveLineId finds exact username match');
$client->deleteLine(42);
assertTrue(true, 'deleteLine accepts 204 No Content');

$caught402 = false;
try {
    $client->enableLine(999);
} catch (ApiException $e) {
    $caught402 = $e->getCode() === 402;
}
assertTrue($caught402, 'Client raises ApiException with HTTP 402 code');

// 11. Safe admin error guard never leaks literal "success".
assertTrue(zeus_safeAdminError('success') !== 'success', 'zeus_safeAdminError blocks remote "success" string');

echo sprintf("zeus-whmcs-module tests: %d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
