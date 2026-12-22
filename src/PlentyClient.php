<?php
declare(strict_types=1);

namespace Ovs;

/**
 * Small client for the PlentyONE REST API.
 * The access token is cached in tbl_ovs_cache and renewed when it expires or is rejected.
 */
final class PlentyClient
{
    private const TOKEN_CACHE = 'plenty_token';
    private const COUNTRY_CACHE = 'plenty_countries';
    private const USER_ID_CACHE = 'plenty_user_id';

    private ?string $token = null;

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * Loads an order with its addresses (including the address options: VAT number, phone, ...).
     */
    public function getOrder(int $orderId): array
    {
        return $this->request('GET', 'orders/' . $orderId, ['with' => ['addresses']]);
    }

    /**
     * Sets the order status, e.g. 1.01.
     */
    public function setOrderStatus(int $orderId, float $statusId): void
    {
        $this->request('PUT', 'orders/' . $orderId, [], ['statusId' => $statusId]);
    }

    /**
     * Adds an internal comment to the order (not visible to the customer). The text may contain HTML.
     * Plenty requires an author for internal comments: the API user, or PLTY_COMMENT_USER_ID.
     */
    public function addOrderComment(int $orderId, string $html): void
    {
        $this->request('POST', 'comments', [], [
            'referenceType' => 'order',
            'referenceValue' => $orderId,
            'text' => $html,
            'isVisibleForContact' => false,
            'userId' => $this->commentUserId(),
        ]);
    }

    /**
     * The backend user id used as comment author: PLTY_COMMENT_USER_ID from .env,
     * otherwise the id of the API user itself (GET /rest/user, cached for a day).
     */
    private function commentUserId(): int
    {
        $configured = Config::int('PLTY_COMMENT_USER_ID', 0);
        if ($configured > 0) {
            return $configured;
        }

        $cached = $this->cacheGet(self::USER_ID_CACHE);
        if ($cached !== null) {
            return (int) $cached;
        }

        $user = $this->request('GET', 'user');
        $userId = (int) ($user['userId'] ?? $user['id'] ?? 0);
        if ($userId <= 0) {
            throw new \RuntimeException('Could not determine the id of the Plenty API user, set PLTY_COMMENT_USER_ID in .env.');
        }

        $this->cacheSet(self::USER_ID_CACHE, (string) $userId, 86400);

        return $userId;
    }

    /**
     * @return array<int, string> Plenty country id => ISO 3166-1 alpha-2 code
     */
    public function getCountryIsoCodes(): array
    {
        $cached = $this->cacheGet(self::COUNTRY_CACHE);
        if ($cached !== null) {
            return json_decode($cached, true, 512, JSON_THROW_ON_ERROR);
        }

        $map = [];
        foreach ($this->request('GET', 'orders/shipping/countries') as $country) {
            if (isset($country['id'], $country['isoCode2'])) {
                $map[(int) $country['id']] = strtoupper((string) $country['isoCode2']);
            }
        }

        if ($map === []) {
            throw new \RuntimeException('Plenty API returned no countries.');
        }

        $this->cacheSet(self::COUNTRY_CACHE, json_encode($map, JSON_THROW_ON_ERROR), 86400);

        return $map;
    }

    private function request(string $method, string $path, array $query = [], ?array $json = null, bool $retryOnAuth = true): array
    {
        $url = $this->baseUrl() . ltrim($path, '/');
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        $headers = ['Authorization: Bearer ' . $this->token(), 'Accept: application/json'];
        $payload = null;
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        [$status, $body] = $this->http($method, $url, $headers, $payload);

        if ($status === 401 && $retryOnAuth) {
            $this->token = null;
            $this->cacheDelete(self::TOKEN_CACHE);

            return $this->request($method, $path, $query, $json, false);
        }

        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException(sprintf('Plenty API %s %s returned HTTP %d: %s', $method, $path, $status, mb_substr($body, 0, 500)));
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new \RuntimeException(sprintf('Plenty API %s %s returned no JSON.', $method, $path));
        }

        return $data;
    }

    private function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }

        $cached = $this->cacheGet(self::TOKEN_CACHE);
        if ($cached !== null) {
            return $this->token = $cached;
        }

        [$status, $body] = $this->http(
            'POST',
            $this->baseUrl() . 'login',
            ['Accept: application/json', 'Content-Type: application/json'],
            json_encode([
                'username' => Config::require('PLTY_API_USER'),
                'password' => Config::require('PLTY_API_PW'),
            ], JSON_THROW_ON_ERROR)
        );

        $data = json_decode($body, true);
        if ($status !== 200 || !is_array($data) || empty($data['accessToken'])) {
            throw new \RuntimeException(sprintf('Plenty API login failed with HTTP %d.', $status));
        }

        // renew 10 minutes before it runs out
        $ttl = max(60, (int) ($data['expiresIn'] ?? 3600) - 600);
        $this->cacheSet(self::TOKEN_CACHE, (string) $data['accessToken'], $ttl);

        return $this->token = (string) $data['accessToken'];
    }

    /**
     * @return array{0: int, 1: string} HTTP status and body
     */
    private function http(string $method, string $url, array $headers, ?string $body = null): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($ch);
        if ($response === false) {
            $error = curl_error($ch);
            throw new \RuntimeException(sprintf('Plenty API %s %s failed: %s', $method, parse_url($url, PHP_URL_PATH), $error));
        }

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) $response];
    }

    private function baseUrl(): string
    {
        return rtrim(Config::require('PLTY_API'), '/') . '/';
    }

    private function cacheGet(string $name): ?string
    {
        $row = $this->db->record(
            'SELECT value FROM tbl_ovs_cache WHERE name = :name AND expires_at > UTC_TIMESTAMP()',
            ['name' => $name]
        );

        return $row === null ? null : (string) $row['value'];
    }

    private function cacheSet(string $name, string $value, int $ttlSeconds): void
    {
        $this->db->exec(
            'INSERT INTO tbl_ovs_cache (name, value, expires_at)
             VALUES (:name, :value, UTC_TIMESTAMP() + INTERVAL :ttl SECOND)
             ON DUPLICATE KEY UPDATE value = VALUES(value), expires_at = VALUES(expires_at)',
            ['name' => $name, 'value' => $value, 'ttl' => $ttlSeconds]
        );
    }

    private function cacheDelete(string $name): void
    {
        $this->db->exec('DELETE FROM tbl_ovs_cache WHERE name = :name', ['name' => $name]);
    }
}
