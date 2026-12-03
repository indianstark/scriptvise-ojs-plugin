<?php

/**
 * @file plugins/generic/scriptvise/controllers/ScriptviseCheckHandler.php
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ScriptviseCheckHandler
 *
 * @brief The dialog behind "Check plagiarism" on a submission file. Only journal managers and the submission's
 *   editors can open it (the same access OJS requires to read the file), and only they can spend money:
 *   view     — the price (asked from Scriptvise, free) or the check's status, summary and report
 *   start    — POST: send the file (one click, at the price Scriptvise quotes; or, when the journal asks editors to
 *              confirm prices, with the price the editor confirmed)
 *   requote  — POST: ask for a fresh price
 *   refresh  — read the status back from Scriptvise (the open dialog polls this)
 *   download — the report PDF, streamed from Scriptvise
 *   withdraw — POST: ask Scriptvise to delete the check and its report
 */

namespace APP\plugins\generic\scriptvise\controllers;

use APP\core\Application;
use APP\handler\Handler;
use APP\plugins\generic\scriptvise\classes\CheckService;
use APP\plugins\generic\scriptvise\classes\FileReader;
use APP\plugins\generic\scriptvise\classes\ScriptviseClient;
use APP\plugins\generic\scriptvise\classes\ScriptviseException;
use APP\plugins\generic\scriptvise\ScriptvisePlugin;
use APP\template\TemplateManager;
use PKP\core\JSONMessage;
use PKP\security\authorization\SubmissionFileAccessPolicy;
use PKP\security\Role;

class ScriptviseCheckHandler extends Handler
{
    public const OPS = ['view', 'label', 'start', 'requote', 'refresh', 'download', 'withdraw'];

    /** What an author may open: the popup that links to Scriptvise, and the label beside the file. Nothing else. */
    public const AUTHOR_OPS = ['view', 'label'];

    public function __construct(public ScriptvisePlugin $plugin)
    {
        parent::__construct();
        $this->addRoleAssignment([Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_SITE_ADMIN], self::OPS);
        // Authors of the submission (OJS checks the authorship and the file's stage) see only the link to Scriptvise:
        // never the journal's prices, checks or reports.
        $this->addRoleAssignment([Role::ROLE_ID_AUTHOR], self::AUTHOR_OPS);
    }

