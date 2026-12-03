<?php

/**
 * @file plugins/generic/scriptvise/classes/ScriptviseGridColumn.php
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ScriptviseGridColumn
 *
 * @brief The "Scriptvise" column in the editorial file grids: one action per PDF or Word file, labelled with where the
 *   check stands ("Check plagiarism", "Checking…", "Report ready", "Check failed"). It opens the check dialog.
 */

namespace APP\plugins\generic\scriptvise\classes;

use APP\core\Application;
use APP\plugins\generic\scriptvise\ScriptvisePlugin;
use PKP\controllers\grid\ColumnBasedGridCellProvider;
use PKP\controllers\grid\GridColumn;
use PKP\controllers\grid\GridHandler;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\security\Role;

class ScriptviseGridColumn extends GridColumn
{
    public function __construct(protected ScriptvisePlugin $plugin, protected int $contextId)
    {
        parent::__construct('scriptvise', 'plugins.generic.scriptvise.column', null, null, new ColumnBasedGridCellProvider(), ['width' => 20, 'alignment' => GridColumn::COLUMN_ALIGNMENT_LEFT, 'anyhtml' => true]);
    }

    public function getTemplateVarsFromRow($row)
    {
        return ['label' => ''];
    }

    public function getCellActions($request, $row, $position = GridHandler::GRID_ACTION_POSITION_DEFAULT)
    {
        $data = $row->getData();
        $submissionFile = is_array($data) ? ($data['submissionFile'] ?? null) : $data;
        $user = $request->getUser();
        if (!$submissionFile || !method_exists($submissionFile, 'getData') || !FileReader::supported($submissionFile) || !$user) {
            return [];
        }
        // Editors and journal managers order checks for the journal; authors get the link to Scriptvise (register and
        // pay there). Everyone else sees nothing. The dialog checks access to the file again.
        if ($this->plugin->canOrder($user, $this->contextId)) {
            $label = $this->plugin->fileLabel($this->contextId, (int) $submissionFile->getId(), (int) $submissionFile->getData('fileId'));
        } elseif ($this->plugin->seesAuthorLink($user, $this->contextId)) {
            $label = __('plugins.generic.scriptvise.author.action');
        } else {
            return [];
        }
        $url = $request->getDispatcher()->url($request, Application::ROUTE_COMPONENT, null, ScriptvisePlugin::COMPONENT, 'view', null, [
            'submissionId' => $submissionFile->getData('submissionId'), 'submissionFileId' => $submissionFile->getId(),
            // OJS's file access rules need the workflow stage the grid is shown in.
            'stageId' => (int) $request->getUserVar('stageId'),
        ]);
        return [new LinkAction(
            'scriptvise-' . $submissionFile->getId(),
            new AjaxModal($url, __('plugins.generic.scriptvise.dialogTitle', ['file' => $submissionFile->getLocalizedData('name')]), 'modal_information'),
            $label,
            null,
            __('plugins.generic.scriptvise.column.tooltip')
        )];
    }
}
