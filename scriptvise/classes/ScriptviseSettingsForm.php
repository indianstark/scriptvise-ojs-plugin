<?php

/**
 * @file plugins/generic/scriptvise/classes/ScriptviseSettingsForm.php
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ScriptviseSettingsForm
 *
 * @brief Plugin settings for one journal: Scriptvise environment, client ID and secret, webhook secret (optional) and
 *   which checks editors may order; plus the connection to the journal's Scriptvise organisation. A blank secret field
 *   keeps the stored secret (secrets are never shown again).
 */

namespace APP\plugins\generic\scriptvise\classes;

use APP\core\Application;
use APP\plugins\generic\scriptvise\ScriptvisePlugin;
use APP\template\TemplateManager;
use PKP\form\Form;
use PKP\form\validation\FormValidatorCSRF;
use PKP\form\validation\FormValidatorPost;
use PKP\form\validation\FormValidatorRegExp;

class ScriptviseSettingsForm extends Form
{
    public function __construct(protected ScriptvisePlugin $plugin, protected int $contextId)
    {
        parent::__construct($plugin->getTemplateResource('settingsForm.tpl'));
        $this->addCheck(new FormValidatorRegExp($this, 'clientId', 'optional', 'plugins.generic.scriptvise.settings.clientId.invalid', '/^svc_(test|live)_[a-z0-9]{16,40}$/'));
        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));
    }

    public function initData()
    {
        $this->setData('environment', $this->plugin->getSetting($this->contextId, 'environment') ?: 'sandbox');
        $this->setData('clientId', $this->plugin->getSetting($this->contextId, 'clientId'));
        $this->setData('services', $this->plugin->enabledServices($this->contextId));
        parent::initData();
    }

    public function readInputData()
    {
        $this->readUserVars(['environment', 'clientId', 'clientSecret', 'webhookSecret', 'services', 'authorLink', 'authorLinkShown', 'confirmPrice', 'confirmPriceShown']);
        parent::readInputData();
    }

    public function validate($callHooks = true)
    {
        $env = $this->getData('environment') === 'production' ? 'production' : 'sandbox';
        $clientId = trim((string) $this->getData('clientId'));
        // A sandbox client starts with svc_test_, a production client with svc_live_.
        if ($clientId !== '' && !str_starts_with($clientId, $env === 'production' ? 'svc_live_' : 'svc_test_')) {
            $this->addError('clientId', __('plugins.generic.scriptvise.settings.clientId.environment'));
        }
        return parent::validate($callHooks);
    }

    public function fetch($request, $template = null, $display = false)
    {
        $connection = $this->plugin->connection($this->contextId);
        $tokens = $connection->tokens();
        $templateMgr = TemplateManager::getManager($request);
        $context = $request->getContext();
        $templateMgr->assign([
            'pluginName' => $this->plugin->getName(),
            'svSiteAddress' => $this->plugin->siteBase(),
            'svRedirectUri' => $this->plugin->redirectUri($request),
            'svWebhookUrl' => $this->plugin->webhookUrl($request),
            'svHasSecret' => (string) $this->plugin->getSetting($this->contextId, 'clientSecret') !== '',
            'svHasWebhookSecret' => (string) $this->plugin->getSetting($this->contextId, 'webhookSecret') !== '',
            'svConnected' => $connection->isConnected(),
            'svOrganization' => $tokens['organization_name'] ?? null,
            'svConnectedEnvironment' => $tokens['environment'] ?? null,
            'svConnectUrl' => $request->getDispatcher()->url($request, Application::ROUTE_PAGE, $context->getPath(), 'scriptvise', 'connect'),
            'svDisconnectUrl' => $request->getRouter()->url($request, null, null, 'manage', null, ['verb' => 'disconnect', 'plugin' => $this->plugin->getName(), 'category' => 'generic']),
            'svCsrf' => ScriptvisePlugin::csrfToken($request),
            'svAuthorLink' => $this->plugin->authorLinkEnabled($this->contextId),
            'svConfirmPrice' => $this->plugin->confirmsPrice($this->contextId),
        ]);
        return parent::fetch($request, $template, $display);
    }

    public function execute(...$functionArgs)
    {
        $env = $this->getData('environment') === 'production' ? 'production' : 'sandbox';
        $clientId = trim((string) $this->getData('clientId'));
        $before = [(string) $this->plugin->getSetting($this->contextId, 'clientId'), $this->plugin->getSetting($this->contextId, 'environment') ?: 'sandbox'];
        $this->plugin->updateSetting($this->contextId, 'environment', $env, 'string');
        $this->plugin->updateSetting($this->contextId, 'clientId', $clientId, 'string');
        foreach (['clientSecret', 'webhookSecret'] as $secret) {
            $v = trim((string) $this->getData($secret));
            if ($v !== '') {
                $this->plugin->updateSetting($this->contextId, $secret, $v, 'string');
            }
        }
        $services = array_values(array_intersect(ScriptvisePlugin::SERVICES, (array) $this->getData('services')));
        $this->plugin->updateSetting($this->contextId, 'services', json_encode($services ?: ['plagiarism']), 'string');
        // The author-link box is in the form (authorLinkShown); an unticked box arrives as nothing at all.
        if ($this->getData('authorLinkShown')) {
            $this->plugin->updateSetting($this->contextId, 'authorLink', $this->getData('authorLink') ? '1' : '0', 'string');
        }
        if ($this->getData('confirmPriceShown')) {
            $this->plugin->updateSetting($this->contextId, 'confirmPrice', $this->getData('confirmPrice') ? '1' : '0', 'string');
        }
        // Another client or environment: the old connection's tokens cannot be used with it.
        if ($before !== [$clientId, $env]) {
            $this->plugin->connection($this->contextId)->forget();
        }
        parent::execute(...$functionArgs);
    }
}
