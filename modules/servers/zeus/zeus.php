<?php

declare(strict_types=1);

if (! defined('WHMCS') && ! defined('ZEUS_WHMCS_TESTING')) {
    die('This file cannot be accessed directly.');
}

require_once __DIR__.'/lib/Client.php';

use Zeus\Whmcs\ApiException;
use Zeus\Whmcs\Client;

/**
 * Module metadata for WHMCS.
 *
 * @return array<string, mixed>
 */
function zeus_MetaData(): array
{
    return [
        'DisplayName' => 'Zeus IPTV Panel',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultNonSSLPort' => '80',
        'DefaultSSLPort' => '443',
    ];
}

/**
 * Product-level configuration options shown in WHMCS Setup -> Products/Services.
 *
 * @return array<string, array<string, mixed>>
 */
function zeus_ConfigOptions(): array
{
    return [
        'Package ID' => [
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Zeus Reseller Package ID (see GET /api/reseller/v1/packages)',
        ],
        'Line Type' => [
            'Type' => 'dropdown',
            'Options' => 'official,trial',
            'Default' => 'official',
            'Description' => 'Whether created/renewed lines are official or trial',
        ],
        'Device Type' => [
            'Type' => 'dropdown',
            'Options' => 'm3u,mag,enigma',
            'Default' => 'm3u',
            'Description' => 'Canonical Zeus line device type',
        ],
        'MAC Custom Field' => [
            'Type' => 'text',
            'Size' => '25',
            'Default' => 'MAC Address',
            'Description' => 'Custom field name holding subscriber MAC (required for mag/enigma)',
        ],
        'Line ID Custom Field' => [
            'Type' => 'text',
            'Size' => '25',
            'Default' => 'Zeus Line ID',
            'Description' => 'Admin-only custom field name to persist the numeric Zeus line ID',
        ],
    ];
}

/**
 * Build a configured Zeus Reseller API client from WHMCS server params.
 *
 * Server Access Hash (or Server Password fallback) holds the Sanctum Bearer token.
 *
 * @param  array<string, mixed>  $params
 */
function zeus_buildClient(array $params, ?callable $transport = null): Client
{
    $scheme = ! empty($params['serversecure']) ? 'https' : 'http';
    $host = trim((string) ($params['serverhostname'] ?: ($params['serverip'] ?? '')));
    $port = trim((string) ($params['serverport'] ?? ''));

    $baseUrl = $scheme.'://'.$host;
    if ($port !== '' && ! (($scheme === 'https' && $port === '443') || ($scheme === 'http' && $port === '80'))) {
        $baseUrl .= ':'.$port;
    }

    $token = trim((string) ($params['serveraccesshash'] ?: ($params['serverpassword'] ?? '')));
    $verifyTls = ! empty($params['serversecure']);

    return new Client($baseUrl, $token, 15, $verifyTls, $transport);
}

/**
 * @param  array<string, mixed>  $params
 */
function zeus_storedLineId(array $params): ?int
{
    $field = trim((string) ($params['configoption5'] ?: 'Zeus Line ID'));
    $raw = $params['customfields'][$field] ?? null;

    if ($raw !== null && is_numeric($raw) && (int) $raw > 0) {
        return (int) $raw;
    }

    return null;
}

/**
 * @param  array<string, mixed>  $params
 * @return array{success: bool, error: string}
 */
