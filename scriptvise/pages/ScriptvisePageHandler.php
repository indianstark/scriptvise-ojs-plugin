<?php

/**
 * @file plugins/generic/scriptvise/pages/ScriptvisePageHandler.php
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ScriptvisePageHandler
 *
 * @brief Pages outside the dialogs:
 *   /<journal>/scriptvise/connect  — a journal manager starts the sign-in at Scriptvise (OAuth 2.0 + PKCE)
 *   /index/scriptvise/callback     — Scriptvise sends the manager back here with a one-time code
 *   /index/scriptvise/webhook      — Scriptvise's signed "check.updated" notification (only says "look again")
 */

namespace APP\plugins\generic\scriptvise\pages;

use APP\core\Application;
use APP\handler\Handler;
use APP\notification\NotificationManager;
use APP\plugins\generic\scriptvise\classes\CheckService;
use APP\plugins\generic\scriptvise\classes\ScriptviseClient;
use APP\plugins\generic\scriptvise\classes\ScriptviseException;
use APP\plugins\generic\scriptvise\ScriptvisePlugin;
use PKP\security\Role;

class ScriptvisePageHandler extends Handler
{
    /** Notification types (the same values in OJS 3.4 and 3.5). */
    public const SUCCESS = 1;
    public const WARNING = 2;
    public const ERROR = 3;

    public function __construct(public ScriptvisePlugin $plugin)
    {
        parent::__construct();
    }

    public function authorize($request, &$args, $roleAssignments)
    {
        return true; // each operation checks its caller itself (the webhook has no OJS user)
    }

    protected function isManager($request, int $contextId): bool
    {
        $user = $request->getUser();
        // CONTEXT_SITE is the site's "context" in both OJS 3.4 (0) and 3.5 (null).
        return $user && ($user->hasRole([Role::ROLE_ID_MANAGER], $contextId) || $user->hasRole([Role::ROLE_ID_SITE_ADMIN], Application::CONTEXT_SITE));
    }

    protected function settingsUrl($request, $context): string
    {
        return $request->getDispatcher()->url($request, Application::ROUTE_PAGE, $context->getPath(), 'management', 'settings', ['website'], null, 'plugins');
    }

    /** Starts the sign-in at Scriptvise for the current journal. */
    public function connect($args, $request)
    {
        $context = $request->getContext();
        if (!$context || !$this->plugin->getEnabled((int) $context->getId()) || !$this->isManager($request, (int) $context->getId())) {
            $this->respond(404, "Not found.");
        }
        $connection = $this->plugin->connection((int) $context->getId());
        if (!$connection->hasCredentials()) {
            $this->notify($request, self::ERROR, __('plugins.generic.scriptvise.error.notConfigured'));
            $request->redirectUrl($this->settingsUrl($request, $context));
            return;
        }
        $pkce = ScriptviseClient::pkcePair();
        $state = $context->getId() . '.' . ScriptviseClient::b64url(random_bytes(24));
        $this->plugin->updateSetting((int) $context->getId(), 'oauthPending', json_encode([
            'state_hash' => hash('sha256', $state), 'verifier' => $pkce['verifier'], 'user_id' => (int) $request->getUser()->getId(), 'expires' => time() + 600,
        ]), 'string');
        $request->redirectUrl($connection->client()->authorizeUrl($this->plugin->redirectUri($request), $state, $pkce['challenge']));
    }

