<?php

declare(strict_types=1);

namespace Zeus\Whmcs;

use RuntimeException;

/**
 * Exception raised when the Zeus Reseller Product API returns an error or network failure.
 */
final class ApiException extends RuntimeException
{
    /** @var array<string, mixed> */
    private array $context;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(string $message, int $code = 0, array $context = [])
    {
        parent::__construct($message, $code);
        $this->context = $context;
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }
}

/**
 * HTTP client for the Zeus Reseller Product API (/api/reseller/v1/*).
 *
 * Uses Bearer Sanctum tokens and supports deterministic Idempotency-Key headers
 * on credit-charging operations so WHMCS retries never double-charge resellers.
 */
final class Client
{
    private string $baseUrl;
    private string $token;
    private int $timeout;
    private bool $verifyTls;

    /** @var callable(string, string, array<string, string>, ?string, int, bool): array{status: int, body: string, error: string} */
    private $transport;

    /**
     * @param  callable(string, string, array<string, string>, ?string, int, bool): array{status: int, body: string, error: string}|null  $transport
     */
    public function __construct(
        string $baseUrl,
        string $token,
        int $timeout = 15,
        bool $verifyTls = true,
        ?callable $transport = null
    ) {
        $this->baseUrl = rtrim(trim($baseUrl), '/');
        $this->token = trim($token);
        $this->timeout = max(1, $timeout);
        $this->verifyTls = $verifyTls;
        $this->transport = $transport ?? [self::class, 'curlTransport'];
    }

    /**
     * @return array<string, mixed>
     */
    public function me(): array
    {
        return $this->request('GET', '/api/reseller/v1/me');
    }

    /**
     * @return array<string, mixed>
     */
    public function listLines(?string $search = null, int $perPage = 25): array
    {
        $query = ['per_page' => max(1, min(100, $perPage))];
        if ($search !== null && $search !== '') {
            $query['search'] = $search;
        }

        return $this->request('GET', '/api/reseller/v1/lines?'.http_build_query($query));
    }

    /**
     * @return array<string, mixed>
     */
    public function getLine(int $lineId): array
    {
        return $this->request('GET', '/api/reseller/v1/lines/'.$lineId);
    }

    /**
     * @param  array{
     *     package_id: int,
     *     line_type: string,
     *     device_type: string,
     *     username?: ?string,
     *     password?: ?string,
     *     mac_address?: ?string,
     *     notes?: ?string
     * }  $payload
     * @return array<string, mixed>
     */
    public function createLine(array $payload, ?string $idempotencyKey = null): array
    {
        $clean = array_filter($payload, static fn ($v): bool => $v !== null && $v !== '');

        return $this->request('POST', '/api/reseller/v1/lines', $clean, $idempotencyKey);
    }

    /**
     * @param  array{password?: ?string, notes?: ?string, client_email?: ?string, client_phone?: ?string}  $payload
     * @return array<string, mixed>
     */
    public function updateLine(int $lineId, array $payload): array
    {
        $clean = array_filter($payload, static fn ($v): bool => $v !== null && $v !== '');

        return $this->request('PATCH', '/api/reseller/v1/lines/'.$lineId, $clean);
    }

    /**
     * @return array<string, mixed>
     */
    public function extendLine(int $lineId, int $packageId, string $lineType = 'official', ?string $idempotencyKey = null): array
    {
        return $this->request(
            'POST',
            '/api/reseller/v1/lines/'.$lineId.'/extend',
            [
                'package_id' => $packageId,
                'line_type' => $lineType,
            ],
            $idempotencyKey
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function enableLine(int $lineId): array
    {
        return $this->request('POST', '/api/reseller/v1/lines/'.$lineId.'/enable');
    }

    /**
     * @return array<string, mixed>
     */
    public function disableLine(int $lineId): array
    {
        return $this->request('POST', '/api/reseller/v1/lines/'.$lineId.'/disable');
    }

    /**
     * @return array<string, mixed>
     */
    public function killLine(int $lineId): array
    {
        return $this->request('POST', '/api/reseller/v1/lines/'.$lineId.'/kill');
    }

    public function deleteLine(int $lineId): void
    {
        $this->request('DELETE', '/api/reseller/v1/lines/'.$lineId);
    }

    /**
     * Resolve a line ID from either a stored custom field value or username lookup.
     */
    public function resolveLineId(?int $storedLineId, string $username): int
    {
        if ($storedLineId !== null && $storedLineId > 0) {
            return $storedLineId;
        }

        if (trim($username) === '') {
            throw new ApiException('Cannot locate Zeus line: both Line ID and username are empty.');
        }

        $listing = $this->listLines($username, 25);
        $items = $listing['data'] ?? [];

        if (is_array($items)) {
            foreach ($items as $item) {
                if (is_array($item) && ($item['username'] ?? null) === $username && isset($item['id'])) {
                    return (int) $item['id'];
                }
            }
        }

        throw new ApiException(sprintf('Zeus line not found for username "%s".', $username), 404);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload = null, ?string $idempotencyKey = null): array
    {
        if ($this->baseUrl === '' || $this->token === '') {
            throw new ApiException('Zeus server URL and API bearer token are required.');
        }

        $headers = [
            'Authorization' => 'Bearer '.$this->token,
            'Accept' => 'application/json',
            'User-Agent' => 'zeus-whmcs-module/1.0',
        ];

        $body = null;
        if ($payload !== null) {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
            $headers['Content-Type'] = 'application/json';
        }

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $headers['Idempotency-Key'] = trim($idempotencyKey);
        }

        $url = $this->baseUrl.$path;
        $response = ($this->transport)($method, $url, $headers, $body, $this->timeout, $this->verifyTls);

        if ($response['error'] !== '') {
            throw new ApiException('Zeus API connection error: '.$response['error']);
        }

        $status = $response['status'];
        $rawBody = trim($response['body']);

        if ($status === 204 || ($status >= 200 && $status < 300 && $rawBody === '')) {
            return [];
        }

        $decoded = json_decode($rawBody, true);
        if (! is_array($decoded)) {
            if ($status >= 200 && $status < 300) {
                return [];
            }

            throw new ApiException(sprintf('Zeus API returned HTTP %d with non-JSON response.', $status), $status);
        }

        if ($status < 200 || $status >= 300) {
            $message = (string) ($decoded['message'] ?? $decoded['error'] ?? ('Zeus API error (HTTP '.$status.')'));
            if (isset($decoded['errors']) && is_array($decoded['errors'])) {
                $first = reset($decoded['errors']);
                if (is_array($first) && isset($first[0])) {
                    $message = (string) $first[0];
                } elseif (is_string($first)) {
                    $message = $first;
                }
            }

            throw new ApiException($message, $status, $decoded);
        }

        return $decoded;
    }

    /**
     * Default cURL transport.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, error: string}
     */
    private static function curlTransport(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeout,
        bool $verifyTls
    ): array {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'Failed to initialize cURL'];
        }

        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k.': '.$v;
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => $verifyTls,
            CURLOPT_SSL_VERIFYHOST => $verifyTls ? 2 : 0,
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $result = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [
            'status' => $status,
            'body' => is_string($result) ? $result : '',
            'error' => $error,
        ];
    }
}
