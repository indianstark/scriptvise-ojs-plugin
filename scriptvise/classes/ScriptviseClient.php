<?php

/**
 * @file plugins/generic/scriptvise/classes/ScriptviseClient.php
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ScriptviseClient
 *
 * @brief HTTP client for the Scriptvise partner API (contract v1.6): OAuth 2.0 with PKCE, services, quotes, checks,
 *   check status, report download and withdrawal. Never follows redirects (Scriptvise answers none) and never logs
 *   tokens or secrets.
 */

namespace APP\plugins\generic\scriptvise\classes;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\MultipartStream;

class ScriptviseClient
{
    public const BASE_URLS = [
        'sandbox' => 'https://scriptvise-test.vercel.app',
        'production' => 'https://scriptvise.com',
    ];

    public const SCOPE = 'organization:checks organization:billing:read';

    /**
     * Services whose check sends manuscript text to a third-party AI: Scriptvise requires the author's permission
     * (contract v1.6). Listed as the API defines them; the plugin itself offers only plagiarism and ai_detection.
     */
    public const AUTHOR_PERMISSION_SERVICES = ['readiness', 'ai_detection'];

    protected string $base;

    public function __construct(
        string $baseUrl,
        protected string $clientId,
        protected string $clientSecret,
        protected Client $http,
        protected int $timeout = 60,
    ) {
        if (!preg_match('#^https://#', $baseUrl)) {
            throw new ScriptviseException('The Scriptvise address must start with https://.');
        }
        $this->base = rtrim($baseUrl, '/');
    }

