<?php

/**
 * @file plugins/generic/scriptvise/classes/FileReader.php
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class FileReader
 *
 * @brief Reads the current version of a submission file from OJS's file storage (OJS 3.4 and 3.5) and gives it a
 *   name with the right extension, because Scriptvise recognises PDF and Word (.docx) by name or type.
 */

namespace APP\plugins\generic\scriptvise\classes;

class FileReader
{
    public const MIME = [
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    public const MAX_BYTES = 25 * 1024 * 1024;

    public static function format($submissionFile): ?string
    {
        $path = (string) $submissionFile->getData('path');
        $mime = (string) $submissionFile->getData('mimetype');
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'pdf' || $mime === self::MIME['pdf']) {
            return 'pdf';
        }
        if ($ext === 'docx' || $mime === self::MIME['docx']) {
            return 'docx';
        }
        return null;
    }

    public static function supported($submissionFile): bool
    {
        return self::format($submissionFile) !== null;
    }

    public static function fileService()
    {
        // OJS 3.5 registers the file service in the Laravel container; OJS 3.4 through APP\core\Services.
        if (function_exists('app') && app()->bound('file')) {
            return app()->get('file');
        }
        return \APP\core\Services::get('file');
    }

    /** @return array{submissionId:int, submissionFileId:int, fileId:int, name:string, mimeType:string, contents:string, sha256:string} */
    public static function read($submissionFile): array
    {
        $format = self::format($submissionFile);
        if (!$format) {
            throw new ScriptviseException(__('plugins.generic.scriptvise.error.unsupportedFile'));
        }
        $fs = self::fileService()->fs;
        $path = (string) $submissionFile->getData('path');
        if (!$path || !$fs->fileExists($path)) {
            throw new ScriptviseException(__('plugins.generic.scriptvise.error.fileMissing'));
        }
        if ($fs->fileSize($path) > self::MAX_BYTES) {
            throw new ScriptviseException(__('plugins.generic.scriptvise.error.fileTooLarge'));
        }
        $contents = $fs->read($path);
        $name = trim((string) $submissionFile->getLocalizedData('name')) ?: ('manuscript.' . $format);
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== $format) {
            $name .= '.' . $format;
        }
        return [
            'submissionId' => (int) $submissionFile->getData('submissionId'),
            'submissionFileId' => (int) $submissionFile->getId(),
            'fileId' => (int) $submissionFile->getData('fileId'),
            'name' => $name,
            'mimeType' => self::MIME[$format],
            'contents' => $contents,
            'sha256' => hash('sha256', $contents),
        ];
    }
}
