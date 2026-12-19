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
 * HTTPS is enforced by default to protect Sanctum Bearer tokens and subscriber credentials.
 *
 * @param  array<string, mixed>  $params
 */
function zeus_buildClient(array $params, ?callable $transport = null): Client
{
    $allowInsecure = ! empty($params['zeus_allow_insecure_http']);
    $isSecure = ! empty($params['serversecure']);
    if (! $isSecure && ! $allowInsecure) {
        throw new ApiException('HTTPS is required. Enable "Tick to use SSL Mode for Connections" on the WHMCS Zeus server.');
    }

    $scheme = $isSecure ? 'https' : 'http';
    $host = trim((string) ($params['serverhostname'] ?? ''));
    if ($host === '') {
        $host = trim((string) ($params['serverip'] ?? ''));
    }
    if ($host === '' || preg_match('/\s/', $host) === 1 || str_contains($host, '/')) {
        throw new ApiException('Invalid Zeus server hostname or IP address.');
    }

    $port = trim((string) ($params['serverport'] ?? ''));
    if ($port !== '' && (preg_match('/^\d+$/', $port) !== 1 || (int) $port < 1 || (int) $port > 65535)) {
        throw new ApiException('Invalid Zeus server port.');
    }

    $baseUrl = $scheme.'://'.$host;
    if ($port !== '' && ! (($scheme === 'https' && $port === '443') || ($scheme === 'http' && $port === '80'))) {
        $baseUrl .= ':'.$port;
    }

    $token = trim((string) ($params['serveraccesshash'] ?? ''));
    if ($token === '') {
        $token = trim((string) ($params['serverpassword'] ?? ''));
    }

    $transport ??= is_callable($params['zeus_transport'] ?? null) ? $params['zeus_transport'] : null;

    return new Client($baseUrl, $token, 15, $isSecure, $transport, $allowInsecure);
}

/**
 * @param  array<string, mixed>  $params
 */
function zeus_storedLineId(array $params): ?int
{
    $field = trim((string) ($params['configoption5'] ?? ''));
    if ($field === '') {
        $field = 'Zeus Line ID';
    }
    $customFields = is_array($params['customfields'] ?? null) ? $params['customfields'] : [];

    return Client::parsePositiveInt($customFields[$field] ?? null);
}

/**
 * @param  array<string, mixed>  $params
 */
function zeus_resolveCustomFieldId(array $params, string $fieldName): ?int
{
    if (is_callable($params['zeus_customfield_id_resolver'] ?? null)) {
        return Client::parsePositiveInt(($params['zeus_customfield_id_resolver'])($params, $fieldName));
    }

    $pid = Client::parsePositiveInt($params['pid'] ?? null);
    if ($pid === null) {
        return null;
    }

    if (class_exists('WHMCS\\Database\\Capsule')) {
        $id = \WHMCS\Database\Capsule::table('tblcustomfields')
            ->where('type', 'product')
            ->where('relid', $pid)
            ->where('fieldname', $fieldName)
            ->value('id');

        return Client::parsePositiveInt($id);
    }

    return null;
}

/**
 * Invoke WHMCS localAPI (or an injected test double) and verify result === 'success'.
 *
 * @param  array<string, mixed>  $params
 * @param  array<string, mixed>  $payload
 */
function zeus_updateClientProduct(array $params, array $payload): void
{
    $caller = is_callable($params['zeus_local_api'] ?? null)
        ? $params['zeus_local_api']
        : (function_exists('localAPI') ? 'localAPI' : null);

    if ($caller === null) {
        throw new ApiException('WHMCS localAPI is unavailable; cannot persist Zeus line details.');
    }

    $result = $caller('UpdateClientProduct', $payload);
    if (! is_array($result) || ($result['result'] ?? '') !== 'success') {
        $msg = is_array($result) ? (string) ($result['message'] ?? 'unknown error') : 'unexpected response';
        throw new ApiException('WHMCS UpdateClientProduct failed: '.$msg);
    }
}

/**
 * @param  array<string, mixed>  $params
 */
