<?php

/**
 * @file plugins/generic/scriptvise/classes/ScriptviseGridFeature.php
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ScriptviseGridFeature
 *
 * @brief Adds the Scriptvise column to a file grid AFTER the grid's own columns (file name, date, type), so the action
 *   sits to the right of each file. Features are created before a grid adds its columns, so the column is added on
 *   the first getRequestArgs hook, which runs after initialisation and before the grid or a row is rendered.
 */

namespace APP\plugins\generic\scriptvise\classes;

use APP\plugins\generic\scriptvise\ScriptvisePlugin;
use PKP\controllers\grid\feature\GridFeature;

class ScriptviseGridFeature extends GridFeature
{
    public function __construct(protected ScriptvisePlugin $plugin, protected int $contextId)
    {
        parent::__construct('scriptvise');
    }

    public function getRequestArgs($args)
    {
        $grid = $args['grid'];
        $columns = $grid->getColumns();
        if ($columns && !array_key_exists('scriptvise', $columns)) {
            $grid->addColumn(new ScriptviseGridColumn($this->plugin, $this->contextId));
        }
    }
}
