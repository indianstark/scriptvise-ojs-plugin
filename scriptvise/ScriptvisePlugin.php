<?php

/**
 * @file plugins/generic/scriptvise/ScriptvisePlugin.php
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ScriptvisePlugin
 *
 * @brief Scriptvise checks for OJS. A journal manager enters the journal's Scriptvise client ID and secret and connects
 *   the journal's Scriptvise organisation once (OAuth sign-in at Scriptvise). Editors then find a "Check plagiarism"
 *   action beside every manuscript file of a submission: it shows the exact price, sends the file only after the editor
 *   confirms that price, follows the check and offers the report PDF for download.
 */

namespace APP\plugins\generic\scriptvise;

use APP\core\Application;
use APP\plugins\generic\scriptvise\classes\CheckService;
use APP\plugins\generic\scriptvise\classes\Connection;
use APP\plugins\generic\scriptvise\classes\ScriptviseGridFeature;
use APP\plugins\generic\scriptvise\classes\ScriptviseSettingsForm;
use APP\plugins\generic\scriptvise\classes\migration\ScriptviseMigration;
use APP\plugins\generic\scriptvise\controllers\ScriptviseCheckHandler;
use APP\plugins\generic\scriptvise\pages\ScriptvisePageHandler;
use APP\template\TemplateManager;
use PKP\config\Config;
use PKP\core\JSONMessage;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\security\Role;

class ScriptvisePlugin extends GenericPlugin
{
    public const COMPONENT = 'plugins.generic.scriptvise.controllers.ScriptviseCheckHandler';

    /**
     * Services this plugin can order (owner, 25 Nov 2026: "just ai detection + plagiarism"). Plagiarism Check is on by
     * default; AI Detection can be switched on. Manuscript Readiness and Journal Match are not offered in OJS.
     */
    /**
     * Contract v1.7 (26 Nov 2026): "plagiarism" is Scriptvise's Plagiarism + AI Detection, one scan and one price, with
     * the AI result in `summary.ai_detection`. The separate "ai_detection" service is not offered (off in production).
     */
    public const SERVICES = ['plagiarism'];

    /**
     * OJS 3.4 file grids that get the Scriptvise column. Editors and journal managers order checks billed to the
     * journal; authors (owner, 25 Nov 2026) get a "Check plagiarism" link to Scriptvise, where they register and pay
     * themselves.
     */
    public const FILE_GRIDS = [
        'editorsubmissiondetailsfilesgridhandler',  // Submission stage: the manuscript files (editors)
        'authorsubmissiondetailsfilesgridhandler',  // Submission stage: the manuscript files (author's view)
        'editorreviewfilesgridhandler',             // Review stage: files sent for review
        'finaldraftfilesgridhandler',               // Copyediting: draft files
    ];

    /** Scriptvise's public page where an author registers or signs in, uploads the manuscript and pays. */
    public const AUTHOR_PATH = '/checks/plagiarism-ai-detection?from=ojs';

    public function register($category, $path, $mainContextId = null)
    {
        $success = parent::register($category, $path, $mainContextId);
        if (!$success || Application::isUnderMaintenance()) {
            return $success;
        }
        // The sign-in return address and the webhook are site-wide (/index/scriptvise/…, one address per OJS
        // installation), so the page handler is registered on every request; it checks the plugin is enabled for the
        // journal the request concerns.
        Hook::add('LoadHandler', [$this, 'callbackLoadHandler']);
        if ($this->getEnabled($mainContextId)) {
            Hook::add('LoadComponentHandler', [$this, 'callbackLoadComponentHandler']);
            foreach (self::FILE_GRIDS as $grid) {
                Hook::add($grid . '::initfeatures', [$this, 'callbackFileGrid']);
            }
            Hook::add('TemplateManager::display', [$this, 'callbackTemplateDisplay']);
        }
        return $success;
    }

    public function getDisplayName()
    {
        return __('plugins.generic.scriptvise.displayName');
    }

    public function getDescription()
    {
        return __('plugins.generic.scriptvise.description');
    }

    public function getInstallMigration()
    {
        return new ScriptviseMigration();
    }

    public function connection(int $contextId): Connection
    {
        return new Connection($this, $contextId);
    }

    public function httpClient(): \GuzzleHttp\Client
    {
        return Application::get()->getHttpClient();
    }

    /** The services a journal manager switched on (default: plagiarism only). */
    public function enabledServices(int $contextId): array
    {
        $s = $this->getSetting($contextId, 'services');
        $s = is_string($s) ? (json_decode($s, true) ?: explode(',', $s)) : $s;
        $s = array_values(array_intersect(self::SERVICES, is_array($s) && $s ? $s : ['plagiarism']));
        return $s ?: ['plagiarism'];
    }