function zeus_TestConnection(array $params): array
{
    try {
        $client = zeus_buildClient($params);
        $client->me();

        return ['success' => true, 'error' => ''];
    } catch (Throwable $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Provision a new Zeus line for a WHMCS service.
 *
 * @param  array<string, mixed>  $params
 */
function zeus_CreateAccount(array $params): string
{
    try {
        $client = zeus_buildClient($params);
        $packageId = (int) ($params['configoption1'] ?? 0);
        if ($packageId <= 0) {
            return 'Invalid Zeus Package ID configured on this product.';
        }

        $lineType = in_array($params['configoption2'] ?? 'official', ['official', 'trial'], true)
            ? (string) $params['configoption2']
            : 'official';
        $deviceType = in_array($params['configoption3'] ?? 'm3u', ['m3u', 'mag', 'enigma'], true)
            ? (string) $params['configoption3']
            : 'm3u';

        $macField = trim((string) ($params['configoption4'] ?: 'MAC Address'));
        $mac = trim((string) ($params['customfields'][$macField] ?? ''));

        $serviceId = (int) ($params['serviceid'] ?? 0);
        $clientId = (int) ($params['userid'] ?? 0);

        $payload = [
            'package_id' => $packageId,
            'line_type' => $lineType,
            'device_type' => $deviceType,
            'username' => trim((string) ($params['username'] ?? '')) ?: null,
            'password' => trim((string) ($params['password'] ?? '')) ?: null,
            'mac_address' => $mac !== '' ? $mac : null,
            'notes' => sprintf('WHMCS service #%d (client #%d)', $serviceId, $clientId),
        ];

        $response = $client->createLine($payload, $serviceId > 0 ? 'whmcs-create-'.$serviceId : null);
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];

        // Persist returned credentials & line ID into WHMCS service model when available.
        if (isset($params['model']) && is_object($params['model']) && method_exists($params['model'], 'save')) {
            if (! empty($data['username'])) {
                $params['model']->username = (string) $data['username'];
            }
            if (! empty($data['password'])) {
                $params['model']->password = function_exists('encrypt') ? encrypt((string) $data['password']) : (string) $data['password'];
            }
            $params['model']->save();
        }

        if (! empty($data['id']) && function_exists('localAPI') && $serviceId > 0) {
            $lineIdField = trim((string) ($params['configoption5'] ?: 'Zeus Line ID'));
            localAPI('UpdateClientProduct', [
                'serviceid' => $serviceId,
                'customfields' => base64_encode(serialize([$lineIdField => (string) $data['id']])),
            ]);
        }

        return 'success';
    } catch (Throwable $e) {
        zeus_log('CreateAccount', $params, $e->getMessage());

        return $e->getMessage();
    }
}

/**
 * Suspend a Zeus line (POST /api/reseller/v1/lines/{id}/disable).
 *
 * @param  array<string, mixed>  $params
 */
function zeus_SuspendAccount(array $params): string
{
    try {
        $client = zeus_buildClient($params);
        $lineId = $client->resolveLineId(zeus_storedLineId($params), (string) ($params['username'] ?? ''));
        $client->disableLine($lineId);

        return 'success';
    } catch (Throwable $e) {
        zeus_log('SuspendAccount', $params, $e->getMessage());

        return $e->getMessage();
    }
}

/**
 * Unsuspend a Zeus line (POST /api/reseller/v1/lines/{id}/enable).
 *
 * @param  array<string, mixed>  $params
 */
function zeus_UnsuspendAccount(array $params): string
{
    try {
        $client = zeus_buildClient($params);
        $lineId = $client->resolveLineId(zeus_storedLineId($params), (string) ($params['username'] ?? ''));
        $client->enableLine($lineId);

        return 'success';
    } catch (Throwable $e) {
        zeus_log('UnsuspendAccount', $params, $e->getMessage());

        return $e->getMessage();
    }
}

/**
 * Delete a Zeus line (DELETE /api/reseller/v1/lines/{id}).
 *
 * @param  array<string, mixed>  $params
 */
function zeus_TerminateAccount(array $params): string
{
    try {
        $client = zeus_buildClient($params);
        $lineId = $client->resolveLineId(zeus_storedLineId($params), (string) ($params['username'] ?? ''));
        $client->deleteLine($lineId);

        return 'success';
    } catch (Throwable $e) {
        zeus_log('TerminateAccount', $params, $e->getMessage());

        return $e->getMessage();
    }
}

/**
 * Update subscriber line password (PATCH /api/reseller/v1/lines/{id}).
 *
 * @param  array<string, mixed>  $params
 */
function zeus_ChangePassword(array $params): string
{
    try {
        $client = zeus_buildClient($params);
        $lineId = $client->resolveLineId(zeus_storedLineId($params), (string) ($params['username'] ?? ''));
        $client->updateLine($lineId, [
            'password' => (string) ($params['password'] ?? ''),
        ]);

        return 'success';
    } catch (Throwable $e) {
        zeus_log('ChangePassword', $params, $e->getMessage());

        return $e->getMessage();
    }
}

/**
 * Renew / extend a line using the product's configured Zeus Package ID.
 *
 * @param  array<string, mixed>  $params
 */
function zeus_Renew(array $params): string
{
    try {
        $client = zeus_buildClient($params);
        $packageId = (int) ($params['configoption1'] ?? 0);
        if ($packageId <= 0) {
            return 'Invalid Zeus Package ID configured on this product.';
        }

        $lineType = in_array($params['configoption2'] ?? 'official', ['official', 'trial'], true)
            ? (string) $params['configoption2']
            : 'official';

        $lineId = $client->resolveLineId(zeus_storedLineId($params), (string) ($params['username'] ?? ''));
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $key = $serviceId > 0 ? sprintf('whmcs-renew-%d-%s', $serviceId, gmdate('Y-m-d')) : null;

        $client->extendLine($lineId, $packageId, $lineType, $key);

        return 'success';
    } catch (Throwable $e) {
        zeus_log('Renew', $params, $e->getMessage());

        return $e->getMessage();
    }
}

/**
 * Package upgrade/change delegates to Zeus line extend with the new product's package_id.
 *
 * @param  array<string, mixed>  $params
 */
function zeus_ChangePackage(array $params): string
{
    return zeus_Renew($params);
}

/**
 * Extra admin action buttons inside WHMCS service detail screen.
 *
 * @return array<string, string>
 */
function zeus_AdminCustomButtonArray(): array
{
    return [
        'Kill Active Sessions' => 'KillSessions',
        'Extend Line' => 'Renew',
    ];
}

/**
 * Disconnect active streaming sessions for this line.
 *
 * @param  array<string, mixed>  $params
 */
function zeus_KillSessions(array $params): string
{
    try {
        $client = zeus_buildClient($params);
        $lineId = $client->resolveLineId(zeus_storedLineId($params), (string) ($params['username'] ?? ''));
        $client->killLine($lineId);

        return 'success';
    } catch (Throwable $e) {
        zeus_log('KillSessions', $params, $e->getMessage());

        return $e->getMessage();
    }
}

/**
 * Client Area overview displaying live Zeus line status, expiry, and connection details.
 *
 * @param  array<string, mixed>  $params
 * @return array<string, mixed>
 */
function zeus_ClientArea(array $params): array
{
    $vars = [
        'username' => (string) ($params['username'] ?? ''),
        'password' => (string) ($params['password'] ?? ''),
        'serverHost' => (string) ($params['serverhostname'] ?: ($params['serverip'] ?? '')),
        'line' => null,
        'error' => null,
    ];

    try {
        $client = zeus_buildClient($params);
        $lineId = $client->resolveLineId(zeus_storedLineId($params), $vars['username']);
        $response = $client->getLine($lineId);
        $vars['line'] = is_array($response['data'] ?? null) ? $response['data'] : null;
    } catch (ApiException $e) {
        $vars['error'] = $e->getMessage();
    } catch (Throwable $e) {
        $vars['error'] = 'Unable to load live stream status.';
    }

    return [
        'tabOverviewReplacementTemplate' => 'templates/overview.tpl',
        'templateVariables' => $vars,
    ];
}

/**
 * @param  array<string, mixed>  $params
 */
function zeus_log(string $action, array $params, string $message): void
{
    if (function_exists('logModuleCall')) {
        $safe = $params;
        unset($safe['serverpassword'], $safe['serveraccesshash'], $safe['password']);
        logModuleCall('zeus', $action, $safe, $message);
    }
}