    public function authorizeUrl(string $redirectUri, string $state, string $codeChallenge): string
    {
        return $this->base . '/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'scope' => self::SCOPE,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{verifier: string, challenge: string} */
    public static function pkcePair(): array
    {
        $verifier = self::b64url(random_bytes(48));
        return ['verifier' => $verifier, 'challenge' => self::b64url(hash('sha256', $verifier, true))];
    }

    public static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public function exchangeCode(string $code, string $verifier, string $redirectUri): array
    {
        return $this->tokenSet($this->call('POST', '/api/partner/oauth/token', [
            'form_params' => [
                'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier,
                'redirect_uri' => $redirectUri, 'client_id' => $this->clientId, 'client_secret' => $this->clientSecret,
            ],
        ]));
    }

    public function refresh(string $refreshToken): array
    {
        return $this->tokenSet($this->call('POST', '/api/partner/oauth/token', [
            'form_params' => [
                'grant_type' => 'refresh_token', 'refresh_token' => $refreshToken,
                'client_id' => $this->clientId, 'client_secret' => $this->clientSecret,
            ],
        ]));
    }

    public function revoke(string $token): void
    {
        $this->call('POST', '/api/partner/oauth/revoke', [
            'form_params' => ['token' => $token, 'client_id' => $this->clientId, 'client_secret' => $this->clientSecret],
        ]);
    }

    /** GET /v1/services: every service with `available`, price and word limits. */
    public function services(string $token): array
    {
        return $this->call('GET', '/api/partner/v1/services', [], $token);
    }

    /**
     * POST /v1/quotes. Without $words the quote covers the service's included words; a longer file is then refused at
     * submission with words_exceed_quote (nothing stored or charged) and must be quoted again with Scriptvise's count.
     */
    public function quote(string $token, string $service, string $fileName, string $sha256, int $sizeBytes, ?int $words = null): array
    {
        $file = ['name' => mb_substr($fileName, 0, 255), 'sha256' => $sha256, 'size_bytes' => $sizeBytes];
        if ($words !== null) {
            $file['words'] = $words;
        }
        return $this->call('POST', '/api/partner/v1/quotes', ['json' => ['service' => $service, 'file' => $file]], $token);
    }

    /** POST /v1/checks (multipart). The same Idempotency-Key always returns the same check and never charges twice. */
    public function submit(string $token, array $p): array
    {
        $parts = [
            ['name' => 'quote_id', 'contents' => $p['quoteId']],
            ['name' => 'service', 'contents' => $p['service']],
            ['name' => 'sha256', 'contents' => $p['sha256']],
            // The contract names this field after Easquare; Scriptvise stores it as the partner's own reference and
            // echoes it in webhooks (proposal: a neutral name, docs/PARTNER_API_PROPOSALS.md).
            ['name' => 'metadata[easquare_check_id]', 'contents' => $p['externalRef']],
            ['name' => 'confirmed_amount', 'contents' => $p['confirmedAmount']],
            ['name' => 'confirmed_currency', 'contents' => $p['confirmedCurrency']],
        ];
        if (!empty($p['authorPermission'])) {
            $parts[] = ['name' => 'metadata[author_permission]', 'contents' => 'granted'];
        }
        $parts[] = ['name' => 'file', 'contents' => $p['contents'], 'filename' => $p['fileName'], 'headers' => ['Content-Type' => $p['mimeType']]];
        $body = new MultipartStream($parts);
        return $this->call('POST', '/api/partner/v1/checks', [
            'body' => $body,
            'headers' => ['Content-Type' => 'multipart/form-data; boundary=' . $body->getBoundary(), 'Idempotency-Key' => $p['idempotencyKey']],
        ], $token);
    }

    public function check(string $token, string $checkId): array
    {
        return $this->call('GET', '/api/partner/v1/checks/' . rawurlencode($checkId), [], $token);
    }

    /** @return array{body: string, sha256: ?string} */
    public function report(string $token, string $checkId): array
    {
        $r = $this->send('GET', '/api/partner/v1/checks/' . rawurlencode($checkId) . '/report', ['headers' => ['Accept' => 'application/pdf']], $token);
        $body = (string) $r->getBody();
        $want = $r->getHeaderLine('Scriptvise-Report-SHA256');
        if ($want !== '' && !hash_equals(strtolower($want), hash('sha256', $body))) {
            throw new ScriptviseException('The report download was incomplete. Please try again.', 0, null, ['retry' => true]);
        }
        return ['body' => $body, 'sha256' => $want ?: null];
    }

    public function withdraw(string $token, string $checkId): array
    {
        return $this->call('DELETE', '/api/partner/v1/checks/' . rawurlencode($checkId), [], $token);
    }

    /** Webhook signature: hex HMAC-SHA256 of "<timestamp>.<raw body>" with the client's webhook secret, within 5 minutes. */
    public static function verifySignature(string $payload, string $signature, string $timestamp, string $secret, ?int $now = null): bool
    {
        if ($secret === '' || !preg_match('/^\d{9,11}$/', $timestamp) || !preg_match('/^[0-9a-f]{64}$/', $signature)) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $timestamp) > 300) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $timestamp . '.' . $payload, $secret), $signature);
    }

    protected function tokenSet(array $j): array
    {
        if (empty($j['access_token']) || empty($j['refresh_token'])) {
            throw new ScriptviseException('Scriptvise did not return a connection.');
        }
        $now = time();
        return [
            'access_token' => $j['access_token'],
            'refresh_token' => $j['refresh_token'],
            'expires_at' => $now + (int) ($j['expires_in'] ?? 3600),
            'refresh_expires_at' => isset($j['refresh_token_expires_in']) ? $now + (int) $j['refresh_token_expires_in'] : null,
            'organization_id' => $j['organization']['id'] ?? null,
            'organization_name' => $j['organization']['name'] ?? null,
            'organization_role' => $j['organization']['role'] ?? null,
        ];
    }

    protected function call(string $method, string $path, array $options = [], ?string $token = null): array
    {
        $r = $this->send($method, $path, $options + ['headers' => []], $token);
        $j = json_decode((string) $r->getBody(), true);
        return is_array($j) ? $j : [];
    }

    protected function send(string $method, string $path, array $options, ?string $token)
    {
        $options['headers'] = ($options['headers'] ?? []) + ['Accept' => 'application/json'];
        if ($token !== null) {
            $options['headers']['Authorization'] = 'Bearer ' . $token;
        }
        $options += ['allow_redirects' => false, 'http_errors' => false, 'timeout' => $this->timeout, 'connect_timeout' => 15];
        try {
            $r = $this->http->request($method, $this->base . $path, $options);
        } catch (\Throwable $e) {
            throw new ScriptviseException('Scriptvise could not be reached. Please try again in a minute.', 0, $e, ['retry' => true]);
        }
        $status = $r->getStatusCode();
        if ($status >= 200 && $status < 300) {
            return $r;
        }
        $text = (string) $r->getBody();
        $j = json_decode($text, true);
        $j = is_array($j) ? $j : [];
        // Partner API errors: { error: "<code>", message, ...extra }; OAuth errors: { error, error_description }.
        $code = is_string($j['error'] ?? null) ? $j['error'] : null;
        $message = $this->redact((string) ($j['message'] ?? $j['error_description'] ?? ''));
        $info = ['status' => $status, 'code' => $code, 'extra' => $j];
        if ($code === 'invalid_client') {
            throw new ScriptviseException('Scriptvise did not accept this journal\'s client ID and secret. Check them in the plugin settings.', $status, null, $info + ['auth' => true]);
        }
        // The connection must be renewed: token invalid/expired/revoked, refresh refused, or a scope missing.
        if ($status === 401 || $code === 'invalid_grant' || $code === 'insufficient_scope') {
            throw new ScriptviseException('The connection to Scriptvise has ended. A journal manager needs to connect again in the plugin settings.', $status, null, $info + ['auth' => true]);
        }
        if ($status === 429 || $status >= 500) {
            throw new ScriptviseException($message ?: 'Scriptvise is busy. Please try again in a minute.', $status, null, $info + ['retry' => true]);
        }
        throw new ScriptviseException($message ?: ('Scriptvise answered HTTP ' . $status . ($code ? ' (' . $code . ')' : '') . '.'), $status, null, $info);
    }

    protected function redact(string $s): string
    {
        foreach ([$this->clientSecret] as $secret) {
            if ($secret !== '') {
                $s = str_replace($secret, '[redacted]', $s);
            }
        }
        return preg_replace('/\b(sva|svr|svk|svs|svw)_[A-Za-z0-9_\-]+/', '[redacted]', $s);
    }
}