function zeus_idempotencyHostFingerprint(array $params): string
{
    $host = strtolower(trim((string) ($params['serverhostname'] ?? ($params['serverip'] ?? 'zeus'))));

    return substr(hash('sha256', $host), 0, 8);
}

/**
 * @param  array<string, mixed>  $params
 */
function zeus_safeAdminError(string $message): string
{
    $trimmed = trim($message);
    if ($trimmed === '' || strtolower($trimmed) === 'success') {
        return 'Zeus API operation failed.';
    }

    return $trimmed;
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
        zeus_log('TestConnection', $params, $e->getMessage());

        return ['success' => false, 'error' => zeus_safeAdminError($e->getMessage())];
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

        $serviceId = Client::parsePositiveInt($params['serviceid'] ?? null);
        if ($serviceId === null) {
            return 'Invalid WHMCS Service ID; refusing to provision a credit-charging Zeus line.';
        }

        $packageId = Client::parsePositiveInt($params['configoption1'] ?? null);
        if ($packageId === null) {
            return 'Invalid Zeus Package ID configured on this product.';
        }

        $rawLineType = trim((string) ($params['configoption2'] ?? 'official'));
        if (! in_array($rawLineType, ['official', 'trial'], true)) {
            return sprintf('Invalid Zeus Line Type "%s" (expected official or trial).', $rawLineType);
        }

        $rawDeviceType = trim((string) ($params['configoption3'] ?? 'm3u'));
        if (! in_array($rawDeviceType, ['m3u', 'mag', 'enigma'], true)) {
            return sprintf('Invalid Zeus Device Type "%s" (expected m3u, mag, or enigma).', $rawDeviceType);
        }

        $customFields = is_array($params['customfields'] ?? null) ? $params['customfields'] : [];
        $macField = trim((string) ($params['configoption4'] ?? ''));
        if ($macField === '') {
            $macField = 'MAC Address';
        }
        $mac = trim((string) ($customFields[$macField] ?? ''));
        if (in_array($rawDeviceType, ['mag', 'enigma'], true)) {
            if ($mac === '' || preg_match('/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/', $mac) !== 1) {
                return sprintf('Valid subscriber MAC address is required in custom field "%s" for %s lines.', $macField, strtoupper($rawDeviceType));
            }
        }

        $lineIdField = trim((string) ($params['configoption5'] ?? ''));
        if ($lineIdField === '') {
            $lineIdField = 'Zeus Line ID';
        }

        // Pre-validate numeric custom field ID BEFORE spending reseller credits.
        $lineIdCustomFieldId = zeus_resolveCustomFieldId($params, $lineIdField);
        $hasLocalApi = is_callable($params['zeus_local_api'] ?? null) || function_exists('localAPI');
        if ($hasLocalApi && $lineIdCustomFieldId === null) {
            return sprintf('Product custom field "%s" was not found; create it as an admin-only field before provisioning.', $lineIdField);
        }

        $clientId = (int) ($params['userid'] ?? 0);
        $idempotencyKey = trim((string) ($params['zeus_idempotency_key'] ?? ''));
        if ($idempotencyKey === '') {
            $idempotencyKey = sprintf(
                'whmcs-create-%s-s%d-p%d',
                zeus_idempotencyHostFingerprint($params),
                $serviceId,
                $packageId
            );
        }

        $payload = [
            'package_id' => $packageId,
            'line_type' => $rawLineType,
            'device_type' => $rawDeviceType,
            'username' => trim((string) ($params['username'] ?? '')) ?: null,
            'password' => trim((string) ($params['password'] ?? '')) ?: null,
            'mac_address' => $mac !== '' ? strtoupper($mac) : null,
            'notes' => sprintf('WHMCS service #%d (client #%d)', $serviceId, $clientId),
        ];

        $response = $client->createLine($payload, $idempotencyKey);
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $lineId = Client::parsePositiveInt($data['id'] ?? null);
        if ($lineId === null) {
            throw new ApiException('Zeus API did not return a valid Line ID.');
        }

        // Persist credentials and numeric custom field ID via WHMCS UpdateClientProduct (which encrypts servicepassword).
        if ($hasLocalApi) {
            $updatePayload = [
                'serviceid' => $serviceId,
                'customfields' => base64_encode(serialize([$lineIdCustomFieldId => (string) $lineId])),
            ];
            if (! empty($data['username'])) {
                $updatePayload['serviceusername'] = (string) $data['username'];
            }
            if (! empty($data['password'])) {
                $updatePayload['servicepassword'] = (string) $data['password'];
            }

            try {
                zeus_updateClientProduct($params, $updatePayload);
            } catch (Throwable $persistErr) {
                zeus_log('CreateAccount.Persist', $params, sprintf('line_id=%d error=%s', $lineId, $persistErr->getMessage()));

                return sprintf(
                    'Zeus line #%d was provisioned, but WHMCS failed to save the Line ID/credentials (%s). Reconcile manually.',
                    $lineId,
                    $persistErr->getMessage()
                );
            }
        } elseif (isset($params['model']) && is_object($params['model']) && method_exists($params['model'], 'save')) {
            if (! empty($data['password']) && ! function_exists('encrypt')) {
                return sprintf('Zeus line #%d was provisioned, but WHMCS encrypt() is unavailable to store credentials safely.', $lineId);
            }
            if (! empty($data['username'])) {
                $params['model']->username = (string) $data['username'];
            }
            if (! empty($data['password'])) {
                $params['model']->password = encrypt((string) $data['password']);
            }
            if ($params['model']->save() === false) {
                return sprintf('Zeus line #%d was provisioned, but saving WHMCS service model failed.', $lineId);
            }
        }

        return 'success';
    } catch (Throwable $e) {
        zeus_log('CreateAccount', $params, $e->getMessage());

        return zeus_safeAdminError($e->getMessage());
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

        return zeus_safeAdminError($e->getMessage());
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

        return zeus_safeAdminError($e->getMessage());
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

        return zeus_safeAdminError($e->getMessage());
    }
}