    /**
     * The text of the action beside a file, over every check the journal switched on: "Checking…" while any is
     * running, then "Report ready" when any has a report, "Check failed" when the last attempt failed, otherwise the
     * action ("Check plagiarism", or "Scriptvise checks" with both checks on).
     */
    public function fileLabel(int $contextId, int $submissionFileId, int $fileId): string
    {
        $services = $this->enabledServices($contextId);
        $connection = $this->connection($contextId);
        $checks = $connection->isConnected() ? new CheckService($connection) : null;
        $states = [];
        foreach ($services as $service) {
            $row = $checks?->latest($submissionFileId, $fileId, $service);
            // A running check is read back from Scriptvise when the file list is shown, so the label moves on even
            // without a webhook. Only running checks cost a request; any problem leaves the label as it was.
            if ($row && in_array($row->status, CheckService::ACTIVE, true) && strtotime($row->updated_at . ' UTC') < time() - 15) {
                try {
                    $row = $checks->refresh($row);
                } catch (\Throwable $e) {
                    // shown again on the next view
                }
            }
            $states[] = $row->status ?? null;
        }
        if (array_intersect($states, CheckService::ACTIVE)) {
            return __('plugins.generic.scriptvise.state.running');
        }
        if (in_array('completed', $states, true)) {
            return __('plugins.generic.scriptvise.state.ready');
        }
        if (in_array('failed', $states, true)) {
            return __('plugins.generic.scriptvise.state.failed');
        }
        return count($services) === 1 ? __('plugins.generic.scriptvise.action.' . $services[0]) : __('plugins.generic.scriptvise.action.any');
    }

    /** The session's CSRF token (OJS 3.4: PKP session; OJS 3.5: Laravel session). */
    public static function csrfToken($request): string
    {
        $session = $request->getSession();
        return (string) (method_exists($session, 'getCSRFToken') ? $session->getCSRFToken() : $session->token());
    }

    /** May this user order checks for this journal (journal manager, editor, or site administrator)? */
    public function canOrder($user, int $contextId): bool
    {
        // CONTEXT_SITE is the site's "context" in both OJS 3.4 (0) and 3.5 (null).
        return $user && ($user->hasRole([Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR], $contextId) || $user->hasRole([Role::ROLE_ID_SITE_ADMIN], Application::CONTEXT_SITE));
    }

    /** Is the author link on for this journal? (On unless a journal manager switched it off.) */
    public function authorLinkEnabled(int $contextId): bool
    {
        return $this->getSetting($contextId, 'authorLink') !== false && $this->getSetting($contextId, 'authorLink') !== '0';
    }

    /**
     * Must editors see and confirm the price before each check? Off by default (owner, 26 Nov 2026): the publisher
     * agrees to Scriptvise's prices and monthly invoice when connecting, and editors check with one click.
     */
    public function confirmsPrice(int $contextId): bool
    {
        return $this->getSetting($contextId, 'confirmPrice') === '1';
    }

    /** Does this user see the author link (an author in this journal who cannot order checks for it)? */
    public function seesAuthorLink($user, int $contextId): bool
    {
        return $user && $this->authorLinkEnabled($contextId) && !$this->canOrder($user, $contextId) && $user->hasRole([Role::ROLE_ID_AUTHOR], $contextId);
    }

    /** Where the author link goes: Scriptvise's check page (sandbox or production, as the journal is set up). */
    public function authorUrl(int $contextId): string
    {
        return $this->connection($contextId)->baseUrl() . self::AUTHOR_PATH;
    }

