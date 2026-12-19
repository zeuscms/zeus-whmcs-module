<?php

declare(strict_types=1);

namespace Zeus\Whmcs;

use JsonException;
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
 * Uses Bearer Sanctum tokens over HTTPS and enforces strict JSON contracts
 * plus deterministic Idempotency-Key headers on credit-charging operations.
 */
final class Client
{
    private string $baseUrl;
    private string $token;
    private int $timeout;
    private bool $verifyTls;
    private bool $allowInsecureHttp;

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
        ?callable $transport = null,
        bool $allowInsecureHttp = false
    ) {
        $this->baseUrl = rtrim(trim($baseUrl), '/');
        $this->token = trim($token);
        $this->timeout = max(1, $timeout);
        $this->verifyTls = $verifyTls;
        $this->allowInsecureHttp = $allowInsecureHttp;
        $this->transport = $transport ?? [self::class, 'curlTransport'];
    }

    /**
     * @return array<string, mixed>
     */
    public function me(): array
    {
        $response = $this->request('GET', '/api/reseller/v1/me');
        $data = is_array($response['data'] ?? null) ? $response['data'] : $response;

        if ($data === [] || (! isset($data['id']) && ! isset($data['username']) && ! isset($data['email']) && ! isset($data['credits']))) {
            throw new ApiException('Zeus API /me returned an unexpected empty or invalid reseller profile.');
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    public function listLines(?string $search = null, int $perPage = 100, int $page = 1): array
    {
        $query = [
            'per_page' => max(1, min(100, $perPage)),
            'page' => max(1, $page),
        ];
        if ($search !== null && $search !== '') {
            $query['search'] = $search;
        }

        $response = $this->request('GET', '/api/reseller/v1/lines?'.http_build_query($query));
        if (! isset($response['data']) || ! is_array($response['data'])) {
            throw new ApiException('Zeus API /lines returned an unexpected response structure.');
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    public function getLine(int $lineId): array
    {
        if ($lineId <= 0) {
            throw new ApiException('Line ID must be a positive integer.');
        }

        $response = $this->request('GET', '/api/reseller/v1/lines/'.$lineId);
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $returnedId = self::parsePositiveInt($data['id'] ?? null);

        if ($returnedId === null || $returnedId !== $lineId) {
            throw new ApiException(sprintf('Zeus API returned unexpected line payload for line #%d.', $lineId));
        }

        return $response;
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
        $response = $this->request('POST', '/api/reseller/v1/lines', $clean, $idempotencyKey);
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];

        if (self::parsePositiveInt($data['id'] ?? null) === null) {
            throw new ApiException('Zeus API did not return a valid numeric line ID after provisioning.');
        }

        return $response;
    }

    /**
     * @param  array{password?: ?string, notes?: ?string, client_email?: ?string, client_phone?: ?string}  $payload
     * @return array<string, mixed>
     */
    public function updateLine(int $lineId, array $payload): array
    {
        if ($lineId <= 0) {
            throw new ApiException('Line ID must be a positive integer.');
        }

        $clean = array_filter($payload, static fn ($v): bool => $v !== null && $v !== '');
        if ($clean === []) {
            throw new ApiException('Update payload cannot be empty.');
        }

        return $this->request('PATCH', '/api/reseller/v1/lines/'.$lineId, $clean);
    }

    /**
     * @return array<string, mixed>
     */
    public function extendLine(int $lineId, int $packageId, string $lineType = 'official', ?string $idempotencyKey = null): array
    {
        if ($lineId <= 0 || $packageId <= 0) {
            throw new ApiException('Line ID and Package ID must be positive integers.');
        }

        $response = $this->request(
            'POST',
            '/api/reseller/v1/lines/'.$lineId.'/extend',
            [
                'package_id' => $packageId,
                'line_type' => $lineType,
            ],
            $idempotencyKey
        );

        $data = is_array($response['data'] ?? null) ? $response['data'] : $response;
        if ($data === []) {
            throw new ApiException('Zeus API /extend returned an empty response.');
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    public function enableLine(int $lineId): array
    {
        return $this->request('POST', '/api/reseller/v1/lines/'.$lineId.'/enable', null, null, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function disableLine(int $lineId): array
    {
        return $this->request('POST', '/api/reseller/v1/lines/'.$lineId.'/disable', null, null, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function killLine(int $lineId): array
    {
        return $this->request('POST', '/api/reseller/v1/lines/'.$lineId.'/kill', null, null, true);
    }

    public function deleteLine(int $lineId): void
    {
        $this->request('DELETE', '/api/reseller/v1/lines/'.$lineId, null, null, true);
    }

    /**
     * Resolve a line ID from either a stored custom field value or paginated exact-username lookup.
     */
    public function resolveLineId(?int $storedLineId, string $username): int
    {
        if ($storedLineId !== null && $storedLineId > 0) {
            return $storedLineId;
        }

        $username = trim($username);
        if ($username === '') {
            throw new ApiException('Cannot locate Zeus line: both Line ID and username are empty.');
        }

        $matches = [];
        for ($page = 1; $page <= 5; $page++) {
            $listing = $this->listLines($username, 100, $page);
            $items = $listing['data'];

            foreach ($items as $item) {
                if (is_array($item) && ($item['username'] ?? null) === $username) {
                    $id = self::parsePositiveInt($item['id'] ?? null);
                    if ($id !== null) {
                        $matches[$id] = $id;
                    }
                }
            }

            if (count($items) < 100) {
                break;
            }
        }

        if (count($matches) === 1) {
            return reset($matches);
        }

        if (count($matches) > 1) {
            throw new ApiException(sprintf('Ambiguous Zeus line lookup: multiple lines matched username "%s". Set the Line ID custom field.', $username), 409);
        }

        throw new ApiException(sprintf('Zeus line not found for username "%s".', $username), 404);
    }

    /**
     * Parse a strictly positive base-10 integer (rejecting floats like "12.9" or scientific notation like "1e3").
     */
    public static function parsePositiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && preg_match('/^[1-9]\d*$/', $trimmed) === 1) {
                return (int) $trimmed;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function request(
        string $method,
        string $path,
        ?array $payload = null,
        ?string $idempotencyKey = null,
        bool $allowEmptyBody = false
    ): array {
        if ($this->baseUrl === '' || $this->token === '') {
            throw new ApiException('Zeus server URL and API bearer token are required.');
        }

        $parsed = parse_url($this->baseUrl);
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = (string) ($parsed['host'] ?? '');
        if ($host === '' || ($scheme !== 'https' && $scheme !== 'http')) {
            throw new ApiException('Zeus server URL must include a valid host and scheme.');
        }
        if ($scheme !== 'https' && ! $this->allowInsecureHttp) {
            throw new ApiException('HTTPS is required for Zeus Reseller API requests. Enable "Secure" on the WHMCS server.');
        }

        $headers = [
            'Authorization' => 'Bearer '.$this->token,
            'Accept' => 'application/json',
            'User-Agent' => 'zeus-whmcs-module/1.1',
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

        if ($status === 204 || ($allowEmptyBody && $status >= 200 && $status < 300 && $rawBody === '')) {
            return [];
        }

        if ($rawBody === '') {
            throw new ApiException(sprintf('Zeus API returned HTTP %d with an empty response body.', $status), $status);
        }

        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ApiException(sprintf('Zeus API returned HTTP %d with non-JSON response.', $status), $status);
        }

        if (! is_array($decoded)) {
            throw new ApiException(sprintf('Zeus API returned HTTP %d with unexpected JSON root type.', $status), $status);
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

        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => $verifyTls,
            CURLOPT_SSL_VERIFYHOST => $verifyTls ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        if (! curl_setopt_array($ch, $options)) {
            $err = curl_error($ch) ?: 'Failed to configure cURL options';
            curl_close($ch);

            return ['status' => 0, 'body' => '', 'error' => $err];
        }

        $result = curl_exec($ch);
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($result === false && $error === '') {
            $error = sprintf('cURL execution failed (errno %d)', $errno);
        }

        return [
            'status' => $status,
            'body' => is_string($result) ? $result : '',
            'error' => $error,
        ];
    }
}