/**
 * Update subscriber line password (PATCH /api/reseller/v1/lines/{id}).
 *
 * Note: WHMCS may display ChangePassword error strings directly to the customer,
 * so technical details are logged and a sanitized error message is returned.
 *
 * @param  array<string, mixed>  $params
 */
function zeus_ChangePassword(array $params): string
{
    try {
        $newPassword = trim((string) ($params['password'] ?? ''));
        if ($newPassword === '') {
            return 'New password cannot be empty.';
        }

        $client = zeus_buildClient($params);
        $lineId = $client->resolveLineId(zeus_storedLineId($params), (string) ($params['username'] ?? ''));
        $client->updateLine($lineId, [
            'password' => $newPassword,
        ]);

        return 'success';
    } catch (Throwable $e) {
        zeus_log('ChangePassword', $params, $e->getMessage());

        return 'Unable to update subscription password right now. Please contact support.';
    }
}

/**
 * Renew / extend a line using the product's configured Zeus Package ID.
 *
 * @param  array<string, mixed>  $params
 */
function zeus_Renew(array $params): string
{
    return zeus_performExtend($params, 'renew');
}

/**
 * Admin custom button for manual line extension (uses a distinct idempotency scope from automatic renewals).
 *
 * @param  array<string, mixed>  $params
 */
function zeus_ExtendLine(array $params): string
{
    return zeus_performExtend($params, 'extend');
}

/**
 * @param  array<string, mixed>  $params
 */