    /**
     * OJS 3.5 shows workflow files in Vue file lists instead of grids: on backend pages, load a small script that adds
     * the Scriptvise column to them (it does nothing on OJS 3.4, whose grids get the column from callbackFileGrid).
     */
    public function callbackTemplateDisplay($hookName, $args)
    {
        $templateMgr = $args[0];
        $request = Application::get()->getRequest();
        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || (!$this->canOrder($user, (int) $context->getId()) && !$this->seesAuthorLink($user, (int) $context->getId()))) {
            return false;
        }
        $templateMgr->addJavaScript('scriptvise-config', 'window.pkp = window.pkp || {}; pkp.scriptvise = ' . json_encode([
            'component' => self::COMPONENT,
            'column' => __('plugins.generic.scriptvise.column'),
            'dialogTitle' => __('plugins.generic.scriptvise.dialogTitle', ['file' => '{file}']),
            'action' => $this->canOrder($user, (int) $context->getId()) ? $this->fileLabelDefault((int) $context->getId()) : __('plugins.generic.scriptvise.author.action'),
        ]) . ';', ['inline' => true, 'contexts' => 'backend', 'priority' => TemplateManager::STYLE_SEQUENCE_LAST]);
        // After OJS's own bundle (js/build.js, priority LATE) and before the page starts its app (pkp.registry.init).
        $templateMgr->addJavaScript('scriptvise-filemanager', $request->getBaseUrl() . '/' . $this->getPluginPath() . '/js/fileManager.js',
            ['contexts' => 'backend', 'priority' => TemplateManager::STYLE_SEQUENCE_LAST]);
        return false;
    }

    protected function fileLabelDefault(int $contextId): string
    {
        $services = $this->enabledServices($contextId);
        return count($services) === 1 ? __('plugins.generic.scriptvise.action.' . $services[0]) : __('plugins.generic.scriptvise.action.any');
    }

    /** OAuth return address, the same for every journal of this OJS installation (registered with Scriptvise). */
    /**
     * Always `<base_url>/index.php/index/scriptvise/callback`, whatever the site's URL settings ("restful_urls" leaves
     * out index.php in links, but OJS still answers this form), because that is exactly the address Scriptvise
     * registers for an OJS site from its base address.
     */
    public function redirectUri($request): string
    {
        return $this->siteAddress('callback');
    }

    public function webhookUrl($request): string
    {
        return $this->siteAddress('webhook');
    }

    /** The OJS site's address as the publisher enters it at Scriptvise (the part before /index.php). */
    public function siteBase(): string
    {
        return rtrim((string) Config::getVar('general', 'base_url'), '/');
    }

    protected function siteAddress(string $op): string
    {
        return $this->siteBase() . '/index.php/index/scriptvise/' . $op;
    }

    // ------------------------------------------------------------------------------------------------- hooks

    /** Page handler for /scriptvise/connect, /scriptvise/callback and /scriptvise/webhook. */
    public function callbackLoadHandler($hookName, $args)
    {
        $page = $args[0];
        $handler = & $args[3];
        if ($page === 'scriptvise') {
            $handler = new ScriptvisePageHandler($this);
            return true;
        }
        return false;
    }

    public function callbackLoadComponentHandler($hookName, $params)
    {
        $component = $params[0];
        $componentInstance = & $params[2];
        if ($component === self::COMPONENT) {
            $componentInstance = new ScriptviseCheckHandler($this);
            return true;
        }
        return false;
    }

    /** Adds the Scriptvise column (one action per file row) to the editorial file grids, via a grid feature. */
    public function callbackFileGrid($hookName, $params)
    {
        $request = $params[1];
        $features = & $params[3];
        $context = $request->getContext();
        if ($context) {
            $features[] = new ScriptviseGridFeature($this, (int) $context->getId());
        }
        return false;
    }

    // ------------------------------------------------------------------------------------------------- settings

    public function getActions($request, $actionArgs)
    {
        $actions = parent::getActions($request, $actionArgs);
        if (!$this->getEnabled()) {
            return $actions;
        }
        $router = $request->getRouter();
        array_unshift($actions, new LinkAction(
            'settings',
            new AjaxModal($router->url($request, null, null, 'manage', null, ['verb' => 'settings', 'plugin' => $this->getName(), 'category' => 'generic']), $this->getDisplayName()),
            __('manager.plugins.settings'),
            null
        ));
        return $actions;
    }

    public function manage($args, $request)
    {
        $context = $request->getContext();
        if (!$context) {
            return parent::manage($args, $request);
        }
        $contextId = (int) $context->getId();
        switch ($request->getUserVar('verb')) {
            case 'settings':
                $form = new ScriptviseSettingsForm($this, $contextId);
                if ($request->getUserVar('save')) {
                    $form->readInputData();
                    if ($form->validate()) {
                        $form->execute();
                        return new JSONMessage(true);
                    }
                } else {
                    $form->initData();
                }
                return new JSONMessage(true, $form->fetch($request));
            case 'disconnect':
                if (!$request->checkCSRF()) {
                    return new JSONMessage(false);
                }
                $connection = $this->connection($contextId);
                if ($t = $connection->tokens()) {
                    try {
                        $connection->client()->revoke($t['refresh_token']);
                    } catch (\Throwable $e) {
                        // already invalid there: forgetting it here is enough
                    }
                }
                $connection->forget();
                return new JSONMessage(true);
        }
        return parent::manage($args, $request);
    }
}