    /** Scriptvise sends the manager back with ?code&state (or ?error). */
    public function callback($args, $request)
    {
        $state = (string) $request->getUserVar('state');
        if (!preg_match('/^(\d+)\.[A-Za-z0-9_-]{20,64}$/', $state, $m)) {
            $this->respond(404, "Not found.");
        }
        $contextId = (int) $m[1];
        $context = Application::getContextDAO()->getById($contextId);
        $pending = json_decode((string) $this->plugin->getSetting($contextId, 'oauthPending'), true);
        if (!$context || !$this->plugin->getEnabled($contextId) || !is_array($pending) || !hash_equals((string) $pending['state_hash'], hash('sha256', $state))) {
            $this->respond(404, "Not found.");
        }
        // The sign-in can be finished only by the manager who started it, within 10 minutes, and only once.
        $this->plugin->updateSetting($contextId, 'oauthPending', '', 'string');
        $user = $request->getUser();
        $back = $this->settingsUrl($request, $context);
        if (!$user || (int) $user->getId() !== (int) $pending['user_id'] || $pending['expires'] < time() || !$this->isManager($request, $contextId)) {
            $this->notify($request, self::ERROR, __('plugins.generic.scriptvise.connect.expired'));
            $request->redirectUrl($back);
            return;
        }
        if ($request->getUserVar('error') || !$request->getUserVar('code')) {
            $this->notify($request, self::WARNING, __('plugins.generic.scriptvise.connect.denied'));
            $request->redirectUrl($back);
            return;
        }
        $connection = $this->plugin->connection($contextId);
        try {
            $tokens = $connection->client()->exchangeCode((string) $request->getUserVar('code'), (string) $pending['verifier'], $this->plugin->redirectUri($request));
            if (($tokens['organization_role'] ?? 'admin') !== 'admin') {
                $connection->client()->revoke($tokens['refresh_token']);
                throw new ScriptviseException(__('plugins.generic.scriptvise.connect.notAdmin'));
            }
            $connection->store($tokens + ['connected_by' => (int) $user->getId(), 'connected_at' => gmdate('c')]);
            $this->notify($request, self::SUCCESS, __('plugins.generic.scriptvise.connect.done', ['organization' => $tokens['organization_name'] ?? '']));
        } catch (ScriptviseException $e) {
            $this->notify($request, self::ERROR, $e->getMessage());
        }
        $request->redirectUrl($back);
    }

    /** Scriptvise's signed notification. Verified with the journal's webhook secret, then the status is read back. */
    public function webhook($args, $request)
    {
        header('Cache-Control: no-store');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->respond(405, "Method not allowed.");
        }
        $payload = (string) file_get_contents('php://input', false, null, 0, 16 * 1024);
        $body = json_decode($payload, true);
        $remoteId = is_array($body) ? (string) ($body['id'] ?? '') : '';
        $ref = is_array($body) ? ($body['metadata']['easquare_check_id'] ?? null) : null;
        $row = preg_match('/^[0-9a-f-]{36}$/i', $remoteId) ? CheckService::findByRemote($remoteId, is_string($ref) ? $ref : null) : null;
        $secret = $row && $this->plugin->getEnabled((int) $row->context_id) ? (string) $this->plugin->getSetting((int) $row->context_id, 'webhookSecret') : '';
        $ok = $row && ScriptviseClient::verifySignature($payload, (string) ($_SERVER['HTTP_SCRIPTVISE_SIGNATURE'] ?? ''), (string) ($_SERVER['HTTP_SCRIPTVISE_TIMESTAMP'] ?? ''), $secret);
        if (!$ok) {
            $this->respond(400, "Signature not valid.");
        }
        try {
            (new CheckService($this->plugin->connection((int) $row->context_id)))->refresh($row);
        } catch (ScriptviseException $e) {
            if ($e->isRetry()) {
                $this->respond(503, "Try again later."); // Scriptvise retries the delivery later
            }
        }
        $this->respond(200, 'ok');
    }

    /**
     * Sends a plain-text answer and ends the request. (OJS 3.5 would otherwise replace the status code with 200 after
     * the handler returns, and Dispatcher::handle404() no longer exists there.)
     */
    protected function respond(int $status, string $text): void // (always exits; `never` needs PHP 8.1, OJS 3.4 runs on 8.0)
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo $text;
        exit;
    }

    protected function notify($request, int $type, string $text): void
    {
        if ($user = $request->getUser()) {
            (new NotificationManager())->createTrivialNotification((int) $user->getId(), $type, ['contents' => $text]);
        }
    }
}
