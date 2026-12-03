<?php

/**
 * @file plugins/generic/scriptvise/classes/Connection.php
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class Connection
 *
 * @brief One journal's connection to its Scriptvise organisation: the client credentials a journal manager entered and
 *   the OAuth tokens from "Connect to Scriptvise". Access tokens last an hour and are refreshed here; every refresh
 *   rotates the refresh token (Scriptvise keeps the previous one valid for 60 seconds, so two editors refreshing at the
 *   same moment both succeed).
 */

namespace APP\plugins\generic\scriptvise\classes;

use APP\plugins\generic\scriptvise\ScriptvisePlugin;

class Connection
{
    public function __construct(protected ScriptvisePlugin $plugin, public int $contextId)
    {
    }

    public function setting(string $name): mixed
    {
        return $this->plugin->getSetting($this->contextId, $name);
    }

    public function environment(): string
    {
        return $this->setting('environment') === 'production' ? 'production' : 'sandbox';
    }

    public function baseUrl(): string
    {
        return ScriptviseClient::BASE_URLS[$this->environment()];
    }

    public function hasCredentials(): bool
    {
        return (string) $this->setting('clientId') !== '' && (string) $this->setting('clientSecret') !== '';
    }

    public function client(): ScriptviseClient
    {
        if (!$this->hasCredentials()) {
            throw new ScriptviseException(__('plugins.generic.scriptvise.error.notConfigured'));
        }
        return new ScriptviseClient($this->baseUrl(), (string) $this->setting('clientId'), (string) $this->setting('clientSecret'), $this->plugin->httpClient());
    }

    public function tokens(): ?array
    {
        $t = $this->setting('tokens');
        $t = is_string($t) ? json_decode($t, true) : $t;
        return is_array($t) && !empty($t['refresh_token']) ? $t : null;
    }

    public function isConnected(): bool
    {
        return $this->hasCredentials() && $this->tokens() !== null;
    }

    public function organizationName(): ?string
    {
        return $this->tokens()['organization_name'] ?? null;
    }

    public function store(array $tokens): void
    {
        $tokens['environment'] = $this->environment();
        $tokens['client_id'] = (string) $this->setting('clientId');
        $this->plugin->updateSetting($this->contextId, 'tokens', json_encode($tokens), 'string');
    }

    public function forget(): void
    {
        $this->plugin->updateSetting($this->contextId, 'tokens', '', 'string');
    }

    /** A valid access token, refreshed when it expires within a minute. Throws ScriptviseException (auth) if not connected. */
    public function accessToken(): string
    {
        $t = $this->tokens();
        if (!$t || !$this->hasCredentials()) {
            throw new ScriptviseException(__('plugins.generic.scriptvise.error.notConnected'), 0, null, ['auth' => true]);
        }
        // Tokens belong to the client and environment they were issued for; after either changes, connect again.
        if (($t['client_id'] ?? null) !== (string) $this->setting('clientId') || ($t['environment'] ?? null) !== $this->environment()) {
            throw new ScriptviseException(__('plugins.generic.scriptvise.error.reconnect'), 0, null, ['auth' => true]);
        }
        if ((int) ($t['expires_at'] ?? 0) > time() + 60) {
            return $t['access_token'];
        }
        try {
            $new = $this->client()->refresh($t['refresh_token']);
        } catch (ScriptviseException $e) {
            if ($e->isAuth() || $e->errorCode() === 'invalid_grant') {
                $this->forget();
            }
            throw $e;
        }
        $new['organization_name'] ??= $t['organization_name'] ?? null;
        $new['organization_id'] ??= $t['organization_id'] ?? null;
        $new['connected_by'] = $t['connected_by'] ?? null;
        $new['connected_at'] = $t['connected_at'] ?? null;
        $this->store($new);
        return $new['access_token'];
    }

    /** Runs $fn with an access token; a 401 on a token that looked valid is retried once after refreshing. */
    public function call(callable $fn): mixed
    {
        try {
            return $fn($this->client(), $this->accessToken());
        } catch (ScriptviseException $e) {
            if (($e->info['status'] ?? 0) !== 401 || !($t = $this->tokens())) {
                throw $e;
            }
            $t['expires_at'] = 0;
            $this->store($t);
            return $fn($this->client(), $this->accessToken());
        }
    }
}