    /** Is the current user ordering for the journal (editor, manager, admin), not only an author of the submission? */
    protected function isEditor($request): bool
    {
        return $this->plugin->canOrder($request->getUser(), (int) $request->getContext()->getId());
    }

    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(new SubmissionFileAccessPolicy($request, $args, $roleAssignments, SubmissionFileAccessPolicy::SUBMISSION_FILE_ACCESS_READ, (int) $request->getUserVar('submissionFileId')));
        return parent::authorize($request, $args, $roleAssignments);
    }

    /** Opens at once from what OJS knows; the dialog then asks for a price or the latest status in the background. */
    public function view($args, $request)
    {
        if (!$this->isEditor($request)) {
            return $this->renderAuthor($request);
        }
        return $this->render($request, []);
    }

    /** OJS 3.5 file lists: the text of the action beside the file ("Check plagiarism", "Checking…", "Report ready"). */
    public function label($args, $request)
    {
        $sf = $this->submissionFile();
        $contextId = (int) $request->getContext()->getId();
        if (!FileReader::supported($sf)) {
            return new JSONMessage(true, '');
        }
        if (!$this->isEditor($request)) {
            // Authors: the same words for every file, saying nothing about the journal's own checks.
            return new JSONMessage(true, $this->plugin->seesAuthorLink($request->getUser(), $contextId) ? __('plugins.generic.scriptvise.author.action') : '');
        }
        return new JSONMessage(true, $this->plugin->fileLabel($contextId, (int) $sf->getId(), (int) $sf->getData('fileId')));
    }

    /**
     * The author's popup: the author checks the manuscript on Scriptvise, registering (or signing in) and paying there.
     * Nothing is sent from OJS, and nothing about the journal's own checks is shown.
     */
    protected function renderAuthor($request): JSONMessage
    {
        $context = $request->getContext();
        if (!$this->plugin->seesAuthorLink($request->getUser(), (int) $context->getId())) {
            return new JSONMessage(false, __('plugins.generic.scriptvise.author.off'));
        }
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign([
            'svAuthorUrl' => $this->plugin->authorUrl((int) $context->getId()),
            'svRegisterUrl' => $this->plugin->connection((int) $context->getId())->baseUrl() . '/register',
            'svSandbox' => $this->plugin->connection((int) $context->getId())->environment() === 'sandbox',
            'svJournal' => $context->getLocalizedName(),
            'svFileName' => $this->submissionFile()->getLocalizedData('name'),
        ]);
        return new JSONMessage(true, $templateMgr->fetch($this->plugin->getTemplateResource('author.tpl')));
    }

    public function refresh($args, $request)
    {
        $service = $this->service($request);
        $errors = [];
        $row = $this->checks($request)->latest($this->submissionFile()->getId(), (int) $this->submissionFile()->getData('fileId'), $service);
        if ($row) {
            try {
                $this->checks($request)->refresh($row);
            } catch (ScriptviseException $e) {
                $errors[$service] = $e->getMessage();
            }
        }
        return $this->render($request, $errors, true);
    }

    public function requote($args, $request)
    {
        if (!$request->checkCSRF()) {
            return new JSONMessage(false);
        }
        $errors = [];
        try {
            $file = FileReader::read($this->submissionFile());
            $this->checks($request)->quote($file, $this->service($request), (int) $request->getUser()->getId());
        } catch (ScriptviseException $e) {
            $errors[$this->service($request)] = $e->getMessage();
        }
        return $this->render($request, $errors);
    }

    public function start($args, $request)
    {
        if (!$request->checkCSRF()) {
            return new JSONMessage(false);
        }
        $service = $this->service($request);
        $errors = [];
        if (!$this->plugin->confirmsPrice((int) $request->getContext()->getId())) {
            return $this->startOneClick($request, $service);
        }
        try {
            if ($request->getUserVar('confirm') !== '1') {
                throw new ScriptviseException(__('plugins.generic.scriptvise.error.confirmPrice'));
            }
            $file = FileReader::read($this->submissionFile());
            $row = $this->checks($request)->find((int) $request->getUserVar('rowId'));
            if (!$row || (int) $row->submission_file_id !== $file['submissionFileId'] || $row->service !== $service) {
                throw new ScriptviseException(__('plugins.generic.scriptvise.error.priceChanged'));
            }
            $this->checks($request)->start($row, $file, (int) $request->getUser()->getId(), (string) $request->getUserVar('amount'), $request->getUserVar('authorPermission') === '1');
        } catch (ScriptviseException $e) {
            $errors[$service] = $e->getMessage();
        }
        return $this->render($request, $errors);
    }

    /**
     * One click (the default): the publisher agreed, when connecting, that editors' checks are billed to its Scriptvise
     * organisation at Scriptvise's prices, so the editor is not shown a price. The plugin still asks Scriptvise for the
     * price and sends exactly that price with the file, so Scriptvise never charges more than it quoted. When Scriptvise
     * counts more words than the price covered (or the price expired), it prices again and the plugin sends the new
     * price, at most three times. Each price has one idempotency key, so a double click never makes two checks.
     */
    protected function startOneClick($request, string $service): JSONMessage
    {
        $errors = [];
        try {
            $permission = $request->getUserVar('authorPermission') === '1';
            if (in_array($service, ScriptviseClient::AUTHOR_PERMISSION_SERVICES, true) && !$permission) {
                throw new ScriptviseException(__('plugins.generic.scriptvise.error.authorPermission'));
            }
            $file = FileReader::read($this->submissionFile());
            $userId = (int) $request->getUser()->getId();
            $checks = $this->checks($request);
            $row = $checks->quote($file, $service, $userId);
            for ($i = 0; $i < 3 && $row->status === 'quoted'; $i++) {
                $row = $checks->start($row, $file, $userId, (string) $row->amount, $permission);
            }
        } catch (ScriptviseException $e) {
            $errors[$service] = $e->getMessage();
        }
        return $this->render($request, $errors);
    }

    public function withdraw($args, $request)
    {
        if (!$request->checkCSRF()) {
            return new JSONMessage(false);
        }
        $errors = [];
        $row = $this->checks($request)->find((int) $request->getUserVar('rowId'));
        if ($row && (int) $row->submission_file_id === (int) $this->submissionFile()->getId()) {
            try {
                $this->checks($request)->withdraw($row);
            } catch (ScriptviseException $e) {
                $errors[$row->service] = $e->getMessage();
            }
        }
        return $this->render($request, $errors);
    }

    public function download($args, $request)
    {
        $row = $this->checks($request)->find((int) $request->getUserVar('rowId'));
        if (!$row || (int) $row->submission_file_id !== (int) $this->submissionFile()->getId()) {
            http_response_code(404);
            exit;
        }
        try {
            $report = $this->checks($request)->report($row);
        } catch (ScriptviseException $e) {
            // Scriptvise answers 404 for a check made through another OJS registration (client) of the organisation,
            // for example before the site was registered again: the report is still in the Scriptvise account.
            $other = ($e->info['status'] ?? 0) === 404;
            http_response_code($e->errorCode() === 'report_deleted' || $other ? 410 : 502);
            header('Content-Type: text/plain; charset=utf-8');
            echo $other ? __('plugins.generic.scriptvise.error.otherConnection') : $e->getMessage();
            exit;
        }
        $name = 'scriptvise-' . $row->service . '-' . preg_replace('/[^A-Za-z0-9._-]+/', '-', pathinfo((string) $row->file_name, PATHINFO_FILENAME)) . '.pdf';
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($report['body']));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $report['body'];
        exit;
    }

    // ------------------------------------------------------------------------------------------------- helpers

    protected function submissionFile()
    {
        return $this->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION_FILE);
    }

    protected function checks($request): CheckService
    {
        return new CheckService($this->plugin->connection((int) $request->getContext()->getId()));
    }

    /** A 0–1 share as a percentage with at most one decimal: 0.0023 → "0.2", 0.01 → "1", 0.998 → "99.8". */
    public static function percent(float $share): string
    {
        return rtrim(rtrim(number_format(round(100 * $share, 1), 1, '.', ''), '0'), '.');
    }

    protected function service($request): string
    {
        $s = (string) $request->getUserVar('service');
        $enabled = $this->plugin->enabledServices((int) $request->getContext()->getId());
        return in_array($s, $enabled, true) ? $s : $enabled[0];
    }

    protected function render($request, array $errors, bool $polled = false): JSONMessage
    {
        $context = $request->getContext();
        $connection = $this->plugin->connection((int) $context->getId());
        $sf = $this->submissionFile();
        $checks = $this->checks($request);
        $oneClick = !$this->plugin->confirmsPrice((int) $context->getId());
        $services = [];
        foreach ($this->plugin->enabledServices((int) $context->getId()) as $service) {
            $row = $connection->isConnected() ? $checks->latest((int) $sf->getId(), (int) $sf->getData('fileId'), $service) : null;
            $summary = $row && $row->summary ? json_decode($row->summary, true) : null;
            $n = fn ($v) => $v === null || $v === '' ? null : number_format((float) $v);
            $services[] = [
                'f' => [
                    'wordLimit' => $n($row->word_limit ?? null),
                    'words' => $n($row->words ?? null),
                    'matched' => $n($summary['matched_words'] ?? null),
                    'total' => $n($summary['total_words'] ?? null),
                    // Contract v1.7: the AI part of a Plagiarism + AI Detection check (shares are 0–1). A "missing"
                    // result (or no share) is shown as not available, never as 0% AI.
                    // One decimal, so a small share (one flagged sentence in a long paper: 0.2%) is never shown as 0%.
                    'aiShare' => ($summary['ai_detection']['status'] ?? null) === 'completed' && is_numeric($summary['ai_detection']['ai_share'] ?? null)
                        ? self::percent((float) $summary['ai_detection']['ai_share']) : null,
                    'humanShare' => is_numeric($summary['ai_detection']['human_share'] ?? null) ? self::percent((float) $summary['ai_detection']['human_share']) : null,
                ],
                'service' => $service,
                'name' => __('plugins.generic.scriptvise.service.' . $service),
                'row' => $row,
                'summary' => $summary,
                'needsPermission' => in_array($service, ScriptviseClient::AUTHOR_PERMISSION_SERVICES, true),
                'error' => $errors[$service] ?? ($row->error ?? null),
                'quoteMinutes' => $row && $row->status === 'quoted' ? max(0, (int) floor((strtotime($row->quote_expires_at . ' UTC') - time()) / 60)) : null,
                // No price yet (or it expires within 2 minutes): the dialog asks Scriptvise for one as it opens (free).
                // (One click: no price is shown, so none is asked for until the editor clicks Start.)
                'autoQuote' => !$oneClick && !isset($errors[$service]) && (!$row || ($row->status === 'quoted' && strtotime($row->quote_expires_at . ' UTC') <= time() + 120)),
            ];
        }
        $dispatcher = $request->getDispatcher();
        $url = fn (string $op, array $params = []) => $dispatcher->url($request, Application::ROUTE_COMPONENT, null, ScriptvisePlugin::COMPONENT, $op, null,
            $params + ['submissionId' => $sf->getData('submissionId'), 'submissionFileId' => $sf->getId(), 'stageId' => (int) $request->getUserVar('stageId')]);
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign([
            'svConnected' => $connection->isConnected(),
            'svOneClick' => $oneClick,
            'svOrganization' => $connection->organizationName(),
            'svSandbox' => $connection->environment() === 'sandbox',
            'svSupported' => FileReader::supported($sf),
            'svFileName' => $sf->getLocalizedData('name'),
            'svServices' => $services,
            'svUrls' => ['start' => $url('start'), 'requote' => $url('requote'), 'refresh' => $url('refresh'), 'withdraw' => $url('withdraw'), 'download' => $url('download')],
            'svSettingsUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'management', 'settings', ['website'], null, 'plugins'),
            'svCsrf' => ScriptvisePlugin::csrfToken($request),
            'svInstance' => 'sv' . bin2hex(random_bytes(4)),
            'svPolled' => $polled,
        ]);
        return new JSONMessage(true, $templateMgr->fetch($this->plugin->getTemplateResource('check.tpl')));
    }
}
