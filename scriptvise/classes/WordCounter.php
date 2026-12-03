<?php

/**
 * @file plugins/generic/scriptvise/classes/WordCounter.php
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class WordCounter
 *
 * @brief An ESTIMATE of a Word (.docx) file's words, close to Scriptvise's rule "scriptvise-words-1" (the document
 *   body's text as plain text, then runs of non-whitespace characters). It is sent with the quote WITHOUT the rule id,
 *   because it is not Scriptvise's reference implementation: if Scriptvise's own count is higher, it refuses the file
 *   before storing or charging anything (words_exceed_quote) and the editor confirms the new price; if lower, Scriptvise
 *   charges the lower price. PDFs are not estimated (the quote then covers the service's included words).
 */

namespace APP\plugins\generic\scriptvise\classes;

class WordCounter
{
    public static function estimate(string $contents, string $fileName): ?int
    {
        if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'docx' || !class_exists(\ZipArchive::class)) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'svw');
        try {
            file_put_contents($tmp, $contents);
            $zip = new \ZipArchive();
            if ($zip->open($tmp) !== true) {
                return null;
            }
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            return $xml === false ? null : self::countDocumentXml($xml);
        } finally {
            @unlink($tmp);
        }
    }

    public static function countDocumentXml(string $xml): ?int
    {
        $reader = new \XMLReader();
        if (!$reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
            return null;
        }
        $text = '';
        while (@$reader->read()) {
            if ($reader->nodeType !== \XMLReader::ELEMENT && $reader->nodeType !== \XMLReader::END_ELEMENT) {
                continue;
            }
            $name = $reader->localName;
            if ($reader->nodeType === \XMLReader::END_ELEMENT) {
                if ($name === 'p') {
                    $text .= "\n\n";
                }
                continue;
            }
            if ($name === 't' && !$reader->isEmptyElement) {
                $text .= $reader->readString();
            } elseif ($name === 'tab') {
                $text .= "\t";
            } elseif ($name === 'br' || $name === 'cr') {
                $text .= "\n";
            }
        }
        $reader->close();
        return preg_match_all('/\S+/u', $text);
    }
}