function zeus_performExtend(array $params, string $scope): string
{
    try {
        $client = zeus_buildClient($params);

        $serviceId = Client::parsePositiveInt($params['serviceid'] ?? null);
        if ($serviceId === null) {
            return 'Invalid WHMCS Service ID; refusing to execute a credit-charging extension.';
        }

        $packageId = Client::parsePositiveInt($params['configoption1'] ?? null);
        if ($packageId === null) {
            return 'Invalid Zeus Package ID configured on this product.';
        }

        $lineType = trim((string) ($params['configoption2'] ?? 'official'));
        if (! in_array($lineType, ['official', 'trial'], true)) {
            return sprintf('Invalid Zeus Line Type "%s" (expected official or trial).', $lineType);
        }

        $lineId = $client->resolveLineId(zeus_storedLineId($params), (string) ($params['username'] ?? ''));

        $key = trim((string) ($params['zeus_idempotency_key'] ?? ''));
        if ($key === '') {
            $hostFp = zeus_idempotencyHostFingerprint($params);
            $invoiceId = Client::parsePositiveInt($params['invoiceid'] ?? null);
            $upgradeId = Client::parsePositiveInt($params['upgradeid'] ?? null);
            $nextDue = (isset($params['model']) && is_object($params['model']) && isset($params['model']->nextduedate))
                ? trim((string) $params['model']->nextduedate)
                : '';

            if ($scope === 'renew' && $invoiceId !== null) {
                $key = sprintf('whmcs-renew-%s-s%d-inv%d', $hostFp, $serviceId, $invoiceId);
            } elseif ($scope === 'upgrade' && $upgradeId !== null) {
                $key = sprintf('whmcs-upgrade-%s-s%d-upg%d', $hostFp, $serviceId, $upgradeId);
            } elseif ($scope === 'renew' && $nextDue !== '' && $nextDue !== '0000-00-00') {
                $key = sprintf('whmcs-renew-%s-s%d-p%d-due-%s', $hostFp, $serviceId, $packageId, $nextDue);
            } else {
                $key = sprintf('whmcs-%s-%s-s%d-p%d-%s', $scope, $hostFp, $serviceId, $packageId, gmdate('Y-m-d'));
            }
        }

        $client->extendLine($lineId, $packageId, $lineType, $key);

        return 'success';
    } catch (Throwable $e) {
        zeus_log(ucfirst($scope), $params, $e->getMessage());

        return zeus_safeAdminError($e->getMessage());
    }
}

/**
 * Package changes are NOT silently wired to paid /extend calls to prevent unintended credit charges
 * on prorated upgrades or configurable option changes.
 *
 * @param  array<string, mixed>  $params
 */
function zeus_ChangePackage(array $params): string
{
    if (! empty($params['zeus_allow_changepackage_extend'])) {
        return zeus_performExtend($params, 'upgrade');
    }

    return 'Automatic Zeus package switching via /extend is disabled to prevent unintended credit deductions. Use "Extend Line" or update the line in Zeus Panel.';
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
        'Extend Line' => 'ExtendLine',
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

        return zeus_safeAdminError($e->getMessage());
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
        'isExpired' => false,
        'error' => null,
    ];

    try {
        $client = zeus_buildClient($params);
        $lineId = $client->resolveLineId(zeus_storedLineId($params), $vars['username']);
        $response = $client->getLine($lineId);
        $line = is_array($response['data'] ?? null) ? $response['data'] : null;
        $vars['line'] = $line;

        if (is_array($line) && ! empty($line['expires_at']) && is_string($line['expires_at'])) {
            $ts = strtotime($line['expires_at']);
            if ($ts !== false && $ts < time()) {
                $vars['isExpired'] = true;
            }
        }
    } catch (Throwable $e) {
        zeus_log('ClientArea', $params, $e->getMessage());
        $vars['error'] = 'Unable to load live stream status right now.';
    }

    return [
        'tabOverviewReplacementTemplate' => 'templates/overview.tpl',
        'templateVariables' => $vars,
    ];
}

/**
 * Log strictly allowlisted non-sensitive context to WHMCS module log.
 *
 * @param  array<string, mixed>  $params
 */
function zeus_log(string $action, array $params, string $message): void
{
    if (! function_exists('logModuleCall')) {
        return;
    }

    $safe = [
        'serviceid' => $params['serviceid'] ?? null,
        'userid' => $params['userid'] ?? null,
        'pid' => $params['pid'] ?? null,
        'serverid' => $params['serverid'] ?? null,
        'serverhostname' => $params['serverhostname'] ?? null,
        'serversecure' => ! empty($params['serversecure']),
    ];

    try {
        logModuleCall('zeus', $action, $safe, $message);
    } catch (Throwable) {
        // Never allow logging failures to mask the primary provisioning outcome.
    }
}
